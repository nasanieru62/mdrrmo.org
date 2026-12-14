<?php

declare(strict_types=1);

function handle_auth(string $page): void
{
    switch ($page) {
        case 'login':
            auth_login();
            return;
        case 'register':
            auth_register();
            return;
        case 'verify':
            auth_verify();
            return;
        case 'forgot':
            auth_forgot();
            return;
        case 'reset':
            auth_reset();
            return;
        case 'logout':
            auth_logout();
            return;
        case 'profile':
            auth_profile();
    }
}

function auth_input(array $source, string $key, bool $trim = true): string
{
    $value = $source[$key] ?? '';
    if (!is_string($value)) {
        return '';
    }

    return $trim ? trim($value) : $value;
}

function auth_email(array $source): string
{
    return strtolower(auth_input($source, 'email'));
}

function auth_valid_email(string $email): bool
{
    return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

function auth_validate_password(string $password, string $confirmation): void
{
    if (strlen($password) < 8 || strlen($password) > 72 || str_contains($password, "\0")) {
        throw new InvalidArgumentException('Use a password between 8 and 72 bytes long.');
    }

    if ($password !== $confirmation) {
        throw new InvalidArgumentException('The two passwords must match.');
    }
}

function auth_intro(string $heading, string $description): void
{
    ?>
    <div class="auth-heading">
        <h1><?= e($heading) ?></h1>
        <p class="subtle"><?= e($description) ?></p>
    </div>
    <?php
}

function auth_error(?string $error): void
{
    if ($error !== null) {
        ?><p class="form-error" role="alert"><?= e($error) ?></p><?php
    }
}

function auth_login(): void
{
    if ((current_user()['status'] ?? null) === 'active') {
        redirect('home');
    }

    $email = auth_email($_POST);
    $error = null;
    if (posted()) {
        $password = auth_input($_POST, 'password', false);
        if (!auth_valid_email($email) || $password === '') {
            $error = 'Enter your email address and password.';
        } else {
            [$user, $error] = auth_check_credentials($email, $password);
            if ($user !== null) {
                $error = match ($user['status']) {
                    'active' => null,
                    'pending_email' => 'Verify your email before signing in.',
                    'pending' => 'MDRRMO staff are reviewing your registration.',
                    'rejected' => 'Your registration was declined.',
                    'suspended' => 'Your account is suspended.',
                    default => 'Your account is unavailable.',
                };
                if ($error === null) {
                    session_regenerate_id(true);
                    unset($_SESSION['csrf']);
                    $_SESSION['user_id'] = (int) $user['id'];
                    audit('account.login', 'user', (int) $user['id']);
                    redirect('home');
                }

                if (($user['status_reason'] ?? '') !== '') {
                    $error .= ' ' . $user['status_reason'];
                }
            }
        }
    }

    render('Sign in', function () use ($email, $error): void {
        auth_intro('Sign in', 'Access your Municipal Bayanihan account.');
        auth_error($error);
        ?>
        <form method="post" action="<?= e(url('login')) ?>" class="form-grid">
            <?= csrf_field() ?>
            <label class="field span-2">Email address
                <input type="email" name="email" value="<?= e($email) ?>" autocomplete="username" maxlength="254" required>
            </label>
            <label class="field span-2">Password
                <input type="password" name="password" autocomplete="current-password" required>
            </label>
            <div class="form-actions span-2">
                <button class="button btn-primary" type="submit">Sign in</button>
                <a href="<?= e(url('forgot')) ?>">Forgot password?</a>
            </div>
        </form>
        <p class="help-text">New to Municipal Bayanihan? <a href="<?= e(url('register')) ?>">Create an account</a></p>
        <p class="help-text"><a href="<?= e(url('verify')) ?>">Resend verification email</a></p>
        <?php
    }, true);
}

function auth_check_credentials(string $email, string $password): array
{
    $emailKey = hash('sha256', $email);
    return transaction(function () use ($email, $emailKey, $password): array {
        query('INSERT INTO login_attempts (email_key) VALUES (?) ON DUPLICATE KEY UPDATE email_key = email_key', [$emailKey]);
        $attempt = one(
            'SELECT failed_attempts, locked_until, (locked_until > CURRENT_TIMESTAMP) AS is_locked
             FROM login_attempts WHERE email_key = ? FOR UPDATE',
            [$emailKey]
        );

        $lockedMessage = 'Too many sign-in attempts. Try again in 3 minutes.';
        if ((bool) $attempt['is_locked']) {
            return [null, $lockedMessage];
        }

        $user = one('SELECT id, password_hash, status, status_reason FROM users WHERE email = ?', [$email]);
        // Use a dummy bcrypt hash for unknown addresses to avoid a fast failure path.
        $hash = $user['password_hash'] ?? '$2y$12$Oh5FU1Won2d0MUvy8y58Hu2.HVGyXUlmyt916p5GncMZWMicgiohW';
        $validLength = strlen($password) <= 72 && !str_contains($password, "\0");
        $matches = password_verify($validLength ? $password : '', $hash);
        if ($user !== null && $validLength && $matches) {
            query('DELETE FROM login_attempts WHERE email_key = ?', [$emailKey]);
            return [$user, null];
        }

        $failures = $attempt['locked_until'] === null ? (int) $attempt['failed_attempts'] + 1 : 1;
        if ($failures >= 3) {
            query(
                'UPDATE login_attempts SET failed_attempts = 3, locked_until = CURRENT_TIMESTAMP + INTERVAL 3 MINUTE,
                 updated_at = CURRENT_TIMESTAMP WHERE email_key = ?',
                [$emailKey]
            );
            if ($user !== null) {
                audit('account.login_locked', 'user', (int) $user['id']);
            }
            return [null, $lockedMessage];
        }

        query(
            'UPDATE login_attempts SET failed_attempts = ?, locked_until = NULL, updated_at = CURRENT_TIMESTAMP WHERE email_key = ?',
            [$failures, $emailKey]
        );
        return [null, 'The email address or password is incorrect.'];
    });
}

function auth_registration_data(array $source): array
{
    return [
        'role' => array_key_exists('role', $source) ? auth_input($source, 'role') : 'beneficiary',
        'first_name' => auth_input($source, 'first_name'),
        'last_name' => auth_input($source, 'last_name'),
        'email' => auth_email($source),
        'phone' => auth_input($source, 'phone'),
        'region' => array_key_exists('region', $source) ? auth_input($source, 'region') : 'SOCCSKSARGEN (Region XII)',
        'province' => array_key_exists('province', $source) ? auth_input($source, 'province') : 'South Cotabato',
        'municipality' => array_key_exists('municipality', $source) ? auth_input($source, 'municipality') : 'Polomolok',
        'barangay' => auth_input($source, 'barangay'),
        'purok' => auth_input($source, 'purok'),
    ];
}

function auth_phone_valid(string $phone): bool
{
    if ($phone === '') {
        return true;
    }

    $digitCount = strlen(preg_replace('/[^0-9]/', '', $phone));
    return preg_match('/^\+?[0-9(). \-]{7,32}$/D', $phone) === 1 && $digitCount >= 7 && $digitCount <= 15;
}

function auth_register(): void
{
    if ((current_user()['status'] ?? null) === 'active') {
        redirect('home');
    }

    $fields = auth_registration_data(posted() ? $_POST : $_GET);
    $error = null;
    if (posted()) {
        try {
            $token = auth_create_registration(
                $fields,
                auth_input($_POST, 'password', false),
                auth_input($_POST, 'password_confirmation', false)
            );
            if (auth_deliver_link($fields['email'], 'verify', $token)) {
                flash('success', 'Check your email and follow the verification link to submit your registration for review.');
            } else {
                flash('info', 'Account created. Request a fresh verification email from the sign-in page.');
            }
            redirect('login');
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        } catch (PDOException $exception) {
            if (($exception->errorInfo[0] ?? null) !== '23000' || (int) ($exception->errorInfo[1] ?? 0) !== 1062) {
                throw $exception;
            }
            $error = 'An account already uses that email address. Sign in or reset its password.';
        }
    }

    render('Create an account', function () use ($fields, $error): void {
        auth_intro('Create an account', 'Register to give donations or request assistance in Polomolok.');
        auth_error($error);
        ?>
        <form method="post" enctype="multipart/form-data" action="<?= e(url('register')) ?>" class="form-grid">
            <?= csrf_field() ?>
            <label class="field span-2">Account type
                <select name="role" required>
                    <option value="beneficiary" <?= $fields['role'] === 'beneficiary' ? 'selected' : '' ?>>Beneficiary</option>
                    <option value="donor" <?= $fields['role'] === 'donor' ? 'selected' : '' ?>>Donor</option>
                </select>
            </label>
            <?php
            $inputs = [
                'first_name' => ['First name', 'given-name', 'text', 100, true],
                'last_name' => ['Last name', 'family-name', 'text', 100, true],
                'email' => ['Email address', 'email', 'email', 254, true],
                'phone' => ['Phone number', 'tel', 'tel', 32, false],
                'region' => ['Region', 'address-level1', 'text', 100, true],
                'province' => ['Province', 'address-level2', 'text', 100, true],
                'municipality' => ['Municipality', 'address-level3', 'text', 100, true],
                'barangay' => ['Barangay', 'address-level4', 'text', 100, true],
                'purok' => ['Purok', 'off', 'text', 100, true],
            ];
            foreach ($inputs as $name => [$label, $autocomplete, $type, $limit, $required]):
                ?>
                <label class="field"><?= e($label) ?>
                    <input type="<?= e($type) ?>" name="<?= e($name) ?>" value="<?= e($fields[$name]) ?>"
                           autocomplete="<?= e($autocomplete) ?>" maxlength="<?= e($limit) ?>" <?= $required ? 'required' : '' ?>
                           <?= $name === 'purok' ? 'aria-describedby="purok-help"' : '' ?>>
                    <?php if ($name === 'purok'): ?>
                        <span class="help-text" id="purok-help">MDRRMO staff will confirm your purok.</span>
                    <?php endif; ?>
                </label>
            <?php endforeach; ?>
            <label class="field">Password
                <input type="password" name="password" autocomplete="new-password" minlength="8" maxlength="72" required>
            </label>
            <label class="field">Confirm password
                <input type="password" name="password_confirmation" autocomplete="new-password" minlength="8" maxlength="72" required>
            </label>
            <label class="field file-field">Government ID (front)
                <input type="file" name="id_front" accept="image/jpeg,image/png,image/webp" aria-describedby="id-help" required>
            </label>
            <label class="field file-field">Government ID (back)
                <input type="file" name="id_back" accept="image/jpeg,image/png,image/webp" aria-describedby="id-help" required>
            </label>
            <p class="help-text span-2" id="id-help">Upload a clear photo of each side, up to 10 MB each. MDRRMO staff use these to review your registration.</p>
            <div class="form-actions span-2">
                <button class="button btn-primary" type="submit">Create account</button>
                <a href="<?= e(url('login')) ?>">Return to sign in</a>
            </div>
        </form>
        <?php
    }, true);
}

function auth_create_registration(array $fields, string $password, string $confirmation): string
{
    if (!in_array($fields['role'], ['beneficiary', 'donor'], true)) {
        throw new InvalidArgumentException('Choose beneficiary or donor as your account type.');
    }

    $required = [
        'first_name' => 'first name',
        'last_name' => 'last name',
        'region' => 'region',
        'province' => 'province',
        'municipality' => 'municipality',
        'barangay' => 'barangay',
        'purok' => 'purok',
    ];
    foreach ($required as $field => $label) {
        if ($fields[$field] === '' || mb_strlen($fields[$field]) > 100 || preg_match('/[\x00-\x1F\x7F]/', $fields[$field])) {
            throw new InvalidArgumentException('Enter a valid ' . $label . '.');
        }
    }

    if (!auth_valid_email($fields['email'])) {
        throw new InvalidArgumentException('Enter a valid email address.');
    }
    if (!auth_phone_valid($fields['phone'])) {
        throw new InvalidArgumentException('Enter a valid phone number.');
    }
    auth_validate_password($password, $confirmation);

    if (one('SELECT id FROM users WHERE email = ?', [$fields['email']]) !== null) {
        throw new InvalidArgumentException('An account already uses that email address. Sign in or reset its password.');
    }
    $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);

    return transaction(function () use ($fields, $hash): string {
        $front = upload('id_front', 'id');
        $back = upload('id_back', 'id');
        if ($front === null || $back === null) {
            throw new InvalidArgumentException('Upload an image of both sides of your government ID.');
        }

        query(
            'INSERT INTO users (role, email, password_hash, first_name, last_name, phone, region, province,
             municipality, barangay, purok, purok_confirmed, status, id_front_id, id_back_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?)',
            [
                $fields['role'], $fields['email'], $hash, $fields['first_name'], $fields['last_name'],
                $fields['phone'], $fields['region'], $fields['province'], $fields['municipality'],
                $fields['barangay'], $fields['purok'], 'pending_email', $front, $back,
            ]
        );
        $userId = (int) db()->lastInsertId();
        assign_media([$front, $back], $userId);
        $token = auth_issue_token($userId, 'verify');
        audit('account.register', 'user', $userId);
        return $token;
    });
}

