<?php
declare(strict_types=1);

function nav_items(?array $user): array
{
    $shared = [
        'home' => ['⌂', 'Community feed'],
        'programs' => ['◇', 'Programs & events'],
        'forum' => ['☷', 'Community forum'],
    ];
    $work = match ($user['role'] ?? null) {
        'admin' => [
            'dashboard' => ['▤', 'Dashboard'],
            'users' => ['♙', 'User approvals'],
            'requests' => ['▧', 'Assistance requests'],
            'donations' => ['♡', 'Donations'],
            'campaigns' => ['◇', 'Campaigns'],
            'events' => ['⊞', 'Community events'],
            'inventory' => ['▦', 'Inventory'],
            'distributions' => ['↔', 'Distributions'],
            'posts' => ['☷', 'Feed posts'],
            'moderation' => ['◫', 'Message review'],
            'activity' => ['◷', 'Activity log'],
        ],
        'donor' => [
            'requests' => ['▧', 'Browse requests'],
            'donations' => ['♡', 'My donations'],
            'inbox' => ['◫', 'Inbox'],
        ],
        'beneficiary' => [
            'requests' => ['▧', 'My requests'],
            'distributions' => ['↔', 'My distributions'],
            'inbox' => ['◫', 'Inbox'],
        ],
        default => ['requests' => ['▧', 'Assistance requests']],
    };
    return ['Community' => $shared, 'Workspace' => $work];
}

function brand(): void
{
    ?>
    <a class="brand" href="<?= e(url('home')) ?>">
        <span class="brand-mark" aria-hidden="true"><i></i><i></i><i></i><i></i></span>
        <span><strong>Municipal Bayanihan</strong><small>MDRRMO Polomolok</small></span>
    </a>
    <?php
}

function render(string $title, callable $body, bool $authLayout = false): void
{
    $user = current_user();
    $page = param($_GET, 'page', 'home');
    $flashes = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    $unread = $user ? (int) (one('SELECT COUNT(*) AS total FROM notifications WHERE user_id = ? AND read_at IS NULL', [$user['id']])['total'] ?? 0) : 0;
    ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#17382e">
    <title><?= e($title) ?> · Municipal Bayanihan</title>
    <link rel="stylesheet" href="<?= e(asset('app.css')) ?>">
    <script src="<?= e(asset('app.js')) ?>" defer></script>
</head>
<body class="<?= $authLayout ? 'auth-body' : 'app-body' ?>">
<a class="skip-link" href="#main-content">Skip to content</a>
<?php if ($authLayout): ?>
    <div class="auth-shell">
        <aside class="auth-aside">
            <?php brand(); ?>
            <div class="auth-story">
                <p class="eyebrow">Polomolok, South Cotabato</p>
                <p class="auth-story-title">Care for our community.</p>
                <p>Request assistance, lend a hand, and see how support reaches people across Polomolok.</p>
            </div>
        </aside>
        <main class="auth-main" id="main-content">
            <div class="auth-content">
                <?php show_flashes($flashes); $body(); ?>
            </div>
        </main>
    </div>
<?php else: ?>
    <div class="shell">
        <button class="drawer-shade" type="button" aria-label="Close navigation" hidden></button>
        <aside class="sidebar" id="navigation" aria-label="Main navigation">
            <div class="sidebar-brand"><?php brand(); ?></div>
            <nav>
                <?php foreach (nav_items($user) as $group => $links): ?>
                    <p class="nav-group"><?= e($group) ?></p>
                    <?php foreach ($links as $route => [$icon, $label]): ?>
                        <?php $singular = rtrim($route, 's');
                        $active = $page === $route || $page === $singular || str_starts_with($page, $singular . '-'); ?>
                        <a href="<?= e(url($route)) ?>" <?= $active ? 'aria-current="page"' : '' ?>><span class="nav-icon" aria-hidden="true"><?= e($icon) ?></span><?= e($label) ?></a>
                    <?php endforeach; ?>
                <?php endforeach; ?>
            </nav>
            <div class="sidebar-bottom">
                <?php if ($user): ?>
                    <a class="account-tile" href="<?= e(url('profile')) ?>">
                        <?php avatar($user); ?>
                        <span><b><?= e(user_name($user)) ?></b><small><?= e(ucfirst($user['role'])) ?></small></span>
                    </a>
                    <form method="post" action="<?= e(url('logout')) ?>"><?= csrf_field() ?><button type="submit" class="sidebar-logout">Sign out</button></form>
                <?php else: ?>
                    <a class="button sidebar-signin" href="<?= e(url('login')) ?>">Sign in</a>
                <?php endif; ?>
            </div>
        </aside>
        <div class="workspace">
            <header class="topbar">
                <div class="topbar-left"><button class="menu-button" type="button" aria-expanded="false" aria-controls="navigation"><span aria-hidden="true">☰</span><span class="sr-only">Menu</span></button><span class="topbar-title"><?= e($title) ?></span></div>
                <div class="topbar-actions">
                    <?php if ($user): ?>
                        <a class="notification-link" href="<?= e(url('notifications')) ?>" aria-label="<?= e($unread ? "$unread unread notifications" : 'Notifications') ?>"><span class="bell" aria-hidden="true"></span><?php if ($unread): ?><b><?= e($unread > 99 ? '99+' : $unread) ?></b><?php endif; ?></a>
                        <a href="<?= e(url('profile')) ?>" aria-label="Profile"><?php avatar($user); ?></a>
                    <?php else: ?>
                        <a class="button btn-muted" href="<?= e(url('login')) ?>">Sign in</a>
                        <a class="button btn-primary" href="<?= e(url('register')) ?>">Create account</a>
                    <?php endif; ?>
                </div>
            </header>
            <main class="content" id="main-content">
                <?php show_flashes($flashes); $body(); ?>
            </main>
            <footer class="site-footer">Municipal Disaster Risk Reduction and Management Office <span>Polomolok, South Cotabato</span></footer>
        </div>
    </div>
<?php endif; ?>
</body>
</html>
    <?php
}

