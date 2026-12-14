<?php
declare(strict_types=1);

function handle_beneficiary_distributions(string $page): void
{
    $beneficiary = require_user(['beneficiary']);
    if ($page === 'distribution') {
        beneficiary_distribution_detail((int) $beneficiary['id']);
        return;
    }
    beneficiary_distribution_list((int) $beneficiary['id']);
}

function beneficiary_distribution_scope(): string
{
    return "EXISTS (
        SELECT 1 FROM users AS recipient WHERE recipient.id = ?
        AND recipient.role = 'beneficiary' AND recipient.status = 'active'
        AND (
            (d.recipient_type = 'individual' AND d.beneficiary_id = recipient.id)
            OR (d.recipient_type = 'barangay' AND recipient.purok_confirmed = 1
                AND recipient.municipality = 'Polomolok' AND recipient.province = 'South Cotabato'
                AND d.barangay = recipient.barangay)
        )
    )";
}

function beneficiary_distribution_list(int $beneficiaryId): void
{
    $statuses = ['scheduled' => 'Scheduled', 'released' => 'Released', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];
    $status = param($_GET, 'status');
    $status = isset($statuses[$status]) ? $status : '';
    $where = ' WHERE ' . beneficiary_distribution_scope();
    $params = [$beneficiaryId];
    if ($status !== '') {
        $where .= ' AND d.status = ?';
        $params[] = $status;
    }
    $total = (int) one('SELECT COUNT(*) AS total FROM distributions AS d' . $where, $params)['total'];
    $pageSize = 24;
    $pageCount = max(1, (int) ceil($total / $pageSize));
    $page = min($pageCount, max(1, (int) param($_GET, 'p', '1')));
    $statement = db()->prepare(
        "SELECT d.id, d.recipient_type, d.barangay, d.method, d.scheduled_at, d.location, d.status, r.title AS request_title
         FROM distributions AS d LEFT JOIN requests AS r
           ON r.id = d.request_id AND d.recipient_type = 'individual' AND r.beneficiary_id = d.beneficiary_id" . $where . "
         ORDER BY FIELD(d.status, 'scheduled','released','completed','cancelled'),
                  CASE WHEN d.status = 'scheduled' THEN d.scheduled_at END ASC, d.scheduled_at DESC, d.id DESC
         LIMIT ? OFFSET ?"
    );
    foreach ($params as $index => $value) {
        $statement->bindValue($index + 1, $value);
    }
    $statement->bindValue(count($params) + 1, $pageSize, PDO::PARAM_INT);
    $statement->bindValue(count($params) + 2, ($page - 1) * $pageSize, PDO::PARAM_INT);
    $statement->execute();
    $records = $statement->fetchAll();

    render('My distributions', static function () use ($statuses, $status, $records, $page, $pageCount): void {
        page_heading('My distributions', 'Check your pickup or delivery schedule and view completed distributions.');
        ?>
        <div class="stack">
            <section class="panel" aria-label="Distribution filters">
                <form class="filter-bar" method="get" action="<?= e(base_path() . '/index.php') ?>">
                    <input type="hidden" name="page" value="distributions">
                    <label class="field">Status
                        <select name="status"><?php option_list(['' => 'All statuses'] + $statuses, $status); ?></select>
                    </label>
                    <button type="submit" class="button btn-primary">Apply filter</button>
                </form>
            </section>
            <?php if (!$records): ?>
                <div class="panel">
                    <?php empty_state(
                        $status === '' ? 'No distributions yet' : 'No distributions match this status',
                        $status === '' ? 'Schedules will appear here when MDRRMO assigns them to you or to your confirmed barangay in Polomolok.' : 'Choose another status to see more schedules.'
                    ); ?>
                </div>
            <?php else: ?>
                <div class="card-grid">
                    <?php foreach ($records as $record): ?>
                        <article class="panel">
                            <div class="record-meta"><?= badge($record['status']) ?> <span><?= e(ucfirst($record['method'])) ?></span></div>
                            <h2 class="pre-line"><?= e(beneficiary_distribution_title($record)) ?></h2>
                            <dl>
                                <dt>Scheduled</dt><dd><?= e(date_label($record['scheduled_at'], true)) ?></dd>
                                <dt>Location</dt><dd><?= e($record['location']) ?></dd>
                            </dl>
                            <div class="form-actions">
                                <a class="button btn-muted" href="<?= e(url('distribution', ['id' => $record['id']])) ?>">View distribution</a>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
                <?php if ($pageCount > 1): ?>
                    <nav class="form-actions pagination" aria-label="Distribution pages">
                        <p class="subtle">Page <?= e($page) ?> of <?= e($pageCount) ?></p>
                        <?php if ($page > 1): ?><a class="button" href="<?= e(url('distributions', ['status' => $status, 'p' => $page - 1])) ?>">Previous page</a><?php endif; ?>
                        <?php if ($page < $pageCount): ?><a class="button" href="<?= e(url('distributions', ['status' => $status, 'p' => $page + 1])) ?>">Next page</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
    });
}

