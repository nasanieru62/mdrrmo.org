<?php

declare(strict_types=1);

function handle_request_review(): void
{
    $staff = require_user(['admin']);
    $id = record_id($_GET);
    $urgencies = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'critical' => 'Critical'];

    if (posted()) {
        request_review_update($id, (int) $staff['id'], array_keys($urgencies));
        redirect('request-review', ['id' => $id]);
    }

    $request = one(
        'SELECT r.*, c.name AS category, u.first_name, u.last_name, u.barangay
         FROM requests r JOIN request_categories c ON c.id = r.category_id
         LEFT JOIN users u ON u.id = r.beneficiary_id WHERE r.id = ?',
        [$id]
    );
    if ($request === null) {
        http_error(404, 'Request unavailable', 'The assistance request could not be found.');
    }

    $attachments = rows(
        'SELECT a.kind, m.id, m.mime_type, m.original_name
         FROM request_attachments a JOIN media_uploads m ON m.id = a.media_id
         WHERE a.request_id = ? ORDER BY a.kind, m.id',
        [$id]
    );
    $history = rows(
        'SELECT v.*, u.first_name, u.last_name FROM request_verifications v
         JOIN users u ON u.id = v.admin_id WHERE v.request_id = ? ORDER BY v.id DESC',
        [$id]
    );

    render('Request verification', static function () use ($request, $history, $attachments, $urgencies): void {
        request_review_view($request, $history, $attachments, $urgencies);
    });
}

function request_review_update(int $id, int $staffId, array $urgencies): void
{
    $action = require_choice(param($_POST, 'action'), ['approve', 'reject', 'urgency', 'close'], 'verification action');
    $notes = form_text('notes', 'Verification notes', 4000, $action !== 'urgency');
    $reason = $action === 'close' ? form_text('reason', 'Closure reason', 500) : null;
    $selection = param($_POST, 'urgency');
    if ($action === 'urgency' || ($action === 'approve' && $selection !== '')) {
        require_choice($selection, $urgencies, 'urgency level');
    }

    $title = transaction(static function () use ($id, $staffId, $action, $notes, $reason, $selection): string {
        $request = one('SELECT beneficiary_id, status, urgency FROM requests WHERE id = ? FOR UPDATE', [$id]);
        if ($request === null) {
            throw new InvalidArgumentException('The assistance request could not be found.');
        }

        $status = $request['status'];
        $urgency = $request['urgency'];
        if (in_array($action, ['approve', 'reject'], true) && $status !== 'pending') {
            throw new InvalidArgumentException('Only requests awaiting verification can be approved or rejected.');
        }
        if (in_array($action, ['urgency', 'close'], true) && !in_array($status, ['pending', 'approved', 'fulfilled'], true)) {
            throw new InvalidArgumentException('This action is unavailable for the current request status.');
        }
        if ($action === 'urgency' && $selection === $urgency) {
            throw new InvalidArgumentException('Choose a different urgency level.');
        }

        [$newStatus, $verification, $title, $message] = match ($action) {
            'approve' => ['approved', 'approved', 'Request approved', 'MDRRMO staff verified and approved your assistance request.'],
            'reject' => ['rejected', 'rejected', 'Request rejected', 'MDRRMO staff reviewed your assistance request and recorded their decision.'],
            'urgency' => [$status, 'urgency_updated', 'Urgency updated', 'MDRRMO staff updated the urgency of your assistance request.'],
            'close' => ['closed', 'closed', 'Request closed', 'MDRRMO staff closed your assistance request. View the reason in your request details.'],
        };
        $newUrgency = $action === 'urgency' || ($action === 'approve' && $selection !== '') ? $selection : $urgency;

        query('UPDATE requests SET status = ?, urgency = ? WHERE id = ?', [$newStatus, $newUrgency, $id]);
        query(
            'INSERT INTO request_verifications (request_id, admin_id, action, urgency, reason, notes)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$id, $staffId, $verification, $newUrgency, $reason, $notes === '' ? null : $notes]
        );
        audit('request.' . $verification, 'request', $id, [
            'previous_status' => $status, 'status' => $newStatus, 'previous_urgency' => $urgency,
            'urgency' => $newUrgency, 'reason' => $reason,
        ]);
        if ($request['beneficiary_id'] !== null) {
            notify((int) $request['beneficiary_id'], 'verification', $title, $message, 'request', ['id' => $id]);
        }

        return $title;
    });

    flash('success', $title . '.');
}

