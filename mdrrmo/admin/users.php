<?php

declare(strict_types=1);

function handle_admin_users(string $page): void
{
    $administrator = require_user(['admin']);
    if ($page === 'users') {
        admin_users_list();
        return;
    }

    $id = record_id($_GET);
    if (posted()) {
        admin_manage_user((int) $administrator['id'], $id);
        redirect('user-review', ['id' => $id]);
    }

    $user = one('SELECT * FROM users WHERE id = ?', [$id]);
    if ($user === null) {
        http_error(404, 'Account unavailable', 'The account could not be found.');
    }

    $history = rows(
        "SELECT a.action, a.details, a.created_at, staff.first_name, staff.last_name
         FROM activity_logs a LEFT JOIN users staff ON staff.id = a.user_id
         WHERE a.entity = 'user' AND a.entity_id = ?
           AND a.action IN ('account.email_verified', 'account.admin_status_changed', 'account.admin_address_confirmed')
         ORDER BY a.id DESC LIMIT 20",
        [$id]
    );

    render('Review account', static function () use ($user, $history, $administrator): void {
        admin_user_review($user, $history, (int) $administrator['id']);
    });
}

function admin_users_list(): void
{
    $statuses = [
        'pending' => 'Pending review',
        'all' => 'All statuses',
        'pending_email' => 'Email verification',
        'active' => 'Active',
        'rejected' => 'Rejected',
        'suspended' => 'Suspended',
    ];
    $roles = ['all' => 'All roles', 'beneficiary' => 'Beneficiary', 'donor' => 'Donor', 'admin' => 'Admin'];
    $status = param($_GET, 'status', 'pending');
    $role = param($_GET, 'role', 'all');
    $search = mb_substr(param($_GET, 'search'), 0, 100);
    $status = array_key_exists($status, $statuses) ? $status : 'pending';
    $role = array_key_exists($role, $roles) ? $role : 'all';
    $page = max(1, (int) param($_GET, 'p', '1'));

    $conditions = [];
    $params = [];
    if ($status !== 'all') {
        $conditions[] = 'status = ?';
        $params[] = $status;
    }
    if ($role !== 'all') {
        $conditions[] = 'role = ?';
        $params[] = $role;
    }
    if ($search !== '') {
        $pattern = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $conditions[] = "(CONCAT(first_name, ' ', last_name) LIKE ? ESCAPE '!' OR email LIKE ? ESCAPE '!' OR barangay LIKE ? ESCAPE '!')";
        array_push($params, $pattern, $pattern, $pattern);
    }

    $where = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
    $total = (int) one('SELECT COUNT(*) AS total FROM users' . $where, $params)['total'];
    $pageSize = 25;
    $pageCount = max(1, (int) ceil($total / $pageSize));
    $page = min($page, $pageCount);
    $offset = ($page - 1) * $pageSize;
    $statement = db()->prepare(
        "SELECT id, first_name, last_name, email, role, barangay, purok_confirmed, status, created_at
         FROM users" . $where . "
         ORDER BY FIELD(status, 'pending', 'pending_email', 'active', 'suspended', 'rejected'), created_at DESC, id DESC
         LIMIT ? OFFSET ?"
    );
    foreach ($params as $index => $value) {
        $statement->bindValue($index + 1, $value);
    }
    $statement->bindValue(count($params) + 1, $pageSize, PDO::PARAM_INT);
    $statement->bindValue(count($params) + 2, $offset, PDO::PARAM_INT);
    $statement->execute();
    $users = $statement->fetchAll();

    render('User approvals', static function () use ($statuses, $roles, $status, $role, $search, $users, $page, $pageCount, $total): void {
        page_heading('User approvals', 'Review registrations, confirm addresses, and manage account access.');
        ?>
        <section class="panel">
            <form class="filter-bar filters" method="get" action="<?= e(base_path() . '/index.php') ?>">
                <input type="hidden" name="page" value="users">
                <label class="field">Search accounts
                    <input type="search" name="search" value="<?= e($search) ?>" maxlength="100" placeholder="Name, email or barangay">
                </label>
                <label class="field">Status
                    <select name="status"><?php option_list($statuses, $status); ?></select>
                </label>
                <label class="field">Role
                    <select name="role"><?php option_list($roles, $role); ?></select>
                </label>
                <button class="button btn-primary" type="submit">Apply filters</button>
            </form>
            <?php if (!$users): ?>
                <?php empty_state(
                    $status === 'pending' && $role === 'all' && $search === '' ? 'No registrations awaiting review' : 'No matching accounts',
                    $status === 'pending' && $role === 'all' && $search === '' ? 'New applications appear here after email verification.' : 'Try changing your search or filters.'
                ); ?>
            <?php else: ?>
                <div class="table-wrap">
                    <table>
                        <caption class="sr-only">Municipal Bayanihan accounts</caption>
                        <thead><tr><th scope="col">Account</th><th scope="col">Role</th><th scope="col">Barangay</th><th scope="col">Status</th><th scope="col">Registered</th><th scope="col">Action</th></tr></thead>
                        <tbody>
                        <?php foreach ($users as $user): ?>
                            <tr>
                                <th scope="row" data-label="Account">
                                    <?= e(user_name($user)) ?><small class="subtle"><?= e($user['email']) ?></small>
                                </th>
                                <td data-label="Role"><?= e(ucfirst($user['role'])) ?></td>
                                <td data-label="Barangay"><?= e($user['barangay'] ?: '—') ?></td>
                                <td data-label="Status"><?= badge($user['status']) ?></td>
                                <td data-label="Registered"><?= e(date_label($user['created_at'])) ?></td>
                                <td data-label="Action"><a class="button btn-muted" href="<?= e(url('user-review', ['id' => $user['id']])) ?>"><?= $user['status'] === 'pending' ? 'Review' : 'View' ?></a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <nav class="form-actions pagination" aria-label="Account pages">
                    <p class="subtle"><?= e($total) ?> <?= $total === 1 ? 'account' : 'accounts' ?> · Page <?= e($page) ?> of <?= e($pageCount) ?></p>
                    <?php
                    $filters = ['status' => $status, 'role' => $role, 'search' => $search];
                    if ($page > 1): ?>
                        <a class="button btn-muted" href="<?= e(url('users', $filters + ['p' => $page - 1])) ?>">Previous page</a>
                    <?php endif; ?>
                    <?php if ($page < $pageCount): ?>
                        <a class="button btn-muted" href="<?= e(url('users', $filters + ['p' => $page + 1])) ?>">Next page</a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        </section>
        <?php
    });
}

