<?php
declare(strict_types=1);

function handle_admin_distributions(string $page): void
{
    $admin = require_user(['admin']);
    if ($page === 'distribution-new') {
        distribution_schedule($admin);
        return;
    }
    $ready = eligible_distribution_requests();
    $statuses = ['scheduled' => 'Scheduled', 'released' => 'Released', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];
    $status = param($_GET, 'status');
    $status = isset($statuses[$status]) ? $status : '';
    $from = ' FROM distributions d LEFT JOIN users u ON u.id = d.beneficiary_id LEFT JOIN requests r ON r.id = d.request_id';
    $params = $status ? [$status] : [];
    if ($status) {
        $from .= ' WHERE d.status = ?';
    }
    $count = (int) one('SELECT COUNT(*) AS total' . $from, $params)['total'];
    $pages = max(1, (int) ceil($count / 25));
    $current = min($pages, max(1, (int) param($_GET, 'p', '1')));
    $statement = db()->prepare('SELECT d.*, u.first_name, u.last_name, r.title AS request_title' . $from . ' ORDER BY d.scheduled_at DESC, d.id DESC LIMIT 25 OFFSET ?');
    foreach ($params as $index => $value) {
        $statement->bindValue($index + 1, $value);
    }
    $statement->bindValue(count($params) + 1, ($current - 1) * 25, PDO::PARAM_INT);
    $statement->execute();
    $distributions = $statement->fetchAll();

    render('Distributions', static function () use ($ready, $distributions, $statuses, $status, $pages, $current): void {
        page_heading('Distributions', 'Schedule assistance, release stock, and record completed handovers.', 'distribution-new', 'Schedule distribution');
        ?>
        <section class="panel" aria-labelledby="ready-distribution">
            <h2 id="ready-distribution">Ready for distribution</h2>
            <?php if (!$ready): ?>
                <?php empty_state('No requests ready yet', 'Fulfilled requests appear here when they have no distribution scheduled.'); ?>
            <?php else: ?>
                <?php foreach ($ready as $request): ?>
                    <div class="list-row">
                        <div><strong class="pre-line"><?= e($request['title']) ?></strong><small><?= e($request['type'] === 'cash' ? money($request['fulfilled_amount']) : quantity($request['fulfilled_amount']) . ' ' . $request['unit']) ?> received</small></div>
                        <a class="button btn-muted" href="<?= e(url('distribution-new', ['request_id' => $request['id']])) ?>">Schedule</a>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </section>
        <section class="panel">
            <h2>Distribution schedule</h2>
            <form class="filter-bar" method="get" action="<?= e(base_path() . '/index.php') ?>">
                <input name="page" type="hidden" value="distributions">
                <label class="field">Status<select name="status"><?php option_list(['' => 'All statuses'] + $statuses, $status); ?></select></label>
                <button type="submit" class="button btn-primary">Apply filters</button>
            </form>
            <?php if (!$distributions): ?>
                <?php empty_state('No matching distributions'); ?>
            <?php else: ?>
                <div class="table-wrap" tabindex="0" role="region" aria-label="Distribution schedule">
                    <table>
                        <thead><tr><th scope="col">Recipient</th><th scope="col">Scheduled</th><th scope="col">Method</th><th scope="col">Status</th><th scope="col">Action</th></tr></thead>
                        <tbody>
                        <?php foreach ($distributions as $distribution): ?>
                            <tr>
                                <th scope="row"><?= e($distribution['recipient_type'] === 'individual' ? user_name($distribution) : 'Barangay ' . $distribution['barangay']) ?>
                                    <?php if ($distribution['request_title']): ?><small><?= e($distribution['request_title']) ?></small><?php endif; ?></th>
                                <td><?= e(date_label($distribution['scheduled_at'], true)) ?></td>
                                <td><?= e(ucfirst($distribution['method'])) ?></td>
                                <td><?= badge($distribution['status']) ?></td>
                                <td><a class="button btn-muted" href="<?= e(url('distribution-manage', ['id' => $distribution['id']])) ?>">Manage</a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($pages > 1): ?>
                    <nav class="form-actions" aria-label="Distribution pages">
                        <span class="subtle">Page <?= e($current) ?> of <?= e($pages) ?></span>
                        <?php if ($current > 1): ?><a class="button" href="<?= e(url('distributions', ['p' => $current - 1, 'status' => $status])) ?>">Previous page</a><?php endif; ?>
                        <?php if ($current < $pages): ?><a class="button" href="<?= e(url('distributions', ['p' => $current + 1, 'status' => $status])) ?>">Next page</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <?php
    });
}

function eligible_distribution_requests(): array
{
    return rows(
        "SELECT r.id, r.title, r.beneficiary_id, r.type, r.unit, r.fulfilled_amount
         FROM requests r WHERE r.status = 'fulfilled'
         AND NOT EXISTS (SELECT d.id FROM distributions d WHERE d.request_id = r.id AND d.status <> 'cancelled')
         ORDER BY r.updated_at DESC, r.id DESC"
    );
}

