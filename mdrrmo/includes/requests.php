<?php
declare(strict_types=1);

function handle_requests(string $page): void
{
    match ($page) {
        'request-new' => request_create(),
        'request' => request_detail(),
        default => request_list(),
    };
}

function request_urgencies(): array
{
    return ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'critical' => 'Critical'];
}

function request_types(): array
{
    return ['cash' => 'Cash', 'goods' => 'Goods', 'services' => 'Services'];
}

function request_categories(): array
{
    $categories = rows('SELECT id, name FROM request_categories ORDER BY name');
    return array_column($categories, 'name', 'id');
}

function request_list(): void
{
    $viewer = current_user();
    $role = $viewer['role'] ?? null;
    $privileged = in_array($role, ['beneficiary', 'admin'], true);
    $categories = request_categories();
    $urgencies = request_urgencies();
    $statuses = [
        'pending' => 'Pending review',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
        'fulfilled' => 'Fulfilled',
        'closed' => 'Closed',
    ];
    $category = param($_GET, 'category');
    $urgency = param($_GET, 'urgency');
    $status = param($_GET, 'status');
    $category = array_key_exists($category, $categories) ? $category : '';
    $urgency = array_key_exists($urgency, $urgencies) ? $urgency : '';
    $status = $privileged && array_key_exists($status, $statuses) ? $status : '';

    $conditions = [];
    $params = [];
    if ($role === 'beneficiary') {
        $conditions[] = 'r.beneficiary_id = ?';
        $params[] = $viewer['id'];
    } elseif ($role !== 'admin') {
        $conditions[] = "r.status IN ('approved', 'fulfilled')";
    }
    if ($category !== '') {
        $conditions[] = 'r.category_id = ?';
        $params[] = $category;
    }
    if ($urgency !== '') {
        $conditions[] = 'r.urgency = ?';
        $params[] = $urgency;
    }
    if ($status !== '') {
        $conditions[] = 'r.status = ?';
        $params[] = $status;
    }

    $where = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
    $total = (int) one('SELECT COUNT(*) AS total FROM requests AS r' . $where, $params)['total'];
    $pageSize = 24;
    $pageCount = max(1, (int) ceil($total / $pageSize));
    $page = min($pageCount, max(1, (int) param($_GET, 'p', '1')));

    $statement = db()->prepare(
        "SELECT r.id, r.title, r.type, r.target_amount, r.fulfilled_amount, r.unit, r.status, r.urgency,
                r.target_date, r.cover_id, creator.role AS creator_role, c.name AS category
         FROM requests AS r JOIN request_categories AS c ON c.id = r.category_id
         JOIN users AS creator ON creator.id = r.created_by" . $where . "
         ORDER BY FIELD(r.status, 'pending', 'approved', 'fulfilled', 'rejected', 'closed'),
                  FIELD(r.urgency, 'critical', 'high', 'normal', 'low'), r.id DESC
         LIMIT ? OFFSET ?"
    );
    foreach ($params as $index => $value) {
        $statement->bindValue($index + 1, $value);
    }
    $statement->bindValue(count($params) + 1, $pageSize, PDO::PARAM_INT);
    $statement->bindValue(count($params) + 2, ($page - 1) * $pageSize, PDO::PARAM_INT);
    $statement->execute();
    $requests = $statement->fetchAll();

    [$title, $description, $newLabel] = match ($role) {
        'admin' => ['Assistance requests', 'Review submissions and track verified requests.', 'Create official request'],
        'beneficiary' => ['My requests', 'Track verification decisions and see the assistance you’ve received.', 'Request assistance'],
        default => ['Assistance requests', 'Browse verified community needs across Polomolok.', ''],
    };
    $filters = array_filter(['category' => $category, 'urgency' => $urgency, 'status' => $status]);
    render($title, static function () use ($title, $description, $newLabel, $categories, $urgencies, $statuses, $filters, $privileged, $requests, $role, $total, $page, $pageCount): void {
        page_heading($title, $description, $newLabel !== '' ? 'request-new' : null, $newLabel);
        ?>
        <section class="panel" aria-label="Request filters">
            <form class="filter-bar" method="get" action="<?= e(base_path() . '/index.php') ?>">
                <input type="hidden" name="page" value="requests">
                <label class="field">Category
                    <select name="category"><?php option_list(['' => 'All categories'] + $categories, $filters['category'] ?? ''); ?></select>
                </label>
                <label class="field">Urgency
                    <select name="urgency"><?php option_list(['' => 'All urgency levels'] + $urgencies, $filters['urgency'] ?? ''); ?></select>
                </label>
                <?php if ($privileged): ?>
                    <label class="field">Status
                        <select name="status"><?php option_list(['' => 'All statuses'] + $statuses, $filters['status'] ?? ''); ?></select>
                    </label>
                <?php endif; ?>
                <button type="submit" class="button btn-primary">Apply filters</button>
                <?php if ($filters): ?><a class="button" href="<?= e(url('requests')) ?>">Clear filters</a><?php endif; ?>
            </form>
            <p class="subtle"><?= e($total) ?> <?= $total === 1 ? 'request' : 'requests' ?></p>
        </section>
        <?php if (!$requests): ?>
            <div class="panel">
                <?php empty_state(
                    $filters ? 'No matching requests' : 'No requests yet',
                    $filters ? 'Try changing your filters.' : ($role === 'beneficiary' ? 'Use Request assistance to submit a request to MDRRMO.' : 'Requests will appear here as they become available.')
                ); ?>
            </div>
        <?php else: ?>
            <div class="card-grid section-title">
                <?php foreach ($requests as $request): ?>
                    <article class="panel request-card">
                        <?php if ($request['cover_id']): ?>
                            <img class="card-cover" src="<?= e(media_url((int) $request['cover_id'])) ?>" alt="" loading="lazy">
                        <?php endif; ?>
                        <p class="record-meta"><?= e($request['category']) ?> <span>·</span> <?= e(ucfirst($request['type'])) ?></p>
                        <h2 class="pre-line"><?= e($request['title']) ?></h2>
                        <p class="record-meta">
                            <?= badge($request['status']) ?> <?= badge($request['urgency']) ?>
                            <?php if ($request['creator_role'] === 'admin'): ?><span>Official request</span><?php endif; ?>
                        </p>
                        <dl>
                            <dt>Target date</dt><dd><?= e(date_label($request['target_date'])) ?></dd>
                            <dt>Received</dt><dd><?= e(request_quantity_label($request, 'fulfilled_amount')) ?> of <?= e(request_quantity_label($request, 'target_amount')) ?></dd>
                        </dl>
                        <?php progress_meter($request['fulfilled_amount'], $request['target_amount']); ?>
                        <div class="form-actions">
                            <a class="button btn-muted" href="<?= e(url('request', ['id' => $request['id']])) ?>">View request</a>
                            <?php if ($role === 'admin' && $request['status'] === 'pending'): ?>
                                <a class="button btn-primary" href="<?= e(url('request-review', ['id' => $request['id']])) ?>">Review</a>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
            <?php if ($pageCount > 1): ?>
                <nav class="form-actions pagination" aria-label="Request pages">
                    <p class="subtle">Page <?= e($page) ?> of <?= e($pageCount) ?></p>
                    <?php if ($page > 1): ?><a class="button" href="<?= e(url('requests', $filters + ['p' => $page - 1])) ?>">Previous page</a><?php endif; ?>
                    <?php if ($page < $pageCount): ?><a class="button" href="<?= e(url('requests', $filters + ['p' => $page + 1])) ?>">Next page</a><?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif;
    });
}