function beneficiary_distribution_title(array $record): string
{
    if ($record['recipient_type'] === 'barangay') {
        return 'Barangay ' . $record['barangay'] . ' distribution';
    }
    return $record['request_title'] ?? 'Individual distribution';
}

function beneficiary_distribution_detail(int $beneficiaryId): void
{
    $id = record_id($_GET);
    $record = one(
        "SELECT d.*, r.id AS own_request_id, r.title AS request_title
         FROM distributions AS d LEFT JOIN requests AS r
           ON r.id = d.request_id AND d.recipient_type = 'individual' AND r.beneficiary_id = d.beneficiary_id
         WHERE d.id = ? AND " . beneficiary_distribution_scope(),
        [$id, $beneficiaryId]
    );
    if (!$record) {
        http_error(404, 'Distribution unavailable', 'This distribution could not be opened.');
    }
    $released = in_array($record['status'], ['released', 'completed'], true);
    $items = $released ? rows(
        'SELECT di.quantity, i.name, i.type, i.unit
         FROM distribution_items AS di JOIN inventory AS i ON i.id = di.inventory_id
         WHERE di.distribution_id = ? ORDER BY i.name, i.id',
        [$id]
    ) : [];
    $images = $record['status'] === 'completed' ? rows(
        'SELECT di.media_id, m.original_name, m.mime_type
         FROM distribution_images AS di JOIN media_uploads AS m ON m.id = di.media_id
         WHERE di.distribution_id = ? ORDER BY di.media_id',
        [$id]
    ) : [];

    render('Distribution details', static function () use ($record, $items, $images): void {
        page_heading(beneficiary_distribution_title($record), 'Distribution details');
        ?>
        <div class="stack">
            <section class="panel">
                <div class="record-meta"><?= badge($record['status']) ?></div>
                <dl>
                    <dt>Method</dt><dd><?= e(ucfirst($record['method'])) ?></dd>
                    <dt>Scheduled</dt><dd><?= e(date_label($record['scheduled_at'], true)) ?></dd>
                    <dt>Location</dt><dd class="pre-line"><?= e($record['location']) ?></dd>
                    <?php if ($record['notes'] !== null && $record['notes'] !== ''): ?>
                        <dt>Instructions</dt><dd class="pre-line"><?= e($record['notes']) ?></dd>
                    <?php endif; ?>
                    <?php if ($record['released_at']): ?><dt>Released</dt><dd><?= e(date_label($record['released_at'], true)) ?></dd><?php endif; ?>
                    <?php if ($record['completed_at']): ?><dt>Completed</dt><dd><?= e(date_label($record['completed_at'], true)) ?></dd><?php endif; ?>
                </dl>
                <div class="form-actions">
                    <a class="button btn-muted" href="<?= e(url('distributions')) ?>">Back to my distributions</a>
                    <?php if ($record['own_request_id']): ?>
                        <a class="button" href="<?= e(url('request', ['id' => $record['own_request_id']])) ?>">View associated request</a>
                    <?php endif; ?>
                </div>
            </section>
            <?php if ($items): ?>
                <section class="panel">
                    <h2>Released supplies</h2>
                    <div class="table-wrap" tabindex="0" role="region" aria-label="Released supplies">
                        <table>
                            <thead><tr><th scope="col">Item</th><th scope="col">Amount or quantity</th></tr></thead>
                            <tbody>
                                <?php foreach ($items as $item): ?>
                                    <tr>
                                        <th scope="row"><?= e($item['name']) ?></th>
                                        <td><?= e($item['type'] === 'cash' ? money($item['quantity']) : quantity($item['quantity']) . ' ' . $item['unit']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php endif; ?>
            <?php if ($images): ?>
                <section class="panel">
                    <h2>Completion proof</h2>
                    <?php file_links($images); ?>
                </section>
            <?php endif; ?>
        </div>
        <?php
    });
}