function auth_issue_token(int $userId, string $kind): string
{
    $token = bin2hex(random_bytes(32));
    $lifetimeMinutes = $kind === 'reset' ? 60 : 1440;
    query(
        'UPDATE account_tokens SET used_at = CURRENT_TIMESTAMP WHERE user_id = ? AND kind = ? AND used_at IS NULL',
        [$userId, $kind]
    );
    query(
        'INSERT INTO account_tokens (user_id, kind, token_hash, expires_at)
         VALUES (?, ?, ?, DATE_ADD(CURRENT_TIMESTAMP, INTERVAL ? MINUTE))',
        [$userId, $kind, hash('sha256', $token), $lifetimeMinutes]
    );
    return $token;
}

function auth_deliver_link(string $email, string $kind, string $token): bool
{
    try {
        $link = absolute_url($kind, ['token' => $token]);
        if ($kind === 'reset') {
            send_mail(
                $email,
                'Reset your Municipal Bayanihan password',
                "Open this link within 60 minutes to choose a new password:\n\n" . $link
                . "\n\nIf you did not request this, you can disregard this email."
            );
            return true;
        }

        send_mail(
            $email,
            'Verify your Municipal Bayanihan email',
            "Open this link within 24 hours and choose Verify email:\n\n" . $link
            . "\n\nOnce you verify your email, MDRRMO staff can review your registration."
        );
        return true;
    } catch (RuntimeException $exception) {
        error_log('Municipal Bayanihan account email delivery failed. ' . $exception->getMessage());
        return false;
    }
}

