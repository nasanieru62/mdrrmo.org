<?php
declare(strict_types=1);

function handle_notifications(string $page): void
{
    $user = require_user();
    $userId = (int) $user['id'];

    if ($page === 'notification') {
        $id = record_id($_GET);
        $notice = one('SELECT * FROM notifications WHERE id = ? AND user_id = ?', [$id, $userId]);
        if (!$notice) {
            http_error(404, 'Notification unavailable', 'The notification could not be found.');
        }
        if (posted()) {
            query('UPDATE notifications SET read_at = CURRENT_TIMESTAMP WHERE id = ? AND user_id = ? AND read_at IS NULL', [$id, $userId]);
            $target = json_decode($notice['link_query'], true);
            redirect($notice['link_page'], is_array($target) ? $target : []);
        }
        render($notice['title'], static function () use ($notice, $id): void {
            page_heading($notice['title'], date_label($notice['created_at'], true), 'notifications', 'All notifications');
            ?>
            <section class="panel">
                <p class="pre-line"><?= e($notice['message']) ?></p>
                <form class="form-actions" method="post" action="<?= e(url('notification', ['id' => $id])) ?>">
                    <?= csrf_field() ?>
                    <button type="submit" class="button btn-primary">Open notification</button>
                </form>
            </section>
            <?php
        });
        return;
    }

    if (posted()) {
        require_choice(param($_POST, 'action'), ['mark-all'], 'notification action');
        query('UPDATE notifications SET read_at = CURRENT_TIMESTAMP WHERE user_id = ? AND read_at IS NULL', [$userId]);
        flash('success', 'All notifications marked as read.');
        redirect('notifications');
    }
    $unreadOnly = param($_GET, 'filter') === 'unread';
    $where = ' WHERE user_id = ?' . ($unreadOnly ? ' AND read_at IS NULL' : '');
    $unread = (int) one('SELECT COUNT(*) AS count FROM notifications WHERE user_id = ? AND read_at IS NULL', [$userId])['count'];
    $count = $unreadOnly ? $unread : (int) one('SELECT COUNT(*) AS count FROM notifications WHERE user_id = ?', [$userId])['count'];
    $pages = max(1, (int) ceil($count / 25));
    $current = min($pages, max(1, (int) param($_GET, 'p', '1')));
    $statement = db()->prepare('SELECT * FROM notifications' . $where . ' ORDER BY created_at DESC, id DESC LIMIT 25 OFFSET ?');
    $statement->bindValue(1, $userId, PDO::PARAM_INT);
    $statement->bindValue(2, ($current - 1) * 25, PDO::PARAM_INT);
    $statement->execute();
    $notices = $statement->fetchAll();
    $filter = $unreadOnly ? ['filter' => 'unread'] : [];

    render('Notifications', static function () use ($notices, $unread, $unreadOnly, $pages, $current, $filter): void {
        page_heading('Notifications', $unread === 1 ? '1 unread notification' : "$unread unread notifications");
        ?>
        <section class="panel">
            <div class="notice-controls">
                <nav class="tabs" aria-label="Notification filters">
                    <a href="<?= e(url('notifications')) ?>" <?= !$unreadOnly ? 'aria-current="page"' : '' ?>>All</a>
                    <a href="<?= e(url('notifications', ['filter' => 'unread'])) ?>" <?= $unreadOnly ? 'aria-current="page"' : '' ?>>Unread</a>
                </nav>
                <?php if ($unread): ?>
                    <form method="post" action="<?= e(url('notifications')) ?>">
                        <?= csrf_field() ?>
                        <button type="submit" name="action" value="mark-all" class="button btn-muted">Mark all as read</button>
                    </form>
                <?php endif; ?>
            </div>
            <?php if (!$notices): ?>
                <?php empty_state($unreadOnly ? 'You’re all caught up' : 'No notifications yet', $unreadOnly ? '' : 'Updates to your account and activity will appear here.'); ?>
            <?php else: ?>
                <ul class="notice-list">
                    <?php foreach ($notices as $notice): ?>
                        <li class="<?= $notice['read_at'] ? '' : 'is-unread' ?>">
                            <div class="notice-text">
                                <p class="record-meta"><?= e(ucfirst($notice['type'])) ?> · <?= e(date_label($notice['created_at'], true)) ?><?php if (!$notice['read_at']): ?> <span class="badge badge-blue">Unread</span><?php endif; ?></p>
                                <h2><?= e($notice['title']) ?></h2>
                                <p class="pre-line"><?= e($notice['message']) ?></p>
                            </div>
                            <form method="post" action="<?= e(url('notification', ['id' => $notice['id']])) ?>">
                                <?= csrf_field() ?>
                                <button type="submit" class="button">Open</button>
                            </form>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($pages > 1): ?>
                    <nav class="form-actions" aria-label="Notification pages">
                        <span class="subtle">Page <?= e($current) ?> of <?= e($pages) ?></span>
                        <?php if ($current > 1): ?><a class="button" href="<?= e(url('notifications', $filter + ['p' => $current - 1])) ?>">Previous page</a><?php endif; ?>
                        <?php if ($current < $pages): ?><a class="button" href="<?= e(url('notifications', $filter + ['p' => $current + 1])) ?>">Next page</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <?php
    });
}