function admin_manage_user(int $administratorId, int $id): void
{
    $action = param($_POST, 'action');
    $choices = ['approve', 'reject', 'suspend', 'restore', 'confirm-address'];
    require_choice($action, $choices, 'account action');
    $reason = in_array($action, ['reject', 'suspend'], true) ? form_text('reason', 'Reason', 1000) : null;
    $confirmAddress = $action === 'confirm-address' || ($action === 'approve' && param($_POST, 'confirm_address') === '1');

    $message = transaction(static function () use ($administratorId, $id, $action, $reason, $confirmAddress): string {
        $locked = rows('SELECT * FROM users WHERE id IN (?, ?) ORDER BY id FOR UPDATE', [$administratorId, $id]);
        $byId = array_column($locked, null, 'id');
        $administrator = $byId[$administratorId] ?? null;
        $user = $byId[$id] ?? null;
        if ($administrator === null || $administrator['role'] !== 'admin' || $administrator['status'] !== 'active') {
            throw new InvalidArgumentException('Your staff account must be active to review this account.');
        }
        if ($user === null) {
            throw new InvalidArgumentException('The account could not be found.');
        }

        $status = $user['status'];
        $newStatus = match ($action) {
            'approve' => $status === 'pending' && $user['verified_at'] ? 'active' : null,
            'reject' => $status === 'pending' && $user['verified_at'] ? 'rejected' : null,
            'suspend' => $status === 'active' && $administratorId !== $id ? 'suspended' : null,
            'restore' => $status === 'suspended' && $user['verified_at'] ? 'active' : null,
            'confirm-address' => null,
        };

        if ($action !== 'confirm-address' && $newStatus === null) {
            throw new InvalidArgumentException('This action is unavailable for the current account status.');
        }
        if ($confirmAddress) {
            $canConfirm = $user['verified_at']
                && in_array($status, ['pending', 'active'], true)
                && !$user['purok_confirmed']
                && trim($user['region']) !== '' && trim($user['province']) !== ''
                && trim($user['municipality']) !== '' && trim($user['barangay']) !== '' && trim($user['purok']) !== '';

            if (!$canConfirm && $action === 'confirm-address') {
                throw new InvalidArgumentException('Only an unconfirmed, complete address on a verified account can be confirmed.');
            }
            if ($canConfirm) {
                query('UPDATE users SET purok_confirmed = 1 WHERE id = ?', [$id]);
                audit('account.admin_address_confirmed', 'user', $id);
                notify($id, 'verification', 'Address confirmed', 'MDRRMO staff confirmed your registered address and purok.', 'profile');
            }
        }

        if ($newStatus === null) {
            return 'Address and purok confirmed.';
        }

        query('UPDATE users SET status = ?, status_reason = ? WHERE id = ?', [$newStatus, $reason, $id]);
        audit('account.admin_status_changed', 'user', $id, ['from' => $status, 'to' => $newStatus, 'reason' => $reason]);
        [$title, $notice] = match ($action) {
            'approve' => ['Account approved', 'MDRRMO staff approved your Municipal Bayanihan account.'],
            'reject' => ['Registration rejected', 'Your registration was declined. ' . $reason],
            'suspend' => ['Account suspended', 'Your account was suspended. ' . $reason],
            'restore' => ['Account restored', 'MDRRMO staff restored your Municipal Bayanihan account.'],
        };
        notify($id, 'verification', $title, mb_substr($notice, 0, 600), 'profile');
        return $title . '.';
    });

    flash('success', $message);
}