function auth_request_link(string $email, string $kind): void
{
    if (!auth_valid_email($email)) {
        return;
    }

    $token = transaction(function () use ($email, $kind): ?string {
        $user = one('SELECT id, status FROM users WHERE email = ? FOR UPDATE', [$email]);
        if ($user === null || ($kind === 'verify' && $user['status'] !== 'pending_email')) {
            return null;
        }

        $userId = (int) $user['id'];
        $recent = one(
            'SELECT id FROM account_tokens WHERE user_id = ? AND kind = ?
             AND created_at > CURRENT_TIMESTAMP - INTERVAL 1 MINUTE LIMIT 1',
            [$userId, $kind]
        );
        if ($recent !== null) {
            return null;
        }

        $token = auth_issue_token($userId, $kind);
        audit('account.' . $kind . '.link_requested', 'user', $userId);
        return $token;
    });

    if ($token !== null) {
        auth_deliver_link($email, $kind, $token);
    }
}

function auth_token_from_request(): string
{
    $token = auth_input(posted() ? $_POST : $_GET, 'token');
    return preg_match('/^[a-f0-9]{64}$/D', $token) === 1 ? $token : '';
}

function auth_use_token(string $token, string $kind, callable $consume): bool
{
    if ($token === '') {
        return false;
    }

    $hash = hash('sha256', $token);
    $lookup = one(
        'SELECT user_id FROM account_tokens WHERE token_hash = ? AND kind = ? AND used_at IS NULL
         AND expires_at > CURRENT_TIMESTAMP',
        [$hash, $kind]
    );
    if ($lookup === null) {
        return false;
    }

    return transaction(function () use ($hash, $kind, $lookup, $consume): bool {
        $user = one('SELECT id, status FROM users WHERE id = ? FOR UPDATE', [(int) $lookup['user_id']]);
        if ($user === null) {
            return false;
        }

        $record = one(
            'SELECT id FROM account_tokens WHERE token_hash = ? AND kind = ? AND user_id = ?
             AND used_at IS NULL AND expires_at > CURRENT_TIMESTAMP FOR UPDATE',
            [$hash, $kind, (int) $user['id']]
        );
        if ($record === null || !$consume($user)) {
            return false;
        }

        query('UPDATE account_tokens SET used_at = CURRENT_TIMESTAMP WHERE id = ?', [(int) $record['id']]);
        return true;
    });
}

