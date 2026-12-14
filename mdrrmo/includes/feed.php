<?php
declare(strict_types=1);

function handle_feed(string $page): void
{
    match ($page) {
        'home' => feed_home(),
        'post' => feed_detail(),
        'posts' => feed_admin_list(),
        'post-edit' => feed_editor(),
    };
}

function feed_post_types(): array
{
    return [
        'announcement' => 'Announcement',
        'distribution' => 'Distribution',
        'event' => 'Event',
        'campaign' => 'Campaign',
        'activity' => 'Activity',
    ];
}

function feed_home(): void
{
    $viewer = current_user();
    $pages = max(1, (int) ceil((int) one('SELECT COUNT(*) AS total FROM admin_posts')['total'] / 9));
    $page = min($pages, max(1, (int) param($_GET, 'p', '1')));
    $posts = feed_posts((int) ($viewer['id'] ?? 0), null, ($page - 1) * 9);
    render('Community feed', static function () use ($posts, $viewer, $page, $pages): void {
        community_hero();
        ?>
        <?php if (is_file(APP_ROOT . '/public/Municipal-Bayanihan.zip')): ?>
            <div class="package-download">
                <a class="button btn-primary" href="<?= e(base_path() . '/Municipal-Bayanihan.zip') ?>" download>Download system ZIP</a>
            </div>
        <?php endif; ?>
        <?php
        feed_quick_links($viewer['role'] ?? '');
        ?>
        <section class="section-title" aria-labelledby="community-updates">
            <div class="page-heading">
                <h2 id="community-updates">Community updates</h2>
                <?php if (($viewer['role'] ?? null) === 'admin'): ?>
                    <a class="button btn-primary" href="<?= e(url('post-edit')) ?>">New feed post</a>
                <?php endif; ?>
            </div>
            <?php if (!$posts): ?>
                <div class="panel"><?php empty_state('No updates yet', 'Announcements and community updates from MDRRMO will appear here.'); ?></div>
            <?php else: ?>
                <div class="card-grid">
                    <?php foreach ($posts as $post): ?>
                        <?php feed_article($post, $viewer !== null, false, $page); ?>
                    <?php endforeach; ?>
                </div>
                <?php feed_pagination('home', $page, $pages); ?>
            <?php endif; ?>
        </section>
        <?php
    });
}

function feed_quick_links(string $role): void
{
    $links = match ($role) {
        'admin' => [
            ['users', 'User approvals', 'Review registrations and verify addresses.'],
            ['requests', 'Assistance requests', 'Review new and verified requests.'],
            ['distributions', 'Distributions', 'Schedule and complete releases.'],
        ],
        'donor' => [
            ['donations', 'My donations', 'Check your contributions and delivery details.'],
            ['programs', 'Programs & events', 'Support campaigns and see upcoming events.'],
            ['inbox', 'Inbox', 'Find messages and replies from beneficiaries.'],
        ],
        'beneficiary' => [
            ['requests', 'My requests', 'Check verification and fulfillment progress.'],
            ['distributions', 'My distributions', 'See pickup and delivery schedules.'],
            ['inbox', 'Inbox', 'Find opportunities and replies from donors.'],
        ],
        default => [
            ['register', 'Request assistance', 'Create a beneficiary account to submit a request.'],
            ['requests', 'Support a request', 'Find verified requests that need help.'],
            ['programs', 'Programs & events', 'Explore campaigns and community events.'],
        ],
    };
    ?>
    <nav class="card-grid" aria-label="Quick links">
        <?php foreach ($links as [$destination, $label, $description]): ?>
            <section class="panel">
                <h2><a href="<?= e(url($destination)) ?>"><?= e($label) ?></a></h2>
                <p class="subtle"><?= e($description) ?></p>
            </section>
        <?php endforeach; ?>
    </nav>
    <?php
}