function admin_user_review(array $user, array $history, int $administratorId): void
{
    $id = (int) $user['id'];
    $formUrl = url('user-review', ['id' => $id]);
    $status = $user['status'];
    $canReview = $status === 'pending' && $user['verified_at'];
    $canConfirmAddress = $user['verified_at'] && !$user['purok_confirmed'] && in_array($status, ['pending', 'active'], true)
        && trim($user['region']) !== '' && trim($user['province']) !== '' && trim($user['municipality']) !== ''
        && trim($user['barangay']) !== '' && trim($user['purok']) !== '';
    $canSuspend = $status === 'active' && $id !== $administratorId;
    $canRestore = $status === 'suspended' && $user['verified_at'];
    page_heading(user_name($user), 'Review account details and decide on account access.', 'users', 'All accounts', ['status' => 'all']);
    ?>
    <div class="detail-grid">
        <section class="panel">
            <div class="section-title"><h2>Account information</h2><?= badge($status) ?></div>
            <dl class="detail-list">
                <div><dt>Role</dt><dd><?= e(ucfirst($user['role'])) ?></dd></div>
                <div><dt>Email address</dt><dd><?= e($user['email']) ?></dd></div>
                <div><dt>Phone number</dt><dd><?= e($user['phone'] ?: '—') ?></dd></div>
                <div><dt>Registered</dt><dd><?= e(date_label($user['created_at'], true)) ?></dd></div>
                <div><dt>Email verification</dt><dd><?= e($user['verified_at'] ? date_label($user['verified_at'], true) : 'Awaiting verification') ?></dd></div>
                <?php if ($user['status_reason']): ?><div><dt>Decision reason</dt><dd><?= e($user['status_reason']) ?></dd></div><?php endif; ?>
            </dl>
        </section>
        <section class="panel">
            <div class="section-title"><h2>Registered address</h2><?= badge($user['purok_confirmed'] ? 'confirmed' : 'pending') ?></div>
            <dl class="detail-list">
                <?php foreach (['region' => 'Region', 'province' => 'Province', 'municipality' => 'Municipality', 'barangay' => 'Barangay', 'purok' => 'Purok'] as $field => $label): ?>
                    <div><dt><?= e($label) ?></dt><dd><?= e($user[$field] ?: '—') ?></dd></div>
                <?php endforeach; ?>
            </dl>
            <?php if ($canConfirmAddress): ?>
                <form method="post" action="<?= e($formUrl) ?>" class="form-actions">
                    <?= csrf_field() ?>
                    <button class="button btn-muted" type="submit" name="action" value="confirm-address">Confirm address and purok</button>
                </form>
            <?php endif; ?>
        </section>
    </div>
    <section class="panel">
        <div class="section-title"><h2>Government ID</h2></div>
        <?php if ($user['id_front_id'] || $user['id_back_id']): ?>
            <div class="attachments">
                <?php foreach (['id_front_id' => 'Front of government ID', 'id_back_id' => 'Back of government ID'] as $field => $label): ?>
                    <?php if ($user[$field]): ?>
                        <a href="<?= e(media_url((int) $user[$field])) ?>" target="_blank" rel="noopener">
                            <img src="<?= e(media_url((int) $user[$field])) ?>" alt="<?= e($label) ?>" loading="lazy">
                            <span><?= e($label) ?></span>
                        </a>
                    <?php endif; ?>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <p class="subtle">No identity documents on file.</p>
        <?php endif; ?>
    </section>
    <?php if ($canReview || $canRestore || $canSuspend): ?>
        <section class="panel">
            <div class="section-title"><h2>Account actions</h2></div>
            <div class="detail-grid">
                <?php if ($canReview): ?>
                    <form method="post" action="<?= e($formUrl) ?>" class="form-grid">
                        <?= csrf_field() ?>
                        <?php if ($canConfirmAddress): ?>
                            <label class="check-field span-2">
                                <input type="checkbox" name="confirm_address" value="1">
                                Confirm the address and purok at the same time
                            </label>
                        <?php endif; ?>
                        <div class="form-actions span-2">
                            <button class="button btn-primary" type="submit" name="action" value="approve">Approve account</button>
                        </div>
                    </form>
                <?php endif; ?>
                <?php if ($canRestore): ?>
                    <form method="post" action="<?= e($formUrl) ?>" class="form-actions">
                        <?= csrf_field() ?>
                        <button class="button btn-primary" type="submit" name="action" value="restore">Restore access</button>
                    </form>
                <?php endif; ?>
                <?php if ($canReview || $canSuspend): ?>
                    <form method="post" action="<?= e($formUrl) ?>" class="form-grid">
                        <?= csrf_field() ?>
                        <label class="field span-2"><?= $canReview ? 'Rejection reason' : 'Suspension reason' ?>
                            <textarea name="reason" rows="3" maxlength="1000" required></textarea>
                            <span class="help-text">The account holder can see this reason.</span>
                        </label>
                        <div class="form-actions span-2">
                            <button class="button btn-danger" type="submit" name="action" value="<?= $canReview ? 'reject' : 'suspend' ?>"><?= $canReview ? 'Reject registration' : 'Suspend account' ?></button>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>
    <section class="panel">
        <div class="section-title"><h2>Review history</h2></div>
        <?php if ($history): ?>
            <ul class="history-list">
                <?php foreach ($history as $record): ?>
                    <?php
                    $details = json_decode($record['details'], true) ?: [];
                    $description = match ($record['action']) {
                        'account.email_verified' => 'Email verified',
                        'account.admin_address_confirmed' => 'Address and purok confirmed',
                        default => 'Status changed to ' . strtolower(status_label($details['to'] ?? 'updated')),
                    };
                    $staffName = user_name($record);
                    ?>
                    <li>
                        <strong><?= e($description) ?></strong>
                        <span class="subtle"><?= e($staffName ? $staffName . ' · ' : '') ?><?= e(date_label($record['created_at'], true)) ?></span>
                        <?php if (!empty($details['reason'])): ?><p><?= e($details['reason']) ?></p><?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p class="subtle">No review actions recorded.</p>
        <?php endif; ?>
    </section>
    <?php
}