function distribution_schedule(array $admin): void
{
    $error = null;
    if (posted()) {
        try {
            $id = save_distribution_schedule((int) $admin['id']);
            flash('success', 'Distribution scheduled.');
            redirect('distribution-manage', ['id' => $id]);
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        }
    }
    $ready = eligible_distribution_requests();
    $requestId = posted() ? param($_POST, 'request_id') : param($_GET, 'request_id');
    $linked = array_column($ready, null, 'id')[$requestId] ?? null;
    $beneficiaries = rows("SELECT id, first_name, last_name, barangay FROM users WHERE role = 'beneficiary' AND status = 'active' ORDER BY last_name, first_name, id");
    $beneficiaryOptions = ['' => 'Choose a beneficiary'];
    foreach ($beneficiaries as $beneficiary) {
        $beneficiaryOptions[$beneficiary['id']] = user_name($beneficiary) . ' · ' . $beneficiary['barangay'];
    }

    render('Schedule distribution', static function () use ($ready, $requestId, $linked, $beneficiaryOptions, $error): void {
        page_heading('Schedule distribution', 'Select a recipient, method, and handover time.', 'distributions', 'View distributions');
        ?>
        <section class="panel">
            <?php if ($error): ?><p class="form-error" role="alert"><?= e($error) ?></p><?php endif; ?>
            <form method="post" action="<?= e(url('distribution-new')) ?>" class="form-grid">
                <?= csrf_field() ?>
                <label class="field span-2">Fulfilled request
                    <select name="request_id"><?php option_list(['' => 'No linked request'] + array_column($ready, 'title', 'id'), $requestId); ?></select>
                </label>
                <label class="field">Recipient type<select name="recipient_type" data-field-toggle="recipient"><?php option_list(['individual' => 'Individual', 'barangay' => 'Barangay'], param($_POST, 'recipient_type', 'individual')); ?></select></label>
                <label class="field" data-toggle-group="recipient" data-show-for="individual">Beneficiary<select name="beneficiary_id"><?php option_list($beneficiaryOptions, param($_POST, 'beneficiary_id', (string) ($linked['beneficiary_id'] ?? ''))); ?></select></label>
                <label class="field" data-toggle-group="recipient" data-show-for="barangay">Barangay<input name="barangay" maxlength="120" value="<?= e(param($_POST, 'barangay')) ?>"></label>
                <label class="field">Method<select name="method"><?php option_list(['pickup' => 'Pickup', 'delivery' => 'Delivery'], param($_POST, 'method', 'pickup')); ?></select></label>
                <label class="field">Schedule date and time<input type="datetime-local" name="scheduled_at" value="<?= e(param($_POST, 'scheduled_at')) ?>" required><span class="help-text">Philippine time</span></label>
                <label class="field span-2">Location<input name="location" maxlength="255" value="<?= e(param($_POST, 'location')) ?>" required></label>
                <label class="field span-2">Instructions or notes<textarea name="notes" maxlength="4000" rows="3"><?= e(param($_POST, 'notes')) ?></textarea></label>
                <div class="form-actions span-2"><button class="button btn-primary" type="submit">Schedule distribution</button></div>
            </form>
        </section>
        <?php
    });
}

function save_distribution_schedule(int $admin): int
{
    $requestId = param($_POST, 'request_id') === '' ? null : record_id($_POST, 'request_id');
    $type = require_choice(param($_POST, 'recipient_type'), ['individual', 'barangay'], 'recipient type');
    $beneficiary = $type === 'individual' ? record_id($_POST, 'beneficiary_id') : null;
    $barangay = $type === 'barangay' ? form_text('barangay', 'Barangay', 120) : null;
    $method = require_choice(param($_POST, 'method'), ['pickup', 'delivery'], 'distribution method');
    $scheduledAt = form_date('scheduled_at', 'scheduled date and time', true, true);
    $location = form_text('location', 'Location', 255);
    $notes = form_text('notes', 'Instructions or notes', 4000, false);

    return transaction(static function () use ($requestId, $type, $beneficiary, $barangay, $method, $scheduledAt, $location, $notes, $admin): int {
        if ($requestId) {
            $request = one("SELECT beneficiary_id, status FROM requests WHERE id = ? FOR UPDATE", [$requestId]);
            if (!$request || $request['status'] !== 'fulfilled' || one("SELECT id FROM distributions WHERE request_id = ? AND status <> 'cancelled' LIMIT 1", [$requestId])) {
                throw new InvalidArgumentException('Choose a fulfilled request that does not have a scheduled distribution.');
            }
            if ($request['beneficiary_id'] !== null) {
                if ($beneficiary !== null && $beneficiary !== (int) $request['beneficiary_id']) {
                    throw new InvalidArgumentException('Choose the beneficiary associated with the request.');
                }
                if ($barangay !== null && !one("SELECT id FROM users WHERE id = ? AND purok_confirmed = 1 AND barangay = ? AND municipality = 'Polomolok' AND province = 'South Cotabato'", [$request['beneficiary_id'], $barangay])) {
                    throw new InvalidArgumentException('Use the confirmed barangay of the beneficiary associated with the request.');
                }
            }
        }
        if ($beneficiary !== null && !one("SELECT id FROM users WHERE id = ? AND role = 'beneficiary' AND status = 'active' FOR UPDATE", [$beneficiary])) {
            throw new InvalidArgumentException('Choose an active beneficiary.');
        }

        query('INSERT INTO distributions (request_id, recipient_type, beneficiary_id, barangay, method, scheduled_at, location, notes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', [
            $requestId, $type, $beneficiary, $barangay, $method, $scheduledAt, $location, $notes ?: null, $admin,
        ]);
        $id = new_id();
        audit('distribution.scheduled', 'distribution', $id, ['request_id' => $requestId, 'method' => $method, 'recipient_type' => $type]);
        $recipients = $type === 'individual' ? [['id' => $beneficiary]] : rows(
            "SELECT id FROM users WHERE role = 'beneficiary' AND status = 'active' AND purok_confirmed = 1 AND barangay = ? AND municipality = 'Polomolok' AND province = 'South Cotabato'",
            [$barangay]
        );
        foreach ($recipients as $recipient) {
            notify((int) $recipient['id'], 'distribution', 'Distribution scheduled', 'Check your distribution schedule for the date, location, and instructions.', 'distribution', ['id' => $id]);
        }
        return $id;
    });
}