function request_review_view(array $request, array $history, array $attachments, array $urgencies): void
{
    $id = (int) $request['id'];
    $formUrl = url('request-review', ['id' => $id]);
    $canDecide = $request['status'] === 'pending';
    $canUpdate = in_array($request['status'], ['pending', 'approved', 'fulfilled'], true);
    page_heading('Request verification', $request['title'], 'request', 'View request', ['id' => $id]);
    ?>
    <section class="panel">
        <div class="record-head">
            <h2>Request details</h2>
            <div class="record-meta"><?= badge($request['status']) ?> <?= badge($request['urgency']) ?></div>
        </div>
        <dl class="detail-list">
            <div><dt>Beneficiary</dt><dd><?= e(user_name($request) ?: 'MDRRMO official request') ?></dd></div>
            <?php if ($request['barangay']): ?><div><dt>Barangay</dt><dd><?= e($request['barangay']) ?></dd></div><?php endif; ?>
            <div><dt>Category</dt><dd><?= e($request['category']) ?></dd></div>
            <div><dt>Assistance type</dt><dd><?= e(ucfirst($request['type'])) ?></dd></div>
            <div><dt>Target</dt><dd><?= e($request['type'] === 'cash' ? money($request['target_amount']) : quantity($request['target_amount']) . ' ' . $request['unit']) ?></dd></div>
            <div><dt>Target date</dt><dd><?= e(date_label($request['target_date'])) ?></dd></div>
            <div><dt>Submitted</dt><dd><?= e(date_label($request['created_at'], true)) ?></dd></div>
        </dl>
        <p><?= nl2br(e($request['description'])) ?></p>
        <?php if ($request['cover_id']): ?>
            <div class="attachments">
                <a href="<?= e(media_url((int) $request['cover_id'])) ?>" target="_blank" rel="noopener">
                    <img src="<?= e(media_url((int) $request['cover_id'])) ?>" alt="Request cover photo" loading="lazy">
                </a>
            </div>
        <?php endif; ?>
    </section>

    <section class="panel">
        <div class="section-title"><h2>Supporting attachments</h2></div>
        <?php if ($attachments): ?>
            <?php file_links($attachments); ?>
        <?php else: ?>
            <p class="subtle">No proof images or documents were attached.</p>
        <?php endif; ?>
    </section>

    <?php if ($canDecide): ?>
        <section class="panel">
            <div class="section-title"><h2>Verification decision</h2></div>
            <form method="post" action="<?= e($formUrl) ?>" class="form-grid">
                <?= csrf_field() ?>
                <label class="field">Urgency on approval
                    <select name="urgency"><?php option_list($urgencies, $request['urgency']); ?></select>
                </label>
                <label class="field span-2">Verification notes
                    <textarea name="notes" rows="3" maxlength="4000" required></textarea>
                    <span class="help-text">The beneficiary can see these notes in the request history.</span>
                </label>
                <div class="form-actions span-2">
                    <button class="button btn-primary" type="submit" name="action" value="approve">Approve request</button>
                    <button class="button btn-danger" type="submit" name="action" value="reject">Reject request</button>
                </div>
            </form>
        </section>
    <?php endif; ?>

    <?php if ($canUpdate): ?>
        <div class="detail-grid">
            <section class="panel">
                <div class="section-title"><h2>Urgency</h2></div>
                <form method="post" action="<?= e($formUrl) ?>" class="form-grid">
                    <?= csrf_field() ?>
                    <label class="field span-2">Urgency level
                        <select name="urgency" required><?php option_list($urgencies, $request['urgency']); ?></select>
                    </label>
                    <label class="field span-2">Notes (optional)
                        <textarea name="notes" rows="2" maxlength="4000"></textarea>
                    </label>
                    <div class="form-actions span-2">
                        <button class="button btn-muted" type="submit" name="action" value="urgency">Update urgency</button>
                    </div>
                </form>
            </section>
            <section class="panel">
                <div class="section-title"><h2>Close request</h2></div>
                <form method="post" action="<?= e($formUrl) ?>" class="form-grid">
                    <?= csrf_field() ?>
                    <label class="field span-2">Closure reason
                        <input name="reason" maxlength="500" required>
                    </label>
                    <label class="field span-2">Closure notes
                        <textarea name="notes" rows="2" maxlength="4000" required></textarea>
                    </label>
                    <div class="form-actions span-2">
                        <button class="button btn-danger" type="submit" name="action" value="close">Close request</button>
                    </div>
                </form>
            </section>
        </div>
    <?php endif; ?>

    <section class="panel">
        <div class="section-title"><h2>Verification history</h2></div>
        <?php if ($history): ?>
            <ul class="history-list">
                <?php foreach ($history as $record): ?>
                    <?php
                    $task = match ($record['action']) {
                        'approved' => 'Request approved',
                        'rejected' => 'Request rejected',
                        'urgency_updated' => 'Urgency updated',
                        'closed' => 'Request closed',
                        'created' => 'Official request created',
                    };
                    ?>
                    <li>
                        <div class="record-head">
                            <strong><?= e($task) ?></strong>
                            <?= badge($record['urgency']) ?>
                        </div>
                        <span class="subtle"><?= e(user_name($record)) ?> · <?= e(date_label($record['created_at'], true)) ?></span>
                        <?php if ($record['reason']): ?><p><strong>Reason</strong> <?= e($record['reason']) ?></p><?php endif; ?>
                        <?php if ($record['notes']): ?><p><?= nl2br(e($record['notes'])) ?></p><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p class="subtle">No verification actions recorded.</p>
        <?php endif; ?>
    </section>
    <?php
}
