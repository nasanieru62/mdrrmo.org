<?php
declare(strict_types=1);

function handle_donor_donations(string $page): void
{
    $donor = require_user(['donor']);
    match ($page) {
        'donate' => donor_submit_donation($donor),
        'donation' => donor_donation_detail((int) $donor['id']),
        default => donor_donation_list((int) $donor['id']),
    };
}

function donor_target(bool $request, int $id, bool $lock = false): ?array
{
    $lockingClause = $lock ? ' FOR UPDATE' : '';
    if ($request) {
        return one(
            "SELECT id, title, type, unit, target_amount, fulfilled_amount
             FROM requests WHERE id = ? AND status = 'approved'" . $lockingClause,
            [$id]
        );
    }

    return one(
        "SELECT id, title, target_amount, raised_amount AS fulfilled_amount
         FROM campaigns WHERE id = ? AND status = 'active' AND archived_at IS NULL
         AND start_date <= CURRENT_DATE AND end_date >= CURRENT_DATE" . $lockingClause,
        [$id]
    );
}

function donor_submit_donation(array $donor): void
{
    $isRequest = array_key_exists('request_id', $_GET);
    $isCampaign = array_key_exists('campaign_id', $_GET);
    if ($isRequest === $isCampaign) {
        http_error(400, 'Choose a donation target', 'Open an approved request or active campaign to make a donation.');
    }
    $targetKey = $isRequest ? 'request_id' : 'campaign_id';
    $targetId = record_id($_GET, $targetKey);
    $target = donor_target($isRequest, $targetId);
    if (!$target) {
        http_error(404, 'Donation unavailable', 'This request or campaign is currently closed to donations.');
    }
    $types = ['cash' => 'Cash', 'goods' => 'Goods', 'services' => 'Services'];
    $paymentMethods = ['gcash' => 'GCash', 'bank_card' => 'Bank card'];
    $handoffMethods = ['dropoff' => 'I will drop it off', 'pickup' => 'Request MDRRMO pickup'];
    $chosenType = $target['type'] ?? param($_POST, 'type', 'cash');
    $error = null;

    if (posted()) {
        try {
            $id = donor_record_donation($donor, $isRequest, $targetId, $types, $paymentMethods, $handoffMethods);
            flash('success', 'Donation submitted for MDRRMO review.');
            redirect('donation', ['id' => $id]);
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
            http_response_code(422);
        }
    }

    $returnUrl = url($isRequest ? 'request' : 'campaign', ['id' => $targetId]);
    $paymentDetails = [
        'GCash' => (string) config('gcash_details'),
        'Bank card' => (string) config('bank_details'),
    ];
    render('Make a donation', static function () use ($isRequest, $target, $targetKey, $targetId, $chosenType, $types, $paymentMethods, $handoffMethods, $paymentDetails, $error, $returnUrl): void {
        page_heading('Make a donation', $target['title']);
        ?>
        <section class="panel">
            <?php if ($error !== null): ?><p class="form-error" role="alert"><?= e($error) ?></p><?php endif; ?>
            <form class="form-grid" method="post" action="<?= e(url('donate', [$targetKey => $targetId])) ?>" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <?php if ($isRequest): ?>
                    <input type="hidden" name="type" value="<?= e($chosenType) ?>">
                    <div class="field"><strong>Donation type</strong><p><?= e($types[$chosenType]) ?></p></div>
                <?php else: ?>
                    <label class="field">Donation type
                        <select name="type" data-field-toggle="donation-type" required>
                            <?php option_list($types, $chosenType); ?>
                        </select>
                    </label>
                <?php endif; ?>
                <label class="field">Amount or quantity
                    <input type="number" name="amount" min="0.01" max="9999999999.99" step="0.01" inputmode="decimal" value="<?= e(param($_POST, 'amount')) ?>" required>
                    <?php if ($isRequest): ?><span class="help-text"><?= e($chosenType === 'cash' ? 'Philippine pesos' : $target['unit']) ?></span><?php endif; ?>
                </label>

                <?php if (!$isRequest || $chosenType !== 'cash'): ?>
                    <div class="form-grid span-2" data-toggle-group="donation-type" data-show-for="goods services">
                        <label class="field">Goods or service offered
                            <input name="item_name" type="text" maxlength="160" value="<?= e(param($_POST, 'item_name')) ?>">
                            <?php if ($isRequest): ?><span class="help-text">Optional. Tell MDRRMO what you’re offering.</span><?php endif; ?>
                        </label>
                        <?php if (!$isRequest): ?>
                            <label class="field">Unit
                                <input type="text" name="unit" maxlength="50" value="<?= e(param($_POST, 'unit')) ?>" placeholder="For example, packs or hours">
                            </label>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php if (!$isRequest || $chosenType === 'cash'): ?>
                    <div class="form-grid span-2" data-toggle-group="donation-type" data-show-for="cash">
                        <div class="span-2">
                            <p>Enter the reference from your completed payment. Keep card and account credentials private.</p>
                            <?php if (array_filter($paymentDetails)): ?>
                                <?php foreach (array_filter($paymentDetails) as $method => $instructions): ?>
                                    <p class="pre-line"><strong><?= e($method) ?></strong><br><?= e($instructions) ?></p>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <p class="help-text">Contact MDRRMO for current payment instructions.</p>
                            <?php endif; ?>
                        </div>
                        <label class="field">Payment method
                            <select name="payment_method" <?= $isRequest ? 'required' : '' ?>>
                                <option value="">Choose a method</option>
                                <?php option_list($paymentMethods, param($_POST, 'payment_method')); ?>
                            </select>
                        </label>
                        <label class="field">Payment reference number
                            <input type="text" name="reference_number" maxlength="120" value="<?= e(param($_POST, 'reference_number')) ?>" <?= $isRequest ? 'required' : '' ?>>
                        </label>
                    </div>
                <?php endif; ?>

                <?php if (!$isRequest || $chosenType !== 'cash'): ?>
                    <div class="form-grid span-2" data-toggle-group="donation-type" data-show-for="goods services">
                        <label class="field">Handoff method
                            <select name="handoff_method" <?= $isRequest && $chosenType === 'goods' ? 'required' : '' ?>>
                                <option value="">Choose a method</option>
                                <?php option_list($handoffMethods, param($_POST, 'handoff_method')); ?>
                            </select>
                        </label>
                        <label class="field">Handoff location
                            <input type="text" name="handoff_location" maxlength="255" value="<?= e(param($_POST, 'handoff_location')) ?>" <?= $isRequest && $chosenType === 'goods' ? 'required' : '' ?>>
                            <span class="help-text">Enter the drop-off location or collection address. Handoff details are optional for services.</span>
                        </label>
                    </div>
                <?php endif; ?>

                <label class="field span-2">Proof image
                    <input type="file" name="proof" accept="image/jpeg,image/png,image/webp" <?= $isRequest && $chosenType === 'cash' ? 'required' : '' ?>>
                    <span class="help-text">Private. Required for cash donations. JPG, PNG or WebP up to 10 MB.</span>
                </label>
                <label class="field span-2">Message to MDRRMO
                    <textarea name="message" maxlength="4000"><?= e(param($_POST, 'message')) ?></textarea>
                </label>
                <label class="check-field span-2">
                    <input type="checkbox" name="anonymous" value="1" <?= param($_POST, 'anonymous') === '1' ? 'checked' : '' ?>>
                    Show my donation as anonymous to the beneficiary.
                </label>
                <div class="form-actions span-2">
                    <button class="button btn-primary" type="submit">Submit donation</button>
                    <a class="button" href="<?= e($returnUrl) ?>">Cancel</a>
                </div>
            </form>
        </section>
        <?php
    });
}

