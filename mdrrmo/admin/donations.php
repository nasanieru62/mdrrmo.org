<?php

declare(strict_types=1);

function handle_admin_donations(string $page): void
{
    $staff = require_user(['admin']);
    if ($page === 'donations') {
        admin_donation_queue();
        return;
    }

    $id = record_id($_GET);
    if (posted()) {
        admin_donation_update($id, (int) $staff['id']);
        redirect('donation-review', ['id' => $id]);
    }

    $donation = one(
        "SELECT d.*, u.first_name, u.last_name, u.email, u.phone, r.title AS request_title, c.title AS campaign_title,
         dr.method AS receipt_method, dr.received_at, dr.location AS receipt_location, dr.notes AS receipt_notes,
         m.mime_type AS proof_type, m.original_name AS proof_name
         FROM donations d JOIN users u ON u.id = d.donor_id
         LEFT JOIN requests r ON r.id = d.request_id LEFT JOIN campaigns c ON c.id = d.campaign_id
         LEFT JOIN donation_receipts dr ON dr.donation_id = d.id
         LEFT JOIN media_uploads m ON m.id = d.proof_id
         WHERE d.id = ?",
        [$id]
    );
    if ($donation === null) {
        http_error(404, 'Donation unavailable', 'The donation could not be found.');
    }

    render('Review donation', static function () use ($donation): void {
        admin_donation_detail($donation);
    });
}

