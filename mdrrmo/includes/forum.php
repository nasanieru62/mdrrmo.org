<?php
declare(strict_types=1);

function handle_forum(string $page): void
{
    $member = require_user();
    match ($page) {
        'forum-new' => forum_create($member),
        'topic' => forum_topic($member),
        default => forum_list(),
    };
}

function forum_pages(int $total, int $pageSize): array
{
    $last = max(1, (int) ceil($total / $pageSize));
    $page = min($last, max(1, (int) param($_GET, 'p', '1')));
    return [$page, $last];
}

function forum_pagination(string $route, int $page, int $last, array $params = []): void
{
    if ($last < 2) {
        return;
    }
    ?>
    <nav class="form-actions pagination" aria-label="<?= $route === 'forum' ? 'Topic pages' : 'Comment pages' ?>">
        <p class="subtle">Page <?= e($page) ?> of <?= e($last) ?></p>
        <?php if ($page > 1): ?><a class="button" href="<?= e(url($route, $params + ['p' => $page - 1])) ?>">Previous page</a><?php endif; ?>
        <?php if ($page < $last): ?><a class="button" href="<?= e(url($route, $params + ['p' => $page + 1])) ?>">Next page</a><?php endif; ?>
    </nav>
    <?php
}

function forum_list(): void
{
    $total = (int) one('SELECT COUNT(*) AS total FROM forum_posts')['total'];
    $pageSize = 20;
    [$page, $last] = forum_pages($total, $pageSize);
    $query = db()->prepare(
        'SELECT p.id, p.title, p.body, p.locked_at, p.created_at, u.first_name, u.last_name,
                (SELECT COUNT(*) FROM forum_comments AS c WHERE c.post_id = p.id) AS comment_count,
                (SELECT i.media_id FROM forum_post_images AS i WHERE i.post_id = p.id
                 ORDER BY i.sort_order, i.media_id LIMIT 1) AS cover_id
         FROM forum_posts AS p JOIN users AS u ON u.id = p.user_id
         ORDER BY p.created_at DESC, p.id DESC LIMIT ? OFFSET ?'
    );
    $query->bindValue(1, $pageSize, PDO::PARAM_INT);
    $query->bindValue(2, ($page - 1) * $pageSize, PDO::PARAM_INT);
    $query->execute();
    $topics = $query->fetchAll();

    render('Community forum', static function () use ($topics, $page, $last): void {
        page_heading('Community forum', 'Ask a question or share information with Municipal Bayanihan members.', 'forum-new', 'Start a topic');
        ?>
        <?php if (!$topics): ?>
            <div class="panel"><?php empty_state('No topics yet', 'Start a topic to open the first discussion.'); ?></div>
        <?php else: ?>
            <div class="card-grid">
                <?php foreach ($topics as $topic): ?>
                    <article class="panel request-card">
                        <?php if ($topic['cover_id']): ?>
                            <img class="card-cover" src="<?= e(media_url((int) $topic['cover_id'])) ?>" alt="" loading="lazy">
                        <?php endif; ?>
                        <h2 class="pre-line"><?= e($topic['title']) ?></h2>
                        <div class="record-meta">
                            <span><?= e(user_name($topic)) ?></span>
                            <span><?= e(date_label($topic['created_at'])) ?></span>
                            <?php if ($topic['locked_at'] !== null): ?><?= badge('locked') ?><?php endif; ?>
                        </div>
                        <p class="pre-line"><?= e(mb_strimwidth($topic['body'], 0, 220, '…')) ?></p>
                        <p class="subtle"><?= e($topic['comment_count']) ?> <?= (int) $topic['comment_count'] === 1 ? 'comment' : 'comments' ?></p>
                        <a class="button btn-muted" href="<?= e(url('topic', ['id' => $topic['id']])) ?>">View topic<span class="sr-only"> <?= e($topic['title']) ?></span></a>
                    </article>
                <?php endforeach; ?>
            </div>
            <?php forum_pagination('forum', $page, $last); ?>
        <?php endif;
    });
}