function donor_record_donation(array $donor, bool $isRequest, int $targetId, array $types, array $paymentMethods, array $handoffMethods): int
{
    $amount = form_amount('amount', 'Donation amount or quantity');
    $message = form_text('message', 'Message', 4000, false);
    $anonymous = (int) (param($_POST, 'anonymous') === '1');
    return transaction(static function () use ($donor, $isRequest, $targetId, $types, $paymentMethods, $handoffMethods, $amount, $message, $anonymous): int {
        $target = donor_target($isRequest, $targetId, true);
        if (!$target) {
            throw new InvalidArgumentException('This request or campaign is currently closed to donations.');
        }
        $submittedType = param($_POST, 'type');
        $type = $isRequest ? $target['type'] : require_choice($submittedType, array_keys($types), 'donation type');
        if ($isRequest && $submittedType !== '' && $submittedType !== $type) {
            throw new InvalidArgumentException('Choose the type of assistance specified by the request.');
        }
        $unit = $type === 'cash' ? 'PHP' : ($isRequest ? $target['unit'] : form_text('unit', 'Unit', 50));
        $item = $type === 'cash' ? '' : form_text('item_name', 'Goods or service offered', 160, !$isRequest);
        $payment = $reference = $handoff = $location = null;
        if ($type === 'cash') {
            $payment = require_choice(param($_POST, 'payment_method'), array_keys($paymentMethods), 'payment method');
            $reference = form_text('reference_number', 'Payment reference number', 120);
        }
        $handoffSelection = param($_POST, 'handoff_method');
        $hasServiceHandoff = $type === 'services' && ($handoffSelection !== '' || param($_POST, 'handoff_location') !== '');
        if ($type === 'goods' || $hasServiceHandoff) {
            $handoff = require_choice($handoffSelection, array_keys($handoffMethods), 'handoff method');
            $location = form_text('handoff_location', 'Handoff location', 255);
        }
        $proof = upload('proof', 'private');
        if ($type === 'cash' && $proof === null) {
            throw new InvalidArgumentException('Attach a proof image for your cash donation.');
        }

        query(
            'INSERT INTO donations (donor_id, request_id, campaign_id, type, amount, unit, item_name, payment_method, reference_number,
                                    handoff_method, handoff_location, anonymous, message, proof_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$donor['id'], $isRequest ? $targetId : null, $isRequest ? null : $targetId, $type, $amount, $unit,
                $item === '' ? null : $item, $payment, $reference, $handoff, $location, $anonymous, $message === '' ? null : $message, $proof]
        );
        $id = new_id();
        notify_admins('donation', 'Donation awaiting review', 'A donor submitted a donation for MDRRMO review.', 'donation-review', ['id' => $id]);
        audit('submit_donation', 'donation', $id, ['type' => $type, 'target' => $isRequest ? 'request' : 'campaign', 'target_id' => $targetId]);
        return $id;
    });
}