function auth_verify(): void
{
    header('Referrer-Policy: no-referrer');
    $token = auth_token_from_request();
    if (posted() && auth_input($_POST, 'action') === 'resend') {
        auth_request_link(auth_email($_POST), 'verify');
        flash('success', 'If the account is waiting for email verification, check your inbox for a verification link.');
        redirect('login');
    }

    if (posted()) {
        $verified = auth_use_token($token, 'verify', function (array $user): bool {
            if ($user['status'] !== 'pending_email') {
                return false;
            }

            query(
                "UPDATE users SET status = 'pending', status_reason = NULL, verified_at = CURRENT_TIMESTAMP WHERE id = ?",
                [(int) $user['id']]
            );
            audit('account.email_verified', 'user', (int) $user['id']);
            notify_admins(
                'verification',
                'Registration ready for review',
                'An applicant verified their email. Review their registration and identity documents.',
                'user-review',
                ['id' => (int) $user['id']]
            );
            return true;
        });

        if ($verified) {
            flash('success', 'Email verified. MDRRMO staff will review your account before you can sign in.');
            redirect('login');
        }

        flash('error', 'That verification link has expired or already been used. Request a fresh link below.');
        redirect('verify');
    }

    render('Verify email', function () use ($token): void {
        if ($token !== '') {
            auth_intro('Verify your email', 'Confirm this email address so MDRRMO staff can review your registration.');
            ?>
            <form method="post" action="<?= e(url('verify')) ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="token" value="<?= e($token) ?>">
                <button class="button btn-primary" type="submit">Verify email</button>
            </form>
            <?php
            return;
        }

        auth_intro('Resend verification email', 'Enter the email address you used to register.');
        ?>
        <form method="post" action="<?= e(url('verify')) ?>" class="form-grid">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="resend">
            <label class="field span-2">Email address
                <input type="email" name="email" autocomplete="email" maxlength="254" required>
            </label>
            <div class="form-actions span-2">
                <button class="button btn-primary" type="submit">Send verification email</button>
                <a href="<?= e(url('login')) ?>">Return to sign in</a>
            </div>
        </form>
        <?php
    }, true);
}