function forum_create(array $member): void
{
    $error = null;
    if (posted()) {
        try {
            $title = form_text('title', 'Topic title', 180);
            $body = form_text('body', 'Post', 8000);
            $id = transaction(static function () use ($member, $title, $body): int {
                $files = uploads('images', 'forum-image');
                query('INSERT INTO forum_posts (user_id, title, body) VALUES (?, ?, ?)', [$member['id'], $title, $body]);
                $id = new_id();
                foreach ($files as $order => $mediaId) {
                    query('INSERT INTO forum_post_images (post_id, media_id, sort_order) VALUES (?, ?, ?)', [$id, $mediaId, $order]);
                }
                audit('create_forum_post', 'forum_post', $id);
                return $id;
            });
            flash('success', 'Topic published.');
            redirect('topic', ['id' => $id]);
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
            http_response_code(422);
        }
    }

    render('Start a topic', static function () use ($error): void {
        page_heading('Start a topic', 'Share your post with signed-in members.');
        ?>
        <section class="panel">
            <?php if ($error !== null): ?><p class="form-error" role="alert"><?= e($error) ?></p><?php endif; ?>
            <form class="form-grid" method="post" action="<?= e(url('forum-new')) ?>" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <label class="field span-2">Topic title
                    <input name="title" maxlength="180" value="<?= e(param($_POST, 'title')) ?>" required>
                </label>
                <label class="field span-2">Post
                    <textarea name="body" maxlength="8000" required><?= e(param($_POST, 'body')) ?></textarea>
                </label>
                <?php forum_image_input(); ?>
                <div class="form-actions span-2">
                    <button class="button btn-primary" type="submit">Publish topic</button>
                    <a class="button" href="<?= e(url('forum')) ?>">Cancel</a>
                </div>
            </form>
        </section>
        <?php
    });
}

function forum_image_input(): void
{
    ?>
    <label class="field span-2">Attach photos
        <input type="file" name="images[]" accept="image/jpeg,image/png,image/webp" multiple>
        <span class="help-text">Up to 10 JPG, PNG or WebP photos. Each file can be up to 10 MB.</span>
    </label>
    <?php
}

function forum_topic_record(int $id): ?array
{
    return one(
        'SELECT p.*, u.first_name, u.last_name, u.photo_id
         FROM forum_posts AS p JOIN users AS u ON u.id = p.user_id WHERE p.id = ?',
        [$id]
    );
}

function forum_topic(array $member): void
{
    $id = record_id($_GET);
    $topic = forum_topic_record($id);
    if (!$topic) {
        http_error(404, 'Topic unavailable', 'This forum topic could not be opened.');
    }
    $error = null;
    if (posted()) {
        $action = require_choice(param($_POST, 'action'), ['comment', 'lock', 'unlock'], 'forum action');
        try {
            if ($action === 'comment') {
                forum_comment($id, (int) $member['id']);
                flash('success', 'Comment posted.');
            } else {
                require_user(['admin']);
                forum_moderate($id, (int) $member['id'], $action === 'lock');
                flash('success', $action === 'lock' ? 'Topic locked.' : 'Topic unlocked.');
            }
            redirect('topic', ['id' => $id]);
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
            $topic = forum_topic_record($id);
            if (!$topic) {
                http_error(404, 'Topic unavailable', 'This forum topic could not be opened.');
            }
            http_response_code(422);
        }
    }

    $isAdmin = $member['role'] === 'admin';
    $images = rows(
        'SELECT i.media_id, m.mime_type, m.original_name FROM forum_post_images AS i
         JOIN media_uploads AS m ON m.id = i.media_id WHERE i.post_id = ? ORDER BY i.sort_order, i.media_id',
        [$id]
    );
    $total = (int) one('SELECT COUNT(*) AS total FROM forum_comments WHERE post_id = ?', [$id])['total'];
    $pageSize = 24;
    [$page, $last] = forum_pages($total, $pageSize);
    $query = db()->prepare(
        'SELECT c.*, u.first_name, u.last_name, u.photo_id FROM forum_comments AS c
         JOIN users AS u ON u.id = c.user_id WHERE c.post_id = ?
         ORDER BY c.created_at DESC, c.id DESC LIMIT ? OFFSET ?'
    );
    $query->bindValue(1, $id, PDO::PARAM_INT);
    $query->bindValue(2, $pageSize, PDO::PARAM_INT);
    $query->bindValue(3, ($page - 1) * $pageSize, PDO::PARAM_INT);
    $query->execute();
    $comments = $query->fetchAll();
    $commentImages = [];
    if ($comments) {
        $commentIds = array_column($comments, 'id');
        $placeholders = implode(', ', array_fill(0, count($commentIds), '?'));
        foreach (rows(
            "SELECT i.comment_id, i.media_id, m.mime_type, m.original_name
             FROM forum_comment_images AS i JOIN media_uploads AS m ON m.id = i.media_id
             WHERE i.comment_id IN ({$placeholders}) ORDER BY i.sort_order, i.media_id",
            $commentIds
        ) as $image) {
            $commentImages[$image['comment_id']][] = $image;
        }
    }

    render($topic['title'], static function () use ($id, $topic, $images, $isAdmin, $error, $comments, $commentImages, $total, $page, $last): void {
        $locked = $topic['locked_at'] !== null;
        $topicUrl = url('topic', ['id' => $id]);
        page_heading($topic['title'], '', 'forum', 'Back to forum');
        ?>
        <div class="stack">
            <article class="panel">
                <div class="record-meta">
                    <?php avatar($topic); ?>
                    <strong><?= e(user_name($topic)) ?></strong>
                    <span><?= e(date_label($topic['created_at'], true)) ?></span>
                    <?php if ($locked): ?><?= badge('locked') ?><?php endif; ?>
                </div>
                <p class="pre-line"><?= e($topic['body']) ?></p>
                <?php file_links($images); ?>
                <?php if ($isAdmin): ?>
                    <form class="form-actions" method="post" action="<?= e($topicUrl) ?>">
                        <?= csrf_field() ?>
                        <button class="button btn-muted" name="action" value="<?= $locked ? 'unlock' : 'lock' ?>" type="submit"><?= $locked ? 'Unlock topic' : 'Lock topic' ?></button>
                    </form>
                <?php endif; ?>
            </article>
            <section class="panel" aria-labelledby="forum-comments">
                <h2 id="forum-comments">Comments <span class="subtle">(<?= e($total) ?>)</span></h2>
                <?php if ($error !== null): ?><p class="form-error" role="alert"><?= e($error) ?></p><?php endif; ?>
                <?php if ($locked): ?>
                    <p class="notice notice-info">MDRRMO staff locked this topic. Comments are closed.</p>
                <?php else: ?>
                    <form class="form-grid" method="post" action="<?= e($topicUrl) ?>" enctype="multipart/form-data">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="comment">
                        <label class="field span-2">Your comment
                            <textarea name="body" maxlength="4000" required><?= e(param($_POST, 'body')) ?></textarea>
                        </label>
                        <?php forum_image_input(); ?>
                        <div class="form-actions span-2"><button class="button btn-primary" type="submit">Post comment</button></div>
                    </form>
                <?php endif; ?>
                <?php if (!$comments): ?>
                    <p class="subtle section-title">No comments yet.</p>
                <?php else: ?>
                    <?php foreach ($comments as $comment): ?>
                        <hr>
                        <article>
                            <div class="record-meta">
                                <?php avatar($comment); ?>
                                <strong><?= e(user_name($comment)) ?></strong>
                                <span><?= e(date_label($comment['created_at'], true)) ?></span>
                            </div>
                            <p class="pre-line"><?= e($comment['body']) ?></p>
                            <?php file_links($commentImages[$comment['id']] ?? []); ?>
                        </article>
                    <?php endforeach; ?>
                    <?php forum_pagination('topic', $page, $last, ['id' => $id]); ?>
                <?php endif; ?>
            </section>
        </div>
        <?php
    });
}