function donor_donation_list(int $donorId): void
{
    $statuses = ['pending' => 'Pending review', 'approved' => 'Approved', 'confirmed' => 'Confirmed', 'rejected' => 'Rejected'];
    $status = param($_GET, 'status');
    $status = array_key_exists($status, $statuses) ? $status : '';
    $params = [$donorId];
    $where = ' WHERE d.donor_id = ?';
    if ($status !== '') {
        $where .= ' AND d.status = ?';
        $params[] = $status;
    }

    $total = (int) one('SELECT COUNT(*) AS total FROM donations AS d' . $where, $params)['total'];
    $pageSize = 25;
    $pageCount = max(1, (int) ceil($total / $pageSize));
    $pageNumber = min($pageCount, max(1, (int) param($_GET, 'p', '1')));
    $statement = db()->prepare(
        'SELECT d.id, d.request_id, d.campaign_id, d.type, d.amount, d.unit, d.status, d.created_at,
                COALESCE(r.title, c.title) AS target_title
         FROM donations AS d LEFT JOIN requests AS r ON r.id = d.request_id
         LEFT JOIN campaigns AS c ON c.id = d.campaign_id' . $where . '
         ORDER BY d.id DESC LIMIT ? OFFSET ?'
    );
    foreach ($params as $index => $value) {
        $statement->bindValue($index + 1, $value);
    }
    $statement->bindValue(count($params) + 1, $pageSize, PDO::PARAM_INT);
    $statement->bindValue(count($params) + 2, ($pageNumber - 1) * $pageSize, PDO::PARAM_INT);
    $statement->execute();
    $donations = $statement->fetchAll();

    render('My donations', static function () use ($statuses, $status, $donations, $pageNumber, $pageCount): void {
        page_heading('My donations', 'Track contributions and see MDRRMO verification and receipt details.', 'requests', 'Browse requests');
        ?>
        <section class="panel">
            <form class="filter-bar" method="get" action="<?= e(base_path() . '/index.php') ?>">
                <input type="hidden" name="page" value="donations">
                <label class="field">Status
                    <select name="status"><?php option_list(['' => 'All statuses'] + $statuses, $status); ?></select>
                </label>
                <button type="submit" class="button btn-primary">Apply filter</button>
            </form>
            <?php if (!$donations): ?>
                <?php empty_state($status === '' ? 'No donations yet' : 'No donations match this status', $status === '' ? 'Choose an assistance request or a campaign to make your first contribution.' : 'Choose another status to see more donations.'); ?>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <caption class="sr-only">Your donations</caption>
                        <thead><tr><th scope="col">Contribution</th><th scope="col">Amount or quantity</th><th scope="col">Submitted</th><th scope="col">Status</th><th scope="col">Action</th></tr></thead>
                        <tbody>
                        <?php foreach ($donations as $donation): ?>
                            <tr>
                                <th scope="row" data-label="Contribution"><?= e($donation['target_title']) ?><small><?= $donation['request_id'] ? 'Assistance request' : 'Campaign' ?></small></th>
                                <td data-label="Amount or quantity"><?= e(donor_amount_label($donation)) ?></td>
                                <td data-label="Submitted"><?= e(date_label($donation['created_at'])) ?></td>
                                <td data-label="Status"><?= badge($donation['status']) ?></td>
                                <td data-label="Action"><a class="button btn-muted" href="<?= e(url('donation', ['id' => $donation['id']])) ?>">View donation</a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($pageCount > 1): ?>
                    <nav class="form-actions pagination" aria-label="Donation pages">
                        <p class="subtle">Page <?= e($pageNumber) ?> of <?= e($pageCount) ?></p>
                        <?php if ($pageNumber > 1): ?><a class="button" href="<?= e(url('donations', ['status' => $status, 'p' => $pageNumber - 1])) ?>">Previous page</a><?php endif; ?>
                        <?php if ($pageNumber < $pageCount): ?><a class="button" href="<?= e(url('donations', ['status' => $status, 'p' => $pageNumber + 1])) ?>">Next page</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <?php
    });
}