function show_flashes(array $flashes): void
{
    foreach ($flashes as [$type, $message]) {
        echo '<div class="notice notice-' . e($type) . '" role="' . ($type === 'error' ? 'alert' : 'status') . '">' . e($message) . '</div>';
    }
}

function avatar(array $user): void
{
    $initials = mb_substr($user['first_name'] ?? '', 0, 1) . mb_substr($user['last_name'] ?? '', 0, 1);
    if ($user['photo_id'] ?? null) {
        echo '<img class="avatar" alt="" src="' . e(media_url((int) $user['photo_id'])) . '">';
    } else {
        echo '<span class="avatar" aria-hidden="true">' . e(mb_strtoupper($initials) ?: 'MB') . '</span>';
    }
}

function page_heading(string $title, string $description = '', ?string $actionPage = null, string $actionLabel = '', array $actionParams = []): void
{
    echo '<div class="page-heading"><div><h1>' . e($title) . '</h1>';
    if ($description !== '') {
        echo '<p>' . e($description) . '</p>';
    }
    echo '</div>';
    if ($actionPage !== null) {
        echo '<a class="button btn-primary" href="' . e(url($actionPage, $actionParams)) . '">' . e($actionLabel) . '</a>';
    }
    echo '</div>';
}

function status_label(string $status): string
{
    return match ($status) {
        'pending_email' => 'Email verification',
        'pending' => 'Pending review',
        'ready' => 'Ready for distribution',
        default => ucfirst(str_replace('_', ' ', $status)),
    };
}

function badge(string $status): string
{
    $tone = match ($status) {
        'active', 'approved', 'confirmed', 'complete', 'completed', 'fulfilled', 'resolved', 'low' => 'green',
        'pending', 'pending_email', 'flagged', 'high', 'ready' => 'amber',
        'rejected', 'suspended', 'cancelled', 'critical', 'urgent' => 'red',
        'scheduled', 'verified', 'open', 'normal', 'medium' => 'blue',
        default => 'neutral',
    };
    return '<span class="badge badge-' . $tone . '">' . e(status_label($status)) . '</span>';
}

function empty_state(string $title, string $description = ''): void
{
    echo '<div class="empty"><strong>' . e($title) . '</strong>';
    if ($description !== '') {
        echo '<p>' . e($description) . '</p>';
    }
    echo '</div>';
}

function money(mixed $value): string
{
    return '₱' . number_format((float) $value, 2);
}

function quantity(mixed $value): string
{
    return rtrim(rtrim(number_format((float) $value, 2, '.', ','), '0'), '.');
}

function date_label(?string $date, bool $time = false): string
{
    return $date ? (new DateTimeImmutable($date))->format($time ? 'M j, Y · g:i A' : 'M j, Y') : '—';
}

function progress_meter(mixed $amount, mixed $target): void
{
    $percent = (float) $target > 0 ? (int) floor(((float) $amount / (float) $target) * 100) : 0;
    echo '<div class="progress-row"><progress max="100" value="' . e(min(100, max(0, $percent))) . '" aria-label="Fulfillment progress"></progress><span>' . e($percent) . '%</span></div>';
}

function option_list(array $options, string $selected = ''): void
{
    foreach ($options as $value => $label) {
        echo '<option value="' . e($value) . '"' . ((string) $value === $selected ? ' selected' : '') . '>' . e($label) . '</option>';
    }
}

function community_hero(): void
{
    $user = current_user();
    $destination = match ($user['role'] ?? null) {
        'admin' => ['dashboard', 'Open dashboard'],
        'beneficiary' => ['request-new', 'Request assistance'],
        default => ['requests', 'Browse assistance requests'],
    };
    ?>
    <section class="hero">
        <div class="hero-content">
            <p class="eyebrow">Polomolok, South Cotabato</p>
            <h1>Helping our community recover together.</h1>
            <p>Find assistance, support verified requests, and stay connected with MDRRMO Polomolok.</p>
            <div class="hero-actions">
                <a class="button btn-light" href="<?= e(url($destination[0])) ?>"><?= e($destination[1]) ?></a>
                <?php if (!$user): ?><a class="hero-link" href="<?= e(url('register')) ?>">Join the community</a><?php endif; ?>
            </div>
        </div>
    </section>
    <?php
}