function forum_comment(int $topicId, int $memberId): void
{
    $body = form_text('body', 'Comment', 4000);
    transaction(static function () use ($topicId, $memberId, $body): void {
        $topic = one('SELECT locked_at FROM forum_posts WHERE id = ? FOR UPDATE', [$topicId]);
        if (!$topic || $topic['locked_at'] !== null) {
            throw new InvalidArgumentException('This topic is closed to new comments.');
        }
        $files = uploads('images', 'forum-image');
        query('INSERT INTO forum_comments (post_id, user_id, body) VALUES (?, ?, ?)', [$topicId, $memberId, $body]);
        $id = new_id();
        foreach ($files as $order => $mediaId) {
            query('INSERT INTO forum_comment_images (comment_id, media_id, sort_order) VALUES (?, ?, ?)', [$id, $mediaId, $order]);
        }
        audit('comment_forum_post', 'forum_post', $topicId, ['comment_id' => $id]);
    });
}

function forum_moderate(int $topicId, int $adminId, bool $lock): void
{
    transaction(static function () use ($topicId, $adminId, $lock): void {
        $topic = one('SELECT locked_at FROM forum_posts WHERE id = ? FOR UPDATE', [$topicId]);
        if (!$topic) {
            throw new InvalidArgumentException('This topic could not be opened.');
        }
        if ($lock === ($topic['locked_at'] !== null)) {
            return;
        }
        if ($lock) {
            query('UPDATE forum_posts SET locked_by = ?, locked_at = CURRENT_TIMESTAMP WHERE id = ?', [$adminId, $topicId]);
        } else {
            query('UPDATE forum_posts SET locked_by = NULL, locked_at = NULL WHERE id = ?', [$topicId]);
        }
        audit($lock ? 'lock_forum_post' : 'unlock_forum_post', 'forum_post', $topicId);
    });
}