function donor_donation_detail(int $donorId): void
{
    $id = record_id($_GET);
    $donation = one(
        'SELECT d.*, COALESCE(r.title, c.title) AS target_title, r.status AS request_status,
                c.status AS campaign_status, c.archived_at AS campaign_archived,
                h.method AS receipt_method, h.received_at, h.location AS receipt_location, h.notes AS receipt_notes,
                m.original_name, m.mime_type
         FROM donations AS d LEFT JOIN requests AS r ON r.id = d.request_id
         LEFT JOIN campaigns AS c ON c.id = d.campaign_id
         LEFT JOIN donation_receipts AS h ON h.donation_id = d.id
         LEFT JOIN media_uploads AS m ON m.id = d.proof_id
         WHERE d.id = ? AND d.donor_id = ?',
        [$id, $donorId]
    );
    if (!$donation) {
        http_error(404, 'Donation unavailable', 'The donation could not be opened.');
    }

    render('Donation details', static function () use ($donation): void {
        page_heading('Donation details', $donation['target_title']);
        ?>
        <div class="stack">
            <section class="panel">
                <div class="record-meta"><?= badge($donation['status']) ?> <span>Submitted <?= e(date_label($donation['created_at'], true)) ?></span></div>
                <dl>
                    <dt>Donation type</dt><dd><?= e(ucfirst($donation['type'])) ?></dd>
                    <dt>Amount or quantity</dt><dd><?= e(donor_amount_label($donation)) ?></dd>
                    <?php if ($donation['item_name']): ?><dt>Goods or service</dt><dd><?= e($donation['item_name']) ?></dd><?php endif; ?>
                    <?php if ($donation['payment_method']): ?>
                        <dt>Payment method</dt><dd><?= $donation['payment_method'] === 'gcash' ? 'GCash' : 'Bank card' ?></dd>
                        <dt>Payment reference</dt><dd><?= e($donation['reference_number']) ?></dd>
                    <?php endif; ?>
                    <?php if ($donation['handoff_method']): ?>
                        <dt>Requested handoff</dt><dd><?= e(donor_handoff_label($donation['handoff_method'])) ?></dd>
                        <dt>Handoff location</dt><dd><?= e($donation['handoff_location']) ?></dd>
                    <?php endif; ?>
                    <dt>Donor visibility</dt><dd><?= $donation['anonymous'] ? 'Anonymous to the beneficiary' : 'Name visible to the beneficiary' ?></dd>
                    <?php if ($donation['message']): ?><dt>Your message</dt><dd class="pre-line"><?= e($donation['message']) ?></dd><?php endif; ?>
                    <?php if ($donation['reviewed_at']): ?><dt>Reviewed</dt><dd><?= e(date_label($donation['reviewed_at'], true)) ?></dd><?php endif; ?>
                    <?php if ($donation['review_notes']): ?><dt>Review notes</dt><dd class="pre-line"><?= e($donation['review_notes']) ?></dd><?php endif; ?>
                    <?php if ($donation['confirmed_at']): ?><dt>Confirmed</dt><dd><?= e(date_label($donation['confirmed_at'], true)) ?></dd><?php endif; ?>
                </dl>
                <?php if ($donation['proof_id']): ?>
                    <h2>Proof image</h2>
                    <?php file_links([['media_id' => $donation['proof_id'], 'original_name' => $donation['original_name'], 'mime_type' => $donation['mime_type']]]); ?>
                <?php endif; ?>
                <div class="form-actions">
                    <a class="button btn-muted" href="<?= e(url('donations')) ?>">Back to my donations</a>
                    <?php if (in_array($donation['request_status'], ['approved', 'fulfilled'], true)): ?>
                        <a class="button" href="<?= e(url('request', ['id' => $donation['request_id']])) ?>">View assistance request</a>
                    <?php elseif ($donation['campaign_id'] && !$donation['campaign_archived'] && in_array($donation['campaign_status'], ['active', 'completed'], true)): ?>
                        <a class="button" href="<?= e(url('campaign', ['id' => $donation['campaign_id']])) ?>">View campaign</a>
                    <?php endif; ?>
                </div>
            </section>
            <?php if ($donation['received_at']): ?>
                <section class="panel">
                    <h2>Receipt details</h2>
                    <dl>
                        <dt>Method</dt><dd><?= e(donor_handoff_label($donation['receipt_method'])) ?></dd>
                        <dt>Received</dt><dd><?= e(date_label($donation['received_at'], true)) ?></dd>
                        <dt>Location</dt><dd><?= e($donation['receipt_location']) ?></dd>
                        <?php if ($donation['receipt_notes']): ?><dt>Notes</dt><dd class="pre-line"><?= e($donation['receipt_notes']) ?></dd><?php endif; ?>
                    </dl>
                </section>
            <?php endif; ?>
        </div>
        <?php
    });
}

function donor_amount_label(array $donation): string
{
    return $donation['type'] === 'cash' ? money($donation['amount']) : quantity($donation['amount']) . ' ' . $donation['unit'];
}

function donor_handoff_label(string $method): string
{
    return match ($method) {
        'dropoff' => 'Donor drop-off',
        'pickup' => 'MDRRMO pickup',
        default => '—',
    };
}