function feed_posts(int $userId, ?int $postId = null, int $offset = 0): array
{
    $select = "SELECT p.*, u.first_name, u.last_name,
            (SELECT COUNT(*) FROM post_reactions r WHERE r.post_id = p.id AND r.reaction = 'like') AS likes,
            (SELECT COUNT(*) FROM post_reactions r WHERE r.post_id = p.id AND r.reaction = 'heart') AS hearts,
            (SELECT COUNT(*) FROM post_comments n WHERE n.post_id = p.id) AS comments,
            (SELECT r.reaction FROM post_reactions r WHERE r.post_id = p.id AND r.user_id = ?) AS my_reaction,
            (SELECT i.media_id FROM post_images i WHERE i.post_id = p.id ORDER BY i.sort_order, i.media_id LIMIT 1) AS cover_id,
            c.title AS campaign_title, e.title AS event_title
        FROM admin_posts p JOIN users u ON u.id = p.created_by
        LEFT JOIN campaigns c ON c.id = p.campaign_id AND c.archived_at IS NULL AND c.status IN ('active', 'completed')
        LEFT JOIN events e ON e.id = p.event_id AND e.archived_at IS NULL AND e.status IN ('active', 'completed')";
    if ($postId !== null) {
        return rows($select . ' WHERE p.id = ?', [$userId, $postId]);
    }
    $statement = db()->prepare($select . ' ORDER BY p.is_pinned DESC, p.created_at DESC, p.id DESC LIMIT 9 OFFSET ?');
    $statement->bindValue(1, $userId, PDO::PARAM_INT);
    $statement->bindValue(2, $offset, PDO::PARAM_INT);
    $statement->execute();
    return $statement->fetchAll();
}

function feed_article(array $post, bool $signedIn, bool $detail, int $homePage = 1): void
{
    $id = (int) $post['id'];
    $postUrl = url('post', ['id' => $id]);
    $body = $post['body'];
    if (!$detail && mb_strlen($body) > 260) {
        $body = rtrim(mb_substr($body, 0, 260)) . '…';
    }
    ?>
    <article class="panel">
        <?php if (!$detail && $post['cover_id']): ?>
            <a href="<?= e($postUrl) ?>" aria-label="<?= e($post['title']) ?>">
                <img class="card-cover" src="<?= e(media_url((int) $post['cover_id'])) ?>" alt="" loading="lazy">
            </a>
        <?php endif; ?>
        <div class="record-head">
            <p class="record-meta">
                <span><?= e(feed_post_types()[$post['post_type']]) ?></span>
                <?php if ($post['is_pinned']): ?><span class="badge badge-amber">Pinned</span><?php endif; ?>
            </p>
            <p class="subtle"><?= e(date_label($post['created_at'])) ?></p>
        </div>
        <?php if (!$detail): ?><h3><a href="<?= e($postUrl) ?>"><?= e($post['title']) ?></a></h3><?php endif; ?>
        <p class="subtle">Posted by <?= e(user_name($post)) ?></p>
        <p class="pre-line"><?= e($body) ?></p>
        <?php if ($detail): ?>
            <?php file_links(feed_post_images($id)); ?>
            <?php if ($post['campaign_title'] !== null): ?>
                <p><a class="button" href="<?= e(url('campaign', ['id' => $post['campaign_id']])) ?>"><?= e($post['campaign_title']) ?></a></p>
            <?php elseif ($post['event_title'] !== null): ?>
                <p><a class="button" href="<?= e(url('event', ['id' => $post['event_id']])) ?>"><?= e($post['event_title']) ?></a></p>
            <?php endif; ?>
        <?php endif; ?>
        <div class="actions">
            <?php if ($signedIn): ?>
                <form class="inline-form" method="post" action="<?= e($postUrl) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="react">
                    <?php if (!$detail): ?><input type="hidden" name="home_page" value="<?= e($homePage) ?>"><?php endif; ?>
                    <div class="record-meta">
                        <?php foreach (['like' => 'Like', 'heart' => 'Heart'] as $value => $label): ?>
                            <?php $selected = $post['my_reaction'] === $value; ?>
                            <button type="submit" class="button<?= $selected ? ' btn-primary' : '' ?>" name="reaction" value="<?= e($value) ?>" aria-pressed="<?= $selected ? 'true' : 'false' ?>">
                                <?= e($label) ?> <?= e($post[$value . 's']) ?>
                            </button>
                        <?php endforeach; ?>
                    </div>
                </form>
            <?php else: ?>
                <p class="record-meta"><?= e($post['likes']) ?> likes <span>·</span> <?= e($post['hearts']) ?> hearts</p>
            <?php endif; ?>
            <?php if (!$detail): ?>
                <a class="button btn-muted" href="<?= e($postUrl) ?>#comments">Comments (<?= e($post['comments']) ?>)</a>
            <?php endif; ?>
        </div>
    </article>
    <?php
}

function feed_post_images(int $id): array
{
    return rows(
        'SELECT m.* FROM post_images p JOIN media_uploads m ON m.id = p.media_id WHERE p.post_id = ? ORDER BY p.sort_order, p.media_id',
        [$id]
    );
}

