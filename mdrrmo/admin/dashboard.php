<?php
declare(strict_types=1);

function handle_dashboard(): void
{
    require_user(['admin']);
    $counts = one(
        "SELECT
            (SELECT COUNT(*) FROM users WHERE status = 'active') AS active_accounts,
            (SELECT COUNT(*) FROM users WHERE status = 'pending') AS pending_registrations,
            (SELECT COUNT(*) FROM requests WHERE status = 'pending') AS pending_requests,
            (SELECT COUNT(*) FROM donations WHERE status = 'pending') AS pending_donations,
            (SELECT COUNT(*) FROM donations WHERE status = 'approved') AS awaiting_receipt,
            (SELECT COUNT(*) FROM messages WHERE status IN ('pending', 'flagged')) AS message_reviews,
            (SELECT COUNT(*) FROM distributions WHERE status = 'scheduled') AS scheduled_distributions,
            (SELECT COUNT(*) FROM requests r WHERE r.status = 'fulfilled' AND NOT EXISTS
                (SELECT 1 FROM distributions d WHERE d.request_id = r.id AND d.status <> 'cancelled')) AS ready_distributions"
    );

    $almost = rows(
        "SELECT r.id, r.title, r.type, r.unit, r.target_amount, r.fulfilled_amount, c.name AS category
         FROM requests r JOIN request_categories c ON c.id = r.category_id
         WHERE r.status = 'approved' AND r.fulfilled_amount * 5 >= r.target_amount * 4 AND r.fulfilled_amount < r.target_amount
         ORDER BY r.fulfilled_amount / r.target_amount DESC, r.updated_at DESC, r.id DESC LIMIT 12"
    );
    $activity = rows(
        "SELECT a.action, a.entity, a.created_at, u.first_name, u.last_name
         FROM activity_logs a LEFT JOIN users u ON u.id = a.user_id
         WHERE a.action IN ('request.fulfilled', 'donation.confirmed', 'distribution.released', 'distribution.completed',
             'account.admin_status_changed', 'submit_request', 'create_official_request')
         ORDER BY a.id DESC LIMIT 6"
    );
    $actions = [
        'request.fulfilled' => 'Assistance target reached',
        'donation.confirmed' => 'Donation receipt confirmed',
        'distribution.released' => 'Distribution released',
        'distribution.completed' => 'Distribution completed',
        'account.admin_status_changed' => 'Account status updated',
        'submit_request' => 'Assistance request submitted',
        'create_official_request' => 'Official request published',
    ];

    render('Dashboard', static function () use ($counts, $almost, $activity, $actions): void {
        page_heading('Dashboard', 'MDRRMO Polomolok · ' . date_label(date('Y-m-d')));
        $highlights = [
            ['Pending registrations', 'pending_registrations', 'users', []],
            ['Requests to review', 'pending_requests', 'requests', ['status' => 'pending']],
            ['Donations to review', 'pending_donations', 'donations', ['status' => 'pending']],
            ['Ready for distribution', 'ready_distributions', 'distributions', []],
        ];
        ?>
        <div class="stats-grid" aria-label="Work awaiting action">
            <?php foreach ($highlights as [$label, $key, $route, $parameters]): ?>
                <a class="panel dashboard-stat" href="<?= e(url($route, $parameters)) ?>">
                    <span class="stat-label"><?= e($label) ?></span>
                    <strong class="stat-value"><?= e(number_format((int) $counts[$key])) ?></strong>
                </a>
            <?php endforeach; ?>
        </div>
        <div class="detail-grid dashboard-details">
            <section class="panel" aria-labelledby="near-fulfillment">
                <h2 id="near-fulfillment">Close to fulfillment</h2>
                <p class="subtle">Approved requests that have reached at least 80% of their target.</p>
                <?php if (!$almost): ?>
                    <?php empty_state('No requests near their target'); ?>
                <?php else: ?>
                    <ul class="dashboard-list">
                        <?php foreach ($almost as $request):
                            $cash = $request['type'] === 'cash';
                            $current = $cash ? money($request['fulfilled_amount']) : quantity($request['fulfilled_amount']);
                            $target = $cash ? money($request['target_amount']) : quantity($request['target_amount']) . ' ' . $request['unit'];
                        ?>
                            <li>
                                <a href="<?= e(url('request', ['id' => $request['id']])) ?>"><?= e($request['title']) ?></a>
                                <p class="record-meta"><?= e($request['category']) ?> · <?= e($current . ' of ' . $target) ?></p>
                                <?php progress_meter($request['fulfilled_amount'], $request['target_amount']); ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
            <section class="panel">
                <h2>Operations</h2>
                <?php foreach ([
                    ['Active accounts', 'active_accounts', 'users', ['status' => 'active']],
                    ['Donations awaiting receipt', 'awaiting_receipt', 'donations', ['status' => 'approved']],
                    ['Messages to review', 'message_reviews', 'moderation', []],
                    ['Scheduled distributions', 'scheduled_distributions', 'distributions', ['status' => 'scheduled']],
                ] as [$label, $key, $route, $parameters]): ?>
                    <a class="dashboard-operation list-row" href="<?= e(url($route, $parameters)) ?>"><span><?= e($label) ?></span><strong><?= e(number_format((int) $counts[$key])) ?></strong></a>
                <?php endforeach; ?>
            </section>
        </div>
        <section class="panel dashboard-activity">
            <div class="record-head"><h2>Recent activity</h2><a class="button btn-muted" href="<?= e(url('activity')) ?>">View activity log</a></div>
            <?php if (!$activity): ?>
                <?php empty_state('No recent activity'); ?>
            <?php else: ?>
                <?php foreach ($activity as $entry): ?>
                    <div class="list-row">
                        <div><strong><?= e($actions[$entry['action']]) ?></strong><small><?= e(user_name($entry) ?: 'System') ?></small></div>
                        <time class="subtle" datetime="<?= e((new DateTimeImmutable($entry['created_at']))->format(DATE_ATOM)) ?>"><?= e(date_label($entry['created_at'], true)) ?></time>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </section>
        <?php
    });
}
