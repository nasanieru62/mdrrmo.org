<?php

declare(strict_types=1);

function handle_admin_distribution_detail(): void
{
    $staff = require_user(['admin']);
    $id = record_id($_GET);
    if (posted()) {
        admin_distribution_update($id, (int) $staff['id']);
        redirect('distribution-manage', ['id' => $id]);
    }

    $distribution = one(
        "SELECT d.*, r.title AS request_title, r.type AS request_type, u.first_name, u.last_name,
         author.first_name AS author_first, author.last_name AS author_last
         FROM distributions d LEFT JOIN requests r ON r.id = d.request_id
         LEFT JOIN users u ON u.id = d.beneficiary_id JOIN users author ON author.id = d.created_by
         WHERE d.id = ?",
        [$id]
    );
    if ($distribution === null) {
        http_error(404, 'Distribution unavailable', 'The distribution could not be found.');
    }

    $inventory = $distribution['status'] === 'scheduled'
        ? rows('SELECT id, name, type, unit, quantity FROM inventory WHERE quantity > 0 ORDER BY type, name, id')
        : [];
    $released = rows(
        "SELECT i.name, i.type, i.unit, di.quantity
         FROM distribution_items di JOIN inventory i ON i.id = di.inventory_id
         WHERE di.distribution_id = ? ORDER BY i.type, i.name, i.id",
        [$id]
    );
    $proof = rows(
        "SELECT m.id, m.original_name, m.mime_type FROM distribution_images p
         JOIN media_uploads m ON m.id = p.media_id WHERE p.distribution_id = ? ORDER BY m.id",
        [$id]
    );
    $cancellation = $distribution['status'] === 'cancelled'
        ? one("SELECT JSON_UNQUOTE(JSON_EXTRACT(details, '$.reason')) AS reason FROM activity_logs
               WHERE entity = 'distribution' AND entity_id = ? AND action = 'distribution.cancelled' ORDER BY id DESC LIMIT 1", [$id])
        : null;

    render('Manage distribution', static function () use ($distribution, $inventory, $released, $proof, $cancellation): void {
        admin_distribution_detail($distribution, $inventory, $released, $proof, $cancellation);
    });
}

function distribution_release_quantities(mixed $input): array
{
    if (!is_array($input)) {
        throw new InvalidArgumentException('Enter a valid quantity for each stock item to release.');
    }

    $quantities = [];
    foreach ($input as $key => $value) {
        if (!is_string($value)) {
            throw new InvalidArgumentException('Enter a valid quantity for each stock item to release.');
        }
        $value = trim($value);
        if ($value === '') {
            continue;
        }

        $id = filter_var($key, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || isset($quantities[$id]) || preg_match('/^\d{1,13}(?:\.\d{1,2})?$/D', $value) !== 1
            || preg_match('/[1-9]/', $value) !== 1
        ) {
            throw new InvalidArgumentException('Stock release quantities must be positive numbers with up to two decimal places.');
        }
        $quantities[$id] = $value;
    }
    ksort($quantities, SORT_NUMERIC);
    return $quantities;
}

function admin_distribution_update(int $id, int $staffId): void
{
    $action = require_choice(param($_POST, 'action'), ['release', 'complete', 'cancel'], 'distribution action');
    $quantities = $action === 'release' ? distribution_release_quantities($_POST['quantity'] ?? []) : [];
    $reason = $action === 'cancel' ? form_text('reason', 'Cancellation reason', 500, false) : '';

    $title = transaction(static function () use ($id, $staffId, $action, $quantities, $reason): string {
        $distribution = one('SELECT * FROM distributions WHERE id = ? FOR UPDATE', [$id]);
        if ($distribution === null) {
            throw new InvalidArgumentException('The distribution could not be found.');
        }

        $required = $action === 'complete' ? 'released' : 'scheduled';
        if ($distribution['status'] !== $required) {
            throw new InvalidArgumentException(match ($action) {
                'release' => 'Only scheduled distributions can release stock.',
                'complete' => 'Release the distribution before marking it complete.',
                'cancel' => 'Only distributions awaiting release can be cancelled.',
            });
        }

        [$title, $message] = match ($action) {
            'release' => release_distribution_stock($distribution, $staffId, $quantities),
            'complete' => complete_distribution_with_proof($id, $staffId),
            'cancel' => cancel_scheduled_distribution($id, $reason),
        };
        notify_distribution($distribution, $title, $message);
        return $title;
    });

    flash('success', $title . '.');
}

function release_distribution_stock(array $distribution, int $staffId, array $quantities): array
{
    $id = (int) $distribution['id'];
    if ($quantities === []) {
        $request = $distribution['request_id'] === null
            ? null
            : one('SELECT type FROM requests WHERE id = ?', [(int) $distribution['request_id']]);
        if (($request['type'] ?? null) !== 'services') {
            throw new InvalidArgumentException('Select one or more stock items to release.');
        }
    }

    foreach ($quantities as $inventoryId => $quantity) {
        $deducted = query(
            'UPDATE inventory SET quantity = quantity - CAST(? AS DECIMAL(15,2))
             WHERE id = ? AND quantity >= CAST(? AS DECIMAL(15,2))',
            [$quantity, $inventoryId, $quantity]
        );
        if ($deducted->rowCount() !== 1) {
            $stock = one('SELECT name FROM inventory WHERE id = ?', [$inventoryId]);
            throw new InvalidArgumentException($stock
                ? 'Insufficient stock for ' . $stock['name'] . '. Check the available quantity and try again.'
                : 'A selected stock item is unavailable. Reload the distribution and choose current stock.');
        }

        query('INSERT INTO distribution_items (distribution_id, inventory_id, quantity) VALUES (?, ?, ?)', [$id, $inventoryId, $quantity]);
    }
    query(
        "UPDATE distributions SET status = 'released', released_by = ?, released_at = CURRENT_TIMESTAMP WHERE id = ?",
        [$staffId, $id]
    );
    audit('distribution.released', 'distribution', $id, ['stock_lines' => count($quantities)]);
    return ['Distribution released', 'MDRRMO released assistance for your distribution. Check the details for the scheduled handoff.'];
}

function complete_distribution_with_proof(int $id, int $staffId): array
{
    $images = uploads('proof', 'distribution-proof');
    if ($images === []) {
        throw new InvalidArgumentException('Upload at least one completion proof image.');
    }

    foreach ($images as $imageId) {
        query('INSERT INTO distribution_images (distribution_id, media_id) VALUES (?, ?)', [$id, $imageId]);
    }
    query(
        "UPDATE distributions SET status = 'completed', completed_by = ?, completed_at = CURRENT_TIMESTAMP WHERE id = ?",
        [$staffId, $id]
    );
    audit('distribution.completed', 'distribution', $id, ['proof_images' => count($images)]);
    return ['Distribution completed', 'MDRRMO marked your assistance distribution complete. Completion proof is available in its details.'];
}

function cancel_scheduled_distribution(int $id, string $reason): array
{
    query("UPDATE distributions SET status = 'cancelled' WHERE id = ?", [$id]);
    audit('distribution.cancelled', 'distribution', $id, ['reason' => $reason]);
    $message = 'MDRRMO cancelled the scheduled assistance distribution.';
    if ($reason !== '') {
        $message .= ' ' . $reason;
    }
    return ['Distribution cancelled', mb_substr($message, 0, 600)];
}

function notify_distribution(array $distribution, string $title, string $message): void
{
    $params = ['id' => (int) $distribution['id']];
    if ($distribution['recipient_type'] === 'individual') {
        notify((int) $distribution['beneficiary_id'], 'distribution', $title, $message, 'distribution', $params);
        return;
    }

    $beneficiaries = rows(
        "SELECT id FROM users
         WHERE status = 'active' AND role = 'beneficiary' AND purok_confirmed = 1
           AND municipality = 'Polomolok' AND province = 'South Cotabato' AND barangay = ?",
        [$distribution['barangay']]
    );
    foreach ($beneficiaries as $beneficiary) {
        notify((int) $beneficiary['id'], 'distribution', $title, $message, 'distribution', $params);
    }
}

function admin_distribution_detail(array $distribution, array $inventory, array $released, array $proof, ?array $cancellation): void
{
    $id = (int) $distribution['id'];
    $status = $distribution['status'];
    $formUrl = url('distribution-manage', ['id' => $id]);
    $isService = $distribution['request_type'] === 'services';
    $recipient = $distribution['recipient_type'] === 'barangay'
        ? 'Barangay ' . $distribution['barangay']
        : user_name($distribution);
    page_heading('Manage distribution', $recipient, 'distributions', 'All distributions');
    ?>
    <section class="panel">
        <div class="record-head"><h2>Schedule and recipient</h2><?= badge($status) ?></div>
        <dl class="detail-list">
            <div><dt>Recipient</dt><dd><?= e($recipient) ?></dd></div>
            <div><dt>Method</dt><dd><?= $distribution['method'] === 'pickup' ? 'Pickup' : 'Delivery' ?></dd></div>
            <div><dt>Scheduled for</dt><dd><?= e(date_label($distribution['scheduled_at'], true)) ?></dd></div>
            <div><dt>Location</dt><dd><?= e($distribution['location']) ?></dd></div>
            <div><dt>Scheduled by</dt><dd><?= e(trim($distribution['author_first'] . ' ' . $distribution['author_last'])) ?></dd></div>
            <?php if ($distribution['request_id']): ?>
                <div><dt>Assistance request</dt><dd><a href="<?= e(url('request', ['id' => $distribution['request_id']])) ?>"><?= e($distribution['request_title']) ?></a></dd></div>
            <?php endif; ?>
            <?php if ($distribution['released_at']): ?><div><dt>Released</dt><dd><?= e(date_label($distribution['released_at'], true)) ?></dd></div><?php endif; ?>
            <?php if ($distribution['completed_at']): ?><div><dt>Completed</dt><dd><?= e(date_label($distribution['completed_at'], true)) ?></dd></div><?php endif; ?>
            <?php if (trim((string) ($cancellation['reason'] ?? '')) !== ''): ?><div><dt>Cancellation reason</dt><dd><?= e($cancellation['reason']) ?></dd></div><?php endif; ?>
        </dl>
        <?php if ($distribution['notes']): ?><p><?= nl2br(e($distribution['notes'])) ?></p><?php endif; ?>
    </section>

    <?php if ($status === 'scheduled'): ?>
        <section class="panel">
            <div class="section-title"><h2>Release assistance</h2></div>
            <?php if ($isService): ?>
                <p class="subtle">Stock quantities are optional for service distributions.</p>
            <?php endif; ?>
            <?php if ($inventory || $isService): ?>
                <form method="post" action="<?= e($formUrl) ?>" data-stock-release>
                    <?= csrf_field() ?>
                    <?php if ($inventory): ?>
                        <p class="help-text">Enter quantities for the items in this distribution.</p>
                        <div class="table-wrap" tabindex="0">
                            <table>
                                <caption class="sr-only">Stock available for release</caption>
                                <thead><tr><th scope="col">Inventory item</th><th scope="col">Available</th><th scope="col">Release quantity</th></tr></thead>
                                <tbody>
                                <?php foreach ($inventory as $item): ?>
                                    <tr>
                                        <th scope="row"><?= e($item['name']) ?><small class="subtle"><?= e(ucfirst($item['type'])) ?></small></th>
                                        <td><?= e(quantity($item['quantity']) . ' ' . $item['unit']) ?></td>
                                        <td>
                                            <label class="field">
                                                <span class="sr-only"><?= e($item['name']) ?> quantity to release</span>
                                                <input name="quantity[<?= e($item['id']) ?>]" type="number" min="0.01"
                                                       max="<?= e($item['quantity']) ?>" step="0.01" inputmode="decimal">
                                            </label>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                    <div class="form-actions"><button class="button btn-primary" type="submit" name="action" value="release">Release distribution</button></div>
                </form>
            <?php else: ?>
                <?php empty_state('No inventory available', 'Add stock in Inventory before releasing this distribution.'); ?>
            <?php endif; ?>
        </section>
        <section class="panel">
            <div class="section-title"><h2>Cancel distribution</h2></div>
            <form method="post" action="<?= e($formUrl) ?>" class="form-grid">
                <?= csrf_field() ?>
                <label class="field span-2">Cancellation reason (optional)
                    <textarea name="reason" maxlength="500" rows="2"></textarea>
                </label>
                <div class="form-actions span-2"><button class="button btn-danger" type="submit" name="action" value="cancel">Cancel distribution</button></div>
            </form>
        </section>
    <?php endif; ?>

    <?php if ($released): ?>
        <section class="panel">
            <div class="section-title"><h2>Released inventory</h2></div>
            <div class="table-wrap" tabindex="0">
                <table>
                    <caption class="sr-only">Stock deducted for this distribution</caption>
                    <thead><tr><th scope="col">Item</th><th scope="col">Released quantity</th></tr></thead>
                    <tbody>
                    <?php foreach ($released as $item): ?>
                        <tr><th scope="row"><?= e($item['name']) ?></th><td><?= e(quantity($item['quantity']) . ' ' . $item['unit']) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($status === 'released'): ?>
        <section class="panel">
            <div class="section-title"><h2>Complete distribution</h2></div>
            <form method="post" enctype="multipart/form-data" action="<?= e($formUrl) ?>" class="form-grid">
                <?= csrf_field() ?>
                <label class="field file-field span-2">Completion proof images
                    <input type="file" name="proof[]" accept="image/jpeg,image/png,image/webp" multiple required aria-describedby="distribution-proof-help">
                    <span class="help-text" id="distribution-proof-help">Choose 1–10 images, up to 10 MB each.</span>
                </label>
                <div class="form-actions span-2"><button class="button btn-primary" type="submit" name="action" value="complete">Mark complete</button></div>
            </form>
        </section>
    <?php elseif ($proof): ?>
        <section class="panel">
            <div class="section-title"><h2>Completion proof</h2></div>
            <?php file_links($proof); ?>
        </section>
    <?php endif; ?>
    <?php
}