function feed_pagination(string $route, int $page, int $pages, array $params = []): void
{
    if ($pages < 2) {
        return;
    }
    ?>
    <nav class="form-actions" aria-label="Post pages">
        <span class="subtle">Page <?= e($page) ?> of <?= e($pages) ?></span>
        <?php if ($page > 1): ?><a class="button" href="<?= e(url($route, $params + ['p' => $page - 1])) ?>">Previous page</a><?php endif; ?>
        <?php if ($page < $pages): ?><a class="button" href="<?= e(url($route, $params + ['p' => $page + 1])) ?>">Next page</a><?php endif; ?>
    </nav>
    <?php
}

function feed_detail(): void
{
    $id = record_id($_GET);
    $viewer = current_user();
    $post = feed_posts((int) ($viewer['id'] ?? 0), $id)[0] ?? null;
    if (!$post) {
        http_error(404, 'Post unavailable', 'This community update could not be found.');
    }
    $error = null;
    if (posted()) {
        $viewer = require_user();
        $userId = (int) $viewer['id'];
        try {
            $action = require_choice(param($_POST, 'action'), ['react', 'comment'], 'action');
            if ($action === 'react') {
                $choice = require_choice(param($_POST, 'reaction'), ['like', 'heart'], 'reaction');
                transaction(static function () use ($id, $userId, $choice): void {
                    one('SELECT id FROM admin_posts WHERE id = ? FOR UPDATE', [$id]);
                    $current = one('SELECT reaction FROM post_reactions WHERE post_id = ? AND user_id = ?', [$id, $userId])['reaction'] ?? null;
                    if ($current === $choice) {
                        query('DELETE FROM post_reactions WHERE post_id = ? AND user_id = ?', [$id, $userId]);
                    } else {
                        query(
                            'INSERT INTO post_reactions (post_id, user_id, reaction) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE reaction = ?',
                            [$id, $userId, $choice, $choice]
                        );
                    }
                    audit('feed.reacted', 'admin_post', $id, ['reaction' => $current === $choice ? null : $choice]);
                });
                $homePage = filter_var(param($_POST, 'home_page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($homePage !== false) {
                    redirect('home', $homePage > 1 ? ['p' => $homePage] : []);
                }
            } else {
                $body = form_text('body', 'Comment', 1500);
                transaction(static function () use ($id, $userId, $body): void {
                    query('INSERT INTO post_comments (post_id, user_id, body) VALUES (?, ?, ?)', [$id, $userId, $body]);
                    audit('feed.commented', 'admin_post', $id, ['comment_id' => new_id()]);
                });
                flash('success', 'Comment posted.');
            }
            redirect('post', ['id' => $id]);
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        }
    }

    $pages = max(1, (int) ceil((int) $post['comments'] / 20));
    $page = min($pages, max(1, (int) param($_GET, 'p', '1')));
    $statement = db()->prepare(
        'SELECT c.body, c.created_at, u.first_name, u.last_name FROM post_comments c
         JOIN users u ON u.id = c.user_id WHERE c.post_id = ? ORDER BY c.id DESC LIMIT 20 OFFSET ?'
    );
    $statement->bindValue(1, $id, PDO::PARAM_INT);
    $statement->bindValue(2, ($page - 1) * 20, PDO::PARAM_INT);
    $statement->execute();
    $comments = $statement->fetchAll();

    render($post['title'], static function () use ($post, $viewer, $comments, $id, $page, $pages, $error): void {
        $isAdmin = ($viewer['role'] ?? null) === 'admin';
        page_heading($post['title'], '', $isAdmin ? 'post-edit' : 'home', $isAdmin ? 'Edit post' : 'Community feed', $isAdmin ? ['id' => $id] : []);
        feed_article($post, $viewer !== null, true);
        ?>
        <section class="panel" id="comments" aria-labelledby="comments-heading">
            <h2 id="comments-heading">Comments</h2>
            <?php if ($error !== null): ?><p class="form-error" role="alert"><?= e($error) ?></p><?php endif; ?>
            <?php if ($viewer): ?>
                <form method="post" action="<?= e(url('post', ['id' => $id])) ?>">
                    <?= csrf_field() ?><input type="hidden" name="action" value="comment">
                    <label class="field">Add a comment
                        <textarea name="body" maxlength="1500" required><?= e(param($_POST, 'body')) ?></textarea>
                    </label>
                    <div class="form-actions"><button class="button btn-primary" type="submit">Post comment</button></div>
                </form>
            <?php else: ?>
                <p><a href="<?= e(url('login')) ?>">Sign in</a> to react or add a comment.</p>
            <?php endif; ?>
            <?php if ($comments): ?>
                <div class="section-title">
                    <?php foreach ($comments as $comment): ?>
                        <div class="list-row">
                            <div>
                                <p><strong><?= e(user_name($comment)) ?></strong> <small class="subtle"><?= e(date_label($comment['created_at'], true)) ?></small></p>
                                <p class="pre-line"><?= e($comment['body']) ?></p>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php feed_pagination('post', $page, $pages, ['id' => $id]); ?>
            <?php else: ?>
                <p class="subtle section-title">No comments yet.</p>
            <?php endif; ?>
        </section>
        <?php
    });
}

function feed_admin_list(): void
{
    $admin = require_user(['admin']);
    $pages = max(1, (int) ceil((int) one('SELECT COUNT(*) AS total FROM admin_posts')['total'] / 9));
    $page = min($pages, max(1, (int) param($_GET, 'p', '1')));
    $posts = feed_posts((int) $admin['id'], null, ($page - 1) * 9);
    render('Feed posts', static function () use ($posts, $page, $pages): void {
        page_heading('Feed posts', 'Publish and pin updates in the community feed.', 'post-edit', 'New feed post');
        ?>
        <section class="panel">
            <?php if (!$posts): ?>
                <?php empty_state('No feed posts yet', 'Publish an update to share it in the community feed.'); ?>
            <?php else: ?>
                <div class="table-wrap" role="region" aria-label="Feed posts" tabindex="0">
                    <table>
                        <thead><tr><th scope="col">Title</th><th scope="col">Type</th><th scope="col">Published</th><th scope="col">Actions</th></tr></thead>
                        <tbody>
                            <?php foreach ($posts as $post): ?>
                                <tr>
                                    <th scope="row"><a href="<?= e(url('post', ['id' => $post['id']])) ?>"><?= e($post['title']) ?></a></th>
                                    <td><?= e(feed_post_types()[$post['post_type']]) ?> <?php if ($post['is_pinned']): ?><span class="badge badge-amber">Pinned</span><?php endif; ?></td>
                                    <td><?= e(date_label($post['created_at'])) ?></td>
                                    <td><a class="button btn-muted" href="<?= e(url('post-edit', ['id' => $post['id']])) ?>">Edit post</a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php feed_pagination('posts', $page, $pages); ?>
            <?php endif; ?>
        </section>
        <?php
    });
}

function feed_editor(): void
{
    $admin = require_user(['admin']);
    $id = isset($_GET['id']) ? record_id($_GET) : null;
    $post = $id ? one('SELECT * FROM admin_posts WHERE id = ?', [$id]) : null;
    if ($id && !$post) {
        http_error(404, 'Post unavailable', 'This community update could not be found.');
    }
    $types = feed_post_types();
    $form = $post ?? ['post_type' => 'announcement'];
    $error = null;

    if (posted()) {
        foreach (['post_type', 'title', 'body', 'is_pinned', 'campaign_id', 'event_id'] as $field) {
            $form[$field] = param($_POST, $field);
        }
        try {
            require_choice(param($_POST, 'action', 'save'), ['save'], 'action');
            $type = require_choice($form['post_type'], array_keys($types), 'post type');
            $title = form_text('title', 'Title', 180);
            $text = form_text('body', 'Post', 8000);
            $pinned = $form['is_pinned'] === '1' ? 1 : 0;
            $campaignId = $type === 'campaign' && $form['campaign_id'] !== '' ? record_id($_POST, 'campaign_id') : null;
            $eventId = $type === 'event' && $form['event_id'] !== '' ? record_id($_POST, 'event_id') : null;
            $removed = $_POST['remove_images'] ?? [];
            if (!is_array($removed) || count($removed) > 10) {
                throw new InvalidArgumentException('Choose valid images to remove.');
            }
            transaction(static function () use ($id, $admin, $type, $title, $text, $pinned, $campaignId, $eventId, $removed): void {
                if ($campaignId && !one("SELECT id FROM campaigns WHERE id = ? AND archived_at IS NULL AND status IN ('active','completed')", [$campaignId])) {
                    throw new InvalidArgumentException('Choose a published campaign.');
                }
                if ($eventId && !one("SELECT id FROM events WHERE id = ? AND archived_at IS NULL AND status IN ('active','completed')", [$eventId])) {
                    throw new InvalidArgumentException('Choose a published event.');
                }
                $fields = [$type, $title, $text, $pinned, $campaignId, $eventId];
                if ($id) {
                    query('UPDATE admin_posts SET post_type = ?, title = ?, body = ?, is_pinned = ?, campaign_id = ?, event_id = ? WHERE id = ?', [...$fields, $id]);
                    $postId = $id;
                } else {
                    query('INSERT INTO admin_posts (post_type, title, body, is_pinned, campaign_id, event_id, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)', [
                        ...$fields, $admin['id'],
                    ]);
                    $postId = new_id();
                }

                foreach ($removed as $mediaId) {
                    query('DELETE FROM post_images WHERE post_id = ? AND media_id = ?', [$postId, record_id(['id' => $mediaId])]);
                }
                $images = rows('SELECT media_id FROM post_images WHERE post_id = ? ORDER BY sort_order, media_id', [$postId]);
                $newImages = uploads('images', 'feed-image');
                if (count($images) + count($newImages) > 10) {
                    throw new InvalidArgumentException('Keep up to 10 images. Choose existing images to remove before adding more.');
                }
                if ($removed) {
                    foreach ($images as $position => $image) {
                        query('UPDATE post_images SET sort_order = ? WHERE post_id = ? AND media_id = ?', [$position, $postId, $image['media_id']]);
                    }
                }
                foreach ($newImages as $position => $imageId) {
                    query('INSERT INTO post_images (post_id, media_id, sort_order) VALUES (?, ?, ?)', [$postId, $imageId, count($images) + $position]);
                }
                audit($id ? 'feed.updated' : 'feed.created', 'admin_post', $postId, [
                    'type' => $type, 'pinned' => (bool) $pinned, 'image_count' => count($images) + count($newImages),
                ]);
            });
            flash('success', $id ? 'Feed post updated.' : 'Feed post published.');
            redirect('posts');
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        }
    }

    $campaigns = feed_program_options('campaigns');
    $events = feed_program_options('events');
    $images = $id ? feed_post_images($id) : [];
    $title = $id ? 'Edit post' : 'New feed post';
    render($title, static function () use ($title, $id, $form, $error, $types, $campaigns, $events, $images): void {
        page_heading($title, '', 'posts', 'All posts');
        ?>
        <section class="panel">
            <?php if ($error !== null): ?><p class="form-error" role="alert"><?= e($error) ?></p><?php endif; ?>
            <form class="form-grid" method="post" enctype="multipart/form-data" action="<?= e(url('post-edit', $id ? ['id' => $id] : [])) ?>">
                <?= csrf_field() ?><input type="hidden" name="action" value="save">
                <label class="field">Title<input name="title" maxlength="180" required value="<?= e($form['title'] ?? '') ?>"></label>
                <label class="field">Post type
                    <select name="post_type" data-field-toggle="post-type"><?php option_list($types, $form['post_type']); ?></select>
                </label>
                <label class="field span-2" data-toggle-group="post-type" data-show-for="campaign">Campaign
                    <select name="campaign_id"><?php option_list(['' => 'No linked campaign'] + $campaigns, (string) ($form['campaign_id'] ?? '')); ?></select>
                </label>
                <label class="field span-2" data-toggle-group="post-type" data-show-for="event">Event
                    <select name="event_id"><?php option_list(['' => 'No linked event'] + $events, (string) ($form['event_id'] ?? '')); ?></select>
                </label>
                <label class="field span-2">Post
                    <textarea name="body" maxlength="8000" required><?= e($form['body'] ?? '') ?></textarea>
                </label>
                <label class="check-field span-2"><input type="checkbox" name="is_pinned" value="1" <?= !empty($form['is_pinned']) ? 'checked' : '' ?>> Pin this post</label>
                <?php if ($images): ?>
                    <fieldset class="span-2">
                        <legend>Existing images</legend>
                        <div class="attachments">
                            <?php foreach ($images as $image): ?>
                                <div>
                                    <a href="<?= e(media_url((int) $image['id'])) ?>" target="_blank" rel="noopener"><img src="<?= e(media_url((int) $image['id'])) ?>" loading="lazy" alt="<?= e($image['original_name']) ?>"></a>
                                    <label class="check-field"><input type="checkbox" name="remove_images[]" value="<?= e($image['id']) ?>" aria-label="<?= e('Remove ' . $image['original_name']) ?>">Remove</label>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                <?php endif; ?>
                <label class="field span-2">Add images
                    <input name="images[]" type="file" accept="image/jpeg,image/png,image/webp" multiple>
                    <span class="subtle">Up to 10 images total. JPG, PNG, or WebP, 10 MB per image.</span>
                </label>
                <div class="form-actions span-2">
                    <button class="button btn-primary" type="submit"><?= $id ? 'Save post' : 'Publish post' ?></button>
                    <a class="button" href="<?= e(url('posts')) ?>">Cancel</a>
                </div>
            </form>
        </section>
        <?php
    });
}

function feed_program_options(string $table): array
{
    return array_column(rows("SELECT id, title FROM $table WHERE archived_at IS NULL AND status IN ('active','completed') ORDER BY title"), 'title', 'id');
}