function auth_forgot(): void
{
    if (posted()) {
        auth_request_link(auth_email($_POST), 'reset');
        flash('success', 'If an account matches that address, check your email for a reset link.');
        redirect('login');
    }

    render('Forgot password', function (): void {
        auth_intro('Reset your password', 'Enter your email address and we will send a password reset link.');
        ?>
        <form method="post" action="<?= e(url('forgot')) ?>" class="form-grid">
            <?= csrf_field() ?>
            <label class="field span-2">Email address
                <input type="email" name="email" autocomplete="email" maxlength="254" required>
            </label>
            <div class="form-actions span-2">
                <button class="button btn-primary" type="submit">Send reset link</button>
                <a href="<?= e(url('login')) ?>">Return to sign in</a>
            </div>
        </form>
        <?php
    }, true);
}

function auth_reset(): void
{
    header('Referrer-Policy: no-referrer');
    $token = auth_token_from_request();
    if ($token === '') {
        flash('error', 'Open the reset link sent to your email or request a fresh link below.');
        redirect('forgot');
    }

    $error = null;
    if (posted()) {
        try {
            $password = auth_input($_POST, 'password', false);
            auth_validate_password($password, auth_input($_POST, 'password_confirmation', false));
            $reset = auth_use_token($token, 'reset', function (array $user) use ($password): bool {
                $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
                query('UPDATE users SET password_hash = ? WHERE id = ?', [$hash, (int) $user['id']]);
                audit('account.password_reset', 'user', (int) $user['id']);
                notify((int) $user['id'], 'system', 'Password changed', 'Your Municipal Bayanihan password was changed using a password reset link.', 'profile');
                return true;
            });
            if (!$reset) {
                flash('error', 'That reset link has expired or already been used. Request a fresh link below.');
                redirect('forgot');
            }

            flash('success', 'Password updated. Sign in with your new password.');
            redirect('login');
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        }
    }

    render('Choose a new password', function () use ($token, $error): void {
        auth_intro('Choose a new password', 'Enter and confirm the password you want to use.');
        auth_error($error);
        ?>
        <form method="post" action="<?= e(url('reset')) ?>" class="form-grid">
            <?= csrf_field() ?>
            <input type="hidden" name="token" value="<?= e($token) ?>">
            <label class="field span-2">New password
                <input type="password" name="password" autocomplete="new-password" minlength="8" maxlength="72" required>
            </label>
            <label class="field span-2">Confirm password
                <input type="password" name="password_confirmation" autocomplete="new-password" minlength="8" maxlength="72" required>
            </label>
            <div class="form-actions span-2">
                <button class="button btn-primary" type="submit">Save password</button>
                <a href="<?= e(url('forgot')) ?>">Request a new link</a>
            </div>
        </form>
        <?php
    }, true);
}