function admin_donation_queue(): void
{
    $statuses = [
        'pending' => 'Pending review',
        'approved' => 'Approved · awaiting receipt',
        'confirmed' => 'Confirmed',
        'rejected' => 'Rejected',
        'all' => 'All statuses',
    ];
    $counts = array_column(rows('SELECT status, COUNT(*) AS total FROM donations GROUP BY status'), 'total', 'status');
    $status = param($_GET, 'status', 'pending');
    $status = isset($statuses[$status]) ? $status : 'pending';
    $pageSize = 25;
    $total = (int) ($status === 'all' ? array_sum($counts) : ($counts[$status] ?? 0));
    $pageCount = max(1, (int) ceil($total / $pageSize));
    $page = min($pageCount, max(1, (int) param($_GET, 'p', '1')));
    $offset = ($page - 1) * $pageSize;

    $where = $status === 'all' ? '' : ' WHERE d.status = ?';
    $stmt = db()->prepare(
        "SELECT d.id, d.type, d.amount, d.unit, d.anonymous, d.status, d.created_at, u.first_name, u.last_name,
         COALESCE(r.title, c.title) AS recipient_title
         FROM donations d JOIN users u ON u.id = d.donor_id
         LEFT JOIN requests r ON r.id = d.request_id LEFT JOIN campaigns c ON c.id = d.campaign_id"
         . $where . ' ORDER BY d.created_at DESC, d.id DESC LIMIT ? OFFSET ?'
    );
    $parameter = 1;
    if ($where !== '') {
        $stmt->bindValue($parameter++, $status);
    }
    $stmt->bindValue($parameter++, $pageSize, PDO::PARAM_INT);
    $stmt->bindValue($parameter, $offset, PDO::PARAM_INT);
    $stmt->execute();
    $donations = $stmt->fetchAll();

    render('Donations', static function () use ($statuses, $counts, $status, $donations, $page, $pageCount): void {
        page_heading('Donations', 'Review submitted donations and record the donations MDRRMO receives.');
        ?>
        <section class="panel">
            <form class="filter-bar" method="get" action="<?= e(base_path() . '/index.php') ?>">
                <input type="hidden" name="page" value="donations">
                <label class="field">Status
                    <select name="status">
                        <?php foreach ($statuses as $value => $label): ?>
                            <option value="<?= e($value) ?>" <?= $status === $value ? 'selected' : '' ?>><?= e($label) ?> (<?= e($value === 'all' ? array_sum($counts) : ($counts[$value] ?? 0)) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button class="button btn-primary" type="submit">Apply filter</button>
            </form>
            <?php if (!$donations): ?>
                <?php empty_state('No donations in this view', 'Choose a different status to view other donations.'); ?>
            <?php else: ?>
                <div class="table-wrap" tabindex="0">
                    <table>
                        <caption class="sr-only">Donations submitted to Municipal Bayanihan</caption>
                        <thead><tr><th scope="col">Donor</th><th scope="col">Recipient</th><th scope="col">Contribution</th><th scope="col">Status</th><th scope="col">Submitted</th><th scope="col">Action</th></tr></thead>
                        <tbody>
                        <?php foreach ($donations as $donation): ?>
                            <tr>
                                <th scope="row"><?= e(user_name($donation)) ?><?php if ($donation['anonymous']): ?><small class="subtle">Anonymous to beneficiaries</small><?php endif; ?></th>
                                <td><?= e($donation['recipient_title']) ?></td>
                                <td><?= e(admin_donation_amount($donation)) ?><small class="subtle"><?= e(ucfirst($donation['type'])) ?></small></td>
                                <td><?= badge($donation['status']) ?></td>
                                <td><?= e(date_label($donation['created_at'])) ?></td>
                                <td><a class="button btn-muted" href="<?= e(url('donation-review', ['id' => $donation['id']])) ?>"><?= $donation['status'] === 'pending' ? 'Review' : 'View' ?></a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($pageCount > 1): ?>
                    <nav class="form-actions" aria-label="Donation pages">
                        <?php if ($page > 1): ?><a class="button btn-muted" href="<?= e(url('donations', ['status' => $status, 'p' => $page - 1])) ?>">Previous page</a><?php endif; ?>
                        <span class="subtle">Page <?= e($page) ?> of <?= e($pageCount) ?></span>
                        <?php if ($page < $pageCount): ?><a class="button btn-muted" href="<?= e(url('donations', ['status' => $status, 'p' => $page + 1])) ?>">Next page</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <?php
    });
}

function admin_donation_update(int $id, int $staffId): void
{
    $action = require_choice(param($_POST, 'action'), ['approve', 'reject', 'confirm'], 'donation action');
    $notes = form_text('notes', 'Review notes', 4000, $action === 'reject');
    $receipt = null;
    if ($action === 'confirm') {
        $receipt = [
            'method' => require_choice(param($_POST, 'receipt_method'), ['dropoff', 'pickup'], 'receipt method'),
            'received_at' => form_date('received_at', 'receipt date and time', true, true),
            'location' => form_text('receipt_location', 'Receipt location', 255),
            'notes' => form_text('receipt_notes', 'Receipt notes', 4000, false),
        ];
    }

    $title = transaction(static function () use ($id, $staffId, $action, $notes, $receipt): string {
        $donation = one('SELECT * FROM donations WHERE id = ? FOR UPDATE', [$id]);
        if ($donation === null) {
            throw new InvalidArgumentException('The donation could not be found.');
        }

        $required = $action === 'confirm' ? 'approved' : 'pending';
        if ($donation['status'] !== $required) {
            throw new InvalidArgumentException($action === 'confirm'
                ? 'Only approved donations awaiting receipt can be confirmed.'
                : 'Only donations awaiting review can be approved or rejected.');
        }

        if ($action === 'confirm') {
            admin_confirm_donation($donation, $staffId, $receipt);
            $title = 'Donation confirmed';
            $message = 'MDRRMO recorded receipt of your donation. Thank you for your support.';
        } else {
            $status = $action === 'approve' ? 'approved' : 'rejected';
            query(
                'UPDATE donations SET status = ?, reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP, review_notes = ? WHERE id = ?',
                [$status, $staffId, $notes === '' ? null : $notes, $id]
            );
            audit('donation.' . $status, 'donation', $id);
            $title = $action === 'approve' ? 'Donation approved' : 'Donation rejected';
            $message = $action === 'approve'
                ? 'MDRRMO approved your donation. You can track its receipt in My donations.'
                : 'MDRRMO reviewed your donation and recorded their decision. View the review notes in My donations.';
        }
        notify((int) $donation['donor_id'], 'donation', $title, $message, 'donation', ['id' => $id]);

        return $title;
    });

    flash('success', $title . '.');
}

function admin_confirm_donation(array $donation, int $staffId, array $receipt): void
{
    $id = (int) $donation['id'];
    $requestId = (int) $donation['request_id'];
    $campaignId = (int) $donation['campaign_id'];
    $type = $donation['type'];
    $amount = $donation['amount'];

    if ($requestId > 0) {
        $request = one('SELECT beneficiary_id, status, type, unit FROM requests WHERE id = ? FOR UPDATE', [$requestId]);
        if (!$request || $request['type'] !== $type || $request['unit'] !== $donation['unit']
            || !in_array($request['status'], ['approved', 'fulfilled', 'closed'], true)
        ) {
            throw new InvalidArgumentException('The donation no longer matches an eligible assistance request.');
        }

        query(
            "UPDATE requests
             SET status = CASE WHEN status = 'approved' AND fulfilled_amount + CAST(? AS DECIMAL(15,2)) >= target_amount THEN 'fulfilled' ELSE status END,
                 fulfilled_amount = fulfilled_amount + CAST(? AS DECIMAL(15,2))
             WHERE id = ?",
            [$amount, $amount, $requestId]
        );
        $newStatus = one('SELECT status FROM requests WHERE id = ?', [$requestId])['status'];
        if ($request['beneficiary_id'] !== null) {
            $beneficiaryId = (int) $request['beneficiary_id'];
            notify($beneficiaryId, 'donation', 'Donation received', 'MDRRMO confirmed a donation toward your assistance request.', 'request', ['id' => $requestId]);
            if ($request['status'] !== 'fulfilled' && $newStatus === 'fulfilled') {
                notify($beneficiaryId, 'fulfillment', 'Assistance target reached', 'Your assistance request reached its target. Check your request for distribution updates.', 'request', ['id' => $requestId]);
            }
        }
        if ($request['status'] !== $newStatus) {
            audit('request.fulfilled', 'request', $requestId, ['donation_id' => $id]);
        }
    } elseif ($campaignId > 0 && $type === 'cash') {
        query('UPDATE campaigns SET raised_amount = raised_amount + CAST(? AS DECIMAL(15,2)) WHERE id = ?', [$amount, $campaignId]);
    }

    query(
        'INSERT INTO donation_receipts (donation_id, received_by, method, received_at, location, notes)
         VALUES (?, ?, ?, ?, ?, ?)',
        [$id, $staffId, $receipt['method'], $receipt['received_at'], $receipt['location'], $receipt['notes'] === '' ? null : $receipt['notes']]
    );
    if (in_array($type, ['cash', 'goods'], true)) {
        query(
            'INSERT INTO inventory (donation_id, type, name, unit, quantity, unit_value, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $id, $type, $type === 'cash' ? 'Cash donation' : ($donation['item_name'] ?: 'Donated goods'),
                $donation['unit'], $amount, $type === 'cash' ? '1.00' : '0.00', $staffId,
            ]
        );
        audit('inventory.donation_received', 'inventory', new_id(), ['donation_id' => $id]);
    }

    query("UPDATE donations SET status = 'confirmed', confirmed_at = CURRENT_TIMESTAMP WHERE id = ?", [$id]);
    audit('donation.confirmed', 'donation', $id, ['method' => $receipt['method'], 'request_id' => $requestId ?: null, 'campaign_id' => $campaignId ?: null]);
}