function request_create(): void
{
    $creator = require_user(['beneficiary', 'admin']);
    $official = $creator['role'] === 'admin';
    $categories = request_categories();
    $types = request_types();
    $urgencies = request_urgencies();
    $error = null;
    if (posted()) {
        try {
            $categoryId = record_id($_POST, 'category_id');
            if (!array_key_exists($categoryId, $categories)) {
                throw new InvalidArgumentException('Choose an available request category.');
            }
            $type = require_choice(param($_POST, 'type'), array_keys($types), 'assistance type');
            $urgency = $official ? require_choice(param($_POST, 'urgency', 'normal'), array_keys($urgencies), 'urgency level') : 'normal';
            $beneficiaryId = $official
                ? (param($_POST, 'beneficiary_id') === '' ? null : record_id($_POST, 'beneficiary_id'))
                : (int) $creator['id'];
            $title = form_text('title', 'Request title', 160);
            $description = form_text('description', 'Description', 6000);
            $target = form_amount('target_amount', 'Target amount or quantity');
            $unit = $type === 'cash' ? 'PHP' : form_text('unit', 'Unit', 50);
            $targetDate = form_date('target_date', 'target date');

            $requestId = transaction(static function () use ($creator, $official, $categoryId, $type, $urgency, $beneficiaryId, $title, $description, $target, $unit, $targetDate): int {
                if ($official && $beneficiaryId !== null && !one("SELECT id FROM users WHERE id = ? AND role = 'beneficiary' AND status = 'active' FOR UPDATE", [$beneficiaryId])) {
                    throw new InvalidArgumentException('Choose an active beneficiary.');
                }
                $coverId = upload('cover', 'request-cover');
                $proof = uploads('proof', 'private');
                $documents = uploads('documents', 'private', ['document']);
                $status = $official ? 'approved' : 'pending';
                query(
                    'INSERT INTO requests (beneficiary_id, category_id, type, title, description, target_amount, unit, target_date, status, urgency, cover_id, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$beneficiaryId, $categoryId, $type, $title, $description, $target, $unit, $targetDate, $status, $urgency, $coverId, $creator['id']]
                );
                $id = new_id();
                foreach (['proof' => $proof, 'document' => $documents] as $kind => $attachments) {
                    foreach ($attachments as $mediaId) {
                        query('INSERT INTO request_attachments (request_id, media_id, kind) VALUES (?, ?, ?)', [$id, $mediaId, $kind]);
                        if ($official && $beneficiaryId !== null) {
                            grant_media($mediaId, $beneficiaryId);
                        }
                    }
                }
                if ($official) {
                    query("INSERT INTO request_verifications (request_id, admin_id, action, urgency) VALUES (?, ?, 'created', ?)", [$id, $creator['id'], $urgency]);
                    if ($beneficiaryId !== null) {
                        notify($beneficiaryId, 'request', 'Official request published', 'MDRRMO published an assistance request associated with your account.', 'request', ['id' => $id]);
                    }
                } else {
                    notify_admins('request', 'Assistance request awaiting review', 'A beneficiary submitted an assistance request.', 'request-review', ['id' => $id]);
                    notify($beneficiaryId, 'request', 'Assistance request submitted', 'You can follow the verification decision in My Requests.', 'request', ['id' => $id]);
                }
                audit($official ? 'create_official_request' : 'submit_request', 'request', $id, ['type' => $type, 'status' => $status]);
                return $id;
            });
            flash('success', $official ? 'Official assistance request published.' : 'Your request was submitted for MDRRMO review.');
            redirect('request', ['id' => $requestId]);
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        }
    }

    $beneficiaries = $official
        ? rows("SELECT id, first_name, last_name, barangay FROM users WHERE role = 'beneficiary' AND status = 'active' ORDER BY last_name, first_name, id")
        : [];
    $title = $official ? 'Create official request' : 'Request assistance';
    render($title, static function () use ($title, $official, $categories, $types, $urgencies, $beneficiaries, $error): void {
        page_heading($title, $official ? 'Publish a verified need on behalf of MDRRMO.' : 'Tell MDRRMO what kind of assistance you need.');
        ?>
        <section class="panel">
            <?php if ($error): ?><p class="form-error" role="alert"><?= e($error) ?></p><?php endif; ?>
            <form class="form-grid" method="post" action="<?= e(url('request-new')) ?>" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <label class="field span-2">Request title<input type="text" name="title" maxlength="160" value="<?= e(param($_POST, 'title')) ?>" required></label>
                <label class="field">Category
                    <select name="category_id" required><option value="">Choose a category</option><?php option_list($categories, param($_POST, 'category_id')); ?></select>
                </label>
                <label class="field">Assistance type
                    <select name="type" data-field-toggle="request-type" required><option value="">Choose a type</option><?php option_list($types, param($_POST, 'type')); ?></select>
                </label>
                <label class="field">Target amount or quantity
                    <input type="number" name="target_amount" min="0.01" max="9999999999.99" step="0.01" inputmode="decimal" value="<?= e(param($_POST, 'target_amount')) ?>" required>
                </label>
                <label class="field" data-toggle-group="request-type" data-show-for="goods services">Unit for goods or services
                    <input type="text" name="unit" maxlength="50" value="<?= e(param($_POST, 'unit')) ?>" placeholder="For example, packs or hours">
                    <span class="help-text">Cash requests use Philippine pesos.</span>
                </label>
                <label class="field">Target date<input type="date" name="target_date" value="<?= e(param($_POST, 'target_date')) ?>" required></label>
                <?php if ($official): ?>
                    <label class="field">Urgency<select name="urgency" required><?php option_list($urgencies, param($_POST, 'urgency', 'normal')); ?></select></label>
                    <label class="field span-2">Associated beneficiary
                        <select name="beneficiary_id">
                            <option value="">Municipal request without an individual beneficiary</option>
                            <?php foreach ($beneficiaries as $beneficiary): ?>
                                <option value="<?= e($beneficiary['id']) ?>" <?= param($_POST, 'beneficiary_id') === (string) $beneficiary['id'] ? 'selected' : '' ?>><?= e(user_name($beneficiary) . ' · ' . $beneficiary['barangay']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                <?php endif; ?>
                <label class="field span-2">Description
                    <textarea name="description" maxlength="6000" required><?= e(param($_POST, 'description')) ?></textarea>
                    <span class="help-text">Approved requests are public. Keep contact details and sensitive records in private attachments.</span>
                </label>
                <label class="field">Cover image
                    <input type="file" name="cover" accept="image/jpeg,image/png,image/webp">
                    <span class="help-text">The cover is public after approval. Avoid images containing personal details.</span>
                </label>
                <label class="field">Proof images
                    <input type="file" name="proof[]" accept="image/jpeg,image/png,image/webp" multiple>
                    <span class="help-text">Private. Up to 10 images including the cover, with a 10 MB limit per file.</span>
                </label>
                <label class="field">Supporting documents
                    <input type="file" name="documents[]" accept="application/pdf" multiple>
                    <span class="help-text">Private PDF files up to 10 MB each.</span>
                </label>
                <div class="form-actions span-2">
                    <button class="button btn-primary" type="submit"><?= $official ? 'Publish request' : 'Submit for review' ?></button>
                    <a class="button" href="<?= e(url('requests')) ?>">Cancel</a>
                </div>
            </form>
        </section>
        <?php
    });
}

function request_detail(): void
{
    $id = record_id($_GET);
    $viewer = current_user();
    $admin = ($viewer['role'] ?? null) === 'admin';
    $request = one(
        'SELECT r.*, c.name AS category, u.first_name, u.last_name, u.barangay, creator.role AS creator_role
         FROM requests AS r JOIN request_categories AS c ON c.id = r.category_id
         JOIN users AS creator ON creator.id = r.created_by
         LEFT JOIN users AS u ON u.id = r.beneficiary_id WHERE r.id = ?',
        [$id]
    );
    $ownRequest = $request && $viewer && (int) $request['beneficiary_id'] === (int) $viewer['id'];
    $private = $admin || $ownRequest;
    if (!$request || (!$private && !in_array($request['status'], ['approved', 'fulfilled'], true))) {
        http_error(404, 'Request unavailable', 'The assistance request could not be opened.');
    }
    $attachments = $reviews = $donations = [];
    if ($private) {
        $attachments = rows(
            'SELECT a.media_id, a.kind, m.original_name, m.mime_type FROM request_attachments AS a
             JOIN media_uploads AS m ON m.id = a.media_id WHERE a.request_id = ? ORDER BY a.kind, a.media_id',
            [$id]
        );
        $reviews = rows(
            'SELECT v.action, v.urgency, v.reason, v.notes, v.created_at, u.first_name, u.last_name
             FROM request_verifications AS v JOIN users AS u ON u.id = v.admin_id
             WHERE v.request_id = ? ORDER BY v.id DESC',
            [$id]
        );
        $donations = rows(
            "SELECT d.type, d.amount, d.unit, d.anonymous, d.confirmed_at, u.first_name, u.last_name
             FROM donations AS d JOIN users AS u ON u.id = d.donor_id
             WHERE d.request_id = ? AND d.status = 'confirmed' ORDER BY d.confirmed_at DESC, d.id DESC",
            [$id]
        );
    }

    render($request['title'], static function () use ($request, $viewer, $admin, $private, $attachments, $reviews, $donations): void {
        $id = (int) $request['id'];
        $donor = ($viewer['role'] ?? null) === 'donor';
        page_heading($request['title'], $request['category'], $admin ? 'request-review' : null, 'Manage verification', ['id' => $id]);
        ?>
        <div class="stack">
            <section class="panel">
                <?php if ($request['cover_id']): ?>
                    <img class="card-cover" src="<?= e(media_url((int) $request['cover_id'])) ?>" alt="">
                <?php endif; ?>
                <div class="record-meta">
                    <?= badge($request['status']) ?> <?= badge($request['urgency']) ?>
                    <?php if ($request['creator_role'] === 'admin'): ?><span>Official request</span><?php endif; ?>
                </div>
                <dl>
                    <dt>Assistance type</dt><dd><?= e(ucfirst($request['type'])) ?></dd>
                    <dt>Target date</dt><dd><?= e(date_label($request['target_date'])) ?></dd>
                    <dt>Received</dt><dd><?= e(request_quantity_label($request, 'fulfilled_amount')) ?> of <?= e(request_quantity_label($request, 'target_amount')) ?></dd>
                    <?php if ($private && $request['beneficiary_id']): ?>
                        <dt>Beneficiary</dt><dd><?= e(user_name($request)) ?> · <?= e($request['barangay']) ?></dd>
                    <?php endif; ?>
                </dl>
                <?php progress_meter($request['fulfilled_amount'], $request['target_amount']); ?>
                <h2 class="section-title">About the request</h2>
                <p class="pre-line"><?= e($request['description']) ?></p>

                <div class="form-actions">
                    <?php if ($donor && $request['status'] === 'approved'): ?>
                        <a class="button btn-primary" href="<?= e(url('donate', ['request_id' => $id])) ?>">Donate</a>
                    <?php elseif (!$viewer && $request['status'] === 'approved'): ?>
                        <a class="button btn-primary" href="<?= e(url('login')) ?>">Sign in to donate</a>
                    <?php endif; ?>
                    <?php if ($donor && $request['beneficiary_id']): ?>
                        <a class="button" href="<?= e(url('inbox', ['beneficiary_id' => $request['beneficiary_id']])) ?>">Message the beneficiary</a>
                    <?php endif; ?>
                    <a class="button" href="<?= e(url('requests')) ?>">Back to requests</a>
                </div>
            </section>
            <?php if ($private): ?>
                <?php if ($attachments): ?>
                    <section class="panel">
                        <h2>Private attachments</h2>
                        <?php file_links($attachments); ?>
                    </section>
                <?php endif; ?>
                <section class="panel">
                    <h2>Verification history</h2>
                    <?php if (!$reviews): ?>
                        <?php empty_state('No verification decisions yet'); ?>
                    <?php else: ?>
                        <?php foreach ($reviews as $index => $review): ?>
                            <?php if ($index > 0): ?><hr><?php endif; ?>
                            <p class="record-meta">
                                <strong><?= e(match ($review['action']) {
                                    'created' => 'Official request published',
                                    'urgency_updated' => 'Urgency updated',
                                    default => status_label($review['action']),
                                }) ?></strong>
                                <span><?= e(date_label($review['created_at'], true)) ?></span>
                                <?php if ($admin): ?><span><?= e(user_name($review)) ?></span><?php endif; ?>
                            </p>
                            <dl>
                                <dt>Urgency</dt><dd><?= badge($review['urgency']) ?></dd>
                                <?php if ($review['reason']): ?><dt>Reason</dt><dd class="pre-line"><?= e($review['reason']) ?></dd><?php endif; ?>
                                <?php if ($review['notes']): ?><dt>Admin notes</dt><dd class="pre-line"><?= e($review['notes']) ?></dd><?php endif; ?>
                            </dl>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </section>
                <section class="panel">
                    <h2>Donations received</h2>
                    <?php if (!$donations): ?>
                        <?php empty_state('No confirmed donations yet'); ?>
                    <?php else: ?>
                        <div class="table-wrap">
                            <table>
                                <thead><tr><th scope="col">Donor</th><th scope="col">Amount or quantity</th><th scope="col">Confirmed</th></tr></thead>
                                <tbody>
                                <?php foreach ($donations as $donation): ?>
                                    <tr>
                                        <th scope="row"><?= e($donation['anonymous'] ? 'Anonymous donor' : user_name($donation)) ?></th>
                                        <td data-label="Amount or quantity"><?= e(request_quantity_label($donation, 'amount')) ?></td>
                                        <td data-label="Confirmed"><?= e(date_label($donation['confirmed_at'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
        </div>
        <?php
    });
}

function request_quantity_label(array $request, string $field): string
{
    return $request['type'] === 'cash'
        ? money($request[$field])
        : quantity($request[$field]) . ' ' . $request['unit'];
}