function auth_logout(): void
{
    if (!posted()) {
        http_response_code(405);
        header('Allow: POST');
        render('Action unavailable', function (): void {
            ?><p>Use the sign-out button to end your session.</p><?php
        });
        return;
    }

    $user = current_user();
    try {
        if ($user !== null) {
            audit('account.logout', 'user', (int) $user['id']);
        }
    } finally {
        $_SESSION = [];
        session_regenerate_id(true);
    }

    flash('success', 'You have signed out.');
    redirect('login');
}

function auth_profile(): void
{
    $user = require_user();
    $phone = $user['phone'] ?? '';
    $error = null;
    if (posted()) {
        $phone = auth_input($_POST, 'phone');
        try {
            if (!auth_phone_valid($phone)) {
                throw new InvalidArgumentException('Enter a valid phone number.');
            }
            transaction(function () use ($user, $phone): void {
                $photo = upload('photo', 'profile');
                query('UPDATE users SET phone = ?, photo_id = COALESCE(?, photo_id) WHERE id = ?', [$phone, $photo, (int) $user['id']]);
                audit('account.profile_updated', 'user', (int) $user['id']);
            });
            flash('success', 'Profile updated.');
            redirect('profile');
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        }
    }

    render('My profile', function () use ($user, $phone, $error): void {
        $name = user_name($user);
        $address = implode(', ', array_filter([$user['purok'], $user['barangay'], $user['municipality'], $user['province'], $user['region']]));
        ?>
        <div class="section-title">
            <h1>My profile</h1>
            <p class="subtle">Manage your account photo and contact number.</p>
        </div>
        <section class="panel">
            <?php if (!empty($user['photo_id'])): ?>
                <img class="profile-photo" src="<?= e(media_url((int) $user['photo_id'])) ?>" alt="Profile photo" width="80" height="80">
            <?php endif; ?>
            <h2><?= e($name) ?></h2>
            <p><?= e(ucfirst($user['role'])) ?> &middot; <?= e($user['email']) ?></p>
            <?php if ($address !== ''): ?>
                <p><?= e($address) ?></p>
                <?php if (empty($user['purok_confirmed'])): ?>
                    <p class="help-text">Purok confirmation is pending.</p>
                <?php endif; ?>
            <?php endif; ?>
            <?php auth_error($error); ?>
            <form method="post" enctype="multipart/form-data" action="<?= e(url('profile')) ?>" class="form-grid">
                <?= csrf_field() ?>
                <label class="field">Phone number
                    <input type="tel" name="phone" value="<?= e($phone) ?>" autocomplete="tel" maxlength="32">
                </label>
                <label class="field file-field">Profile photo
                    <input type="file" name="photo" accept="image/jpeg,image/png,image/webp" aria-describedby="photo-help">
                    <span class="help-text" id="photo-help">Upload a JPEG, PNG, or WebP image up to 10 MB.</span>
                </label>
                <div class="form-actions span-2">
                    <button class="button btn-primary" type="submit">Save profile</button>
                </div>
            </form>
        </section>
        <?php
    });
}