function admin_donation_amount(array $donation): string
{
    return $donation['type'] === 'cash'
        ? money($donation['amount'])
        : quantity($donation['amount']) . ' ' . $donation['unit'];
}

function admin_donation_handoff(?string $method): string
{
    return match ($method) {
        'dropoff' => 'Donor drop-off',
        'pickup' => 'MDRRMO pickup',
        default => '—',
    };
}

function admin_donation_detail(array $donation): void
{
    $id = (int) $donation['id'];
    $formUrl = url('donation-review', ['id' => $id]);
    $status = $donation['status'];
    $target = $donation['request_title'] ?? $donation['campaign_title'];
    page_heading('Review donation', $target ?? '', 'donations', 'Donation queue', ['status' => $status]);
    ?>
    <div class="detail-grid">
        <section class="panel">
            <div class="record-head"><h2>Contribution</h2><?= badge($status) ?></div>
            <dl class="detail-list">
                <div><dt>Type</dt><dd><?= e(ucfirst($donation['type'])) ?></dd></div>
                <div><dt>Amount</dt><dd><?= e(admin_donation_amount($donation)) ?></dd></div>
                <?php if ($donation['item_name']): ?><div><dt>Item or service</dt><dd><?= e($donation['item_name']) ?></dd></div><?php endif; ?>
                <div><dt>Submitted</dt><dd><?= e(date_label($donation['created_at'], true)) ?></dd></div>
                <?php if ($donation['payment_method']): ?>
                    <div><dt>Payment method</dt><dd><?= $donation['payment_method'] === 'gcash' ? 'GCash' : 'Bank card' ?></dd></div>
                    <div><dt>Payment reference</dt><dd><?= e($donation['reference_number']) ?></dd></div>
                <?php endif; ?>
                <?php if ($donation['handoff_method']): ?>
                    <div><dt>Proposed handoff</dt><dd><?= e(admin_donation_handoff($donation['handoff_method'])) ?></dd></div>
                    <div><dt>Proposed location</dt><dd><?= e($donation['handoff_location'] ?: '—') ?></dd></div>
                <?php endif; ?>
            </dl>
            <?php if ($donation['message']): ?><p><?= nl2br(e($donation['message'])) ?></p><?php endif; ?>
        </section>
        <section class="panel">
            <div class="section-title"><h2>Donor and proof</h2></div>
            <dl class="detail-list">
                <div><dt>Donor</dt><dd><?= e(user_name($donation)) ?></dd></div>
                <div><dt>Email address</dt><dd><?= e($donation['email']) ?></dd></div>
                <div><dt>Phone number</dt><dd><?= e($donation['phone'] ?: '—') ?></dd></div>
                <div><dt>Visibility</dt><dd><?= $donation['anonymous'] ? 'Anonymous to beneficiaries' : 'Name visible to beneficiary' ?></dd></div>
            </dl>
            <?php if ($donation['proof_id']): ?>
                <?php file_links([['id' => $donation['proof_id'], 'mime_type' => $donation['proof_type'], 'original_name' => $donation['proof_name']]]); ?>
            <?php else: ?>
                <p class="subtle">No proof image attached.</p>
            <?php endif; ?>
        </section>
    </div>
    <?php if ($donation['review_notes'] || $donation['reviewed_at']): ?>
        <section class="panel">
            <div class="section-title"><h2>Review record</h2></div>
            <p class="subtle"><?= e(date_label($donation['reviewed_at'], true)) ?></p>
            <?php if ($donation['review_notes']): ?><p><?= nl2br(e($donation['review_notes'])) ?></p><?php endif; ?>
        </section>
    <?php endif; ?>

    <?php if ($status === 'pending'): ?>
        <section class="panel">
            <div class="section-title"><h2>Donation decision</h2></div>
            <form method="post" action="<?= e($formUrl) ?>" class="form-grid">
                <?= csrf_field() ?>
                <label class="field span-2">Review notes
                    <textarea name="notes" rows="3" maxlength="4000"></textarea>
                    <span class="help-text">Required when rejecting a donation. The donor can see these notes.</span>
                </label>
                <div class="form-actions span-2">
                    <button class="button btn-primary" type="submit" name="action" value="approve">Approve donation</button>
                    <button class="button btn-danger" type="submit" name="action" value="reject">Reject donation</button>
                </div>
            </form>
        </section>
    <?php elseif ($status === 'approved'): ?>
        <section class="panel">
            <div class="section-title"><h2>Record receipt</h2></div>
            <form method="post" action="<?= e($formUrl) ?>" class="form-grid">
                <?= csrf_field() ?>
                <label class="field">Receipt method
                    <select name="receipt_method" required>
                        <?php option_list(['dropoff' => 'Donor drop-off', 'pickup' => 'MDRRMO pickup'], $donation['handoff_method'] ?? 'dropoff'); ?>
                    </select>
                </label>
                <label class="field">Date and time received
                    <input type="datetime-local" name="received_at" value="<?= e(date('Y-m-d\TH:i')) ?>" required>
                </label>
                <label class="field span-2">Receipt location
                    <input name="receipt_location" value="<?= e($donation['handoff_location'] ?? '') ?>" maxlength="255" required>
                </label>
                <label class="field span-2">Receipt notes (optional)
                    <textarea name="receipt_notes" rows="3" maxlength="4000"></textarea>
                </label>
                <div class="form-actions span-2">
                    <button class="button btn-primary" type="submit" name="action" value="confirm">Confirm receipt</button>
                </div>
            </form>
        </section>
    <?php elseif ($status === 'confirmed' && $donation['received_at']): ?>
        <section class="panel">
            <div class="section-title"><h2>Receipt record</h2></div>
            <dl class="detail-list">
                <div><dt>Method</dt><dd><?= e(admin_donation_handoff($donation['receipt_method'])) ?></dd></div>
                <div><dt>Received at</dt><dd><?= e(date_label($donation['received_at'], true)) ?></dd></div>
                <div><dt>Location</dt><dd><?= e($donation['receipt_location']) ?></dd></div>
            </dl>
            <?php if ($donation['receipt_notes']): ?><p><?= nl2br(e($donation['receipt_notes'])) ?></p><?php endif; ?>
        </section>
    <?php endif; ?>
    <?php
}
