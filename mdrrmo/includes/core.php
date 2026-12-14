<?php
declare(strict_types=1);

function config(string $key): mixed
{
    return $GLOBALS['settings'][$key] ?? null;
}

function db(): PDO
{
    static $connection;
    if (!$connection) {
        $connection = new PDO(config('dsn'), config('db_user'), config('db_password'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $connection->prepare("SET time_zone = '+08:00'")->execute();
    }
    return $connection;
}

function query(string $sql, array $params = []): PDOStatement
{
    $statement = db()->prepare($sql);
    $statement->execute($params);
    return $statement;
}

function one(string $sql, array $params = []): ?array
{
    $record = query($sql, $params)->fetch();
    return $record === false ? null : $record;
}

function rows(string $sql, array $params = []): array
{
    return query($sql, $params)->fetchAll();
}

function transaction(callable $callback): mixed
{
    $connection = db();
    if ($connection->inTransaction()) {
        return $callback();
    }

    $connection->beginTransaction();
    $GLOBALS['transaction_files'] = [];
    try {
        $result = $callback();
        $connection->commit();
        return $result;
    } catch (Throwable $exception) {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }
        foreach ($GLOBALS['transaction_files'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        throw $exception;
    } finally {
        unset($GLOBALS['transaction_files']);
    }
}

function new_id(): int
{
    return (int) db()->lastInsertId();
}

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function base_path(): string
{
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($script === '' || !str_starts_with($script, '/')) {
        return '';
    }
    return rtrim(dirname($script), '/.');
}

function url(string $page, array $query = []): string
{
    return base_path() . '/index.php?' . http_build_query(['page' => $page] + $query, '', '&', PHP_QUERY_RFC3986);
}

function asset(string $path): string
{
    return base_path() . '/assets/' . ltrim($path, '/');
}

function absolute_url(string $page, array $query = []): string
{
    $base = (string) config('base_url');
    if ($base === '') {
        if (config('mail_mode') !== 'log') {
            throw new RuntimeException('APP_BASE_URL must be configured for email links.');
        }
        $base = 'http://localhost:3000' . base_path();
    }
    return $base . '/index.php?' . http_build_query(['page' => $page] + $query, '', '&', PHP_QUERY_RFC3986);
}

function redirect(string $page, array $query = []): never
{
    header('Location: ' . url($page, $query), true, 303);
    exit;
}

function posted(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function param(array $source, string $key, string $default = ''): string
{
    return is_string($source[$key] ?? null) ? trim($source[$key]) : $default;
}

function record_id(array $source, string $key = 'id'): int
{
    $value = filter_var($source[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($value === false) {
        throw new InvalidArgumentException('Choose a valid record.');
    }
    return (int) $value;
}

function require_choice(string $value, array $choices, string $label): string
{
    if (!in_array($value, $choices, true)) {
        throw new InvalidArgumentException('Choose a valid ' . $label . '.');
    }
    return $value;
}

function form_text(string $key, string $label, int $max, bool $required = true): string
{
    $value = param($_POST, $key);
    if (($required && $value === '') || mb_strlen($value) > $max) {
        throw new InvalidArgumentException($label . ($value === '' ? ' is required.' : ' must have at most ' . $max . ' characters.'));
    }
    return $value;
}

function form_amount(string $key, string $label): string
{
    $value = param($_POST, $key);
    if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D', $value) || (float) $value <= 0) {
        throw new InvalidArgumentException($label . ' must be a positive number with at most two decimal places.');
    }
    return $value;
}

function form_date(string $key, string $label, bool $required = true, bool $time = false): ?string
{
    $value = param($_POST, $key);
    if ($value === '' && !$required) {
        return null;
    }
    $format = $time ? 'Y-m-d\TH:i' : 'Y-m-d';
    $date = DateTimeImmutable::createFromFormat('!' . $format, $value);
    if (!$date || $date->format($format) !== $value || (int) $date->format('Y') < 1000) {
        throw new InvalidArgumentException('Enter a valid ' . $label . '.');
    }
    return $date->format($time ? 'Y-m-d H:i:s' : 'Y-m-d');
}

function csrf_field(): string
{
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    return '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">';
}

function enforce_csrf(): void
{
    if (!posted()) {
        return;
    }
    $token = param($_POST, 'csrf');
    if (!isset($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $token)) {
        http_error(419, 'Session expired', 'Reload the page and submit the form again.');
    }
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = [$type, $message];
}

function http_error(int $status, string $title, string $message): never
{
    http_response_code($status);
    render($title, static function () use ($title, $message) {
        echo '<div class="panel empty"><h1>' . e($title) . '</h1><p>' . e($message) . '</p><a class="button btn-primary" href="' . e(url('home')) . '">Go to home</a></div>';
    });
    exit;
}

function current_user(): ?array
{
    static $resolved = false;
    static $user;
    if (!$resolved) {
        $resolved = true;
        $id = $_SESSION['user_id'] ?? null;
        $user = $id ? one('SELECT * FROM users WHERE id = ?', [$id]) : null;
        if (!$user || $user['status'] !== 'active') {
            unset($_SESSION['user_id']);
            $user = null;
        }
    }
    return $user;
}

function require_user(array $roles = []): array
{
    $user = current_user();
    if (!$user) {
        flash('info', 'Sign in to continue.');
        redirect('login');
    }
    if ($roles && !in_array($user['role'], $roles, true)) {
        http_error(403, 'Access restricted', 'Your account does not have permission to open this page.');
    }
    return $user;
}

function user_name(array $user): string
{
    return trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
}

function audit(string $action, string $entity, ?int $id = null, array $details = []): void
{
    query('INSERT INTO activity_logs (user_id, action, entity, entity_id, details, ip_address) VALUES (?, ?, ?, ?, ?, ?)', [
        $_SESSION['user_id'] ?? null, $action, $entity, $id,
        json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        substr((string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'), 0, 45),
    ]);
}

function notify(int $userId, string $type, string $title, string $message, string $page, array $query = []): void
{
    query('INSERT INTO notifications (user_id, type, title, message, link_page, link_query) VALUES (?, ?, ?, ?, ?, ?)', [
        $userId, $type, $title, $message, $page, json_encode($query, JSON_THROW_ON_ERROR),
    ]);
}

function notify_admins(string $type, string $title, string $message, string $page, array $query = []): void
{
    foreach (rows("SELECT id FROM users WHERE role = 'admin' AND status = 'active'") as $admin) {
        notify((int) $admin['id'], $type, $title, $message, $page, $query);
    }
}

function storage_directory(string $folder): string
{
    $path = rtrim((string) config('storage'), '/\\') . DIRECTORY_SEPARATOR . $folder;
    if (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path)) {
        throw new RuntimeException('The private storage directory is unavailable.');
    }

    $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
    if (PHP_SAPI !== 'cli' && $documentRoot !== '') {
        $resolvedRoot = realpath($documentRoot);
        $resolvedPath = realpath($path);
        if (!$resolvedRoot || !$resolvedPath) {
            throw new RuntimeException('The private storage directory could not be verified.');
        }
        $root = rtrim(str_replace('\\', '/', $resolvedRoot), '/') . '/';
        $target = rtrim(str_replace('\\', '/', $resolvedPath), '/') . '/';
        $inside = DIRECTORY_SEPARATOR === '\\' ? strncasecmp($target, $root, strlen($root)) === 0 : str_starts_with($target, $root);
        if ($inside) {
            throw new RuntimeException('Configure private storage outside the Apache document root.');
        }
    }
    return $path;
}

function send_mail(string $to, string $subject, string $body): void
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $subject)) {
        throw new InvalidArgumentException('Invalid email recipient.');
    }
    if (config('mail_mode') === 'log') {
        $path = storage_directory('mail') . DIRECTORY_SEPARATOR . date('YmdHis') . '-' . bin2hex(random_bytes(10)) . '.txt';
        if (file_put_contents($path, "To: $to\nSubject: $subject\n\n$body\n", LOCK_EX) === false) {
            throw new RuntimeException('Could not write email to private test storage.');
        }
        chmod($path, 0600);
        return;
    }
    $from = (string) config('mail_from');
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('APP_MAIL_FROM must be configured.');
    }
    if (!mail($to, $subject, $body, ['From' => $from, 'Content-Type' => 'text/plain; charset=UTF-8'])) {
        throw new RuntimeException('The mail service could not accept the message.');
    }
}

function enforce_rate_limit(): void
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
    $key = hash('sha256', $ip);
    $directory = storage_directory('rate');
    $path = $directory . DIRECTORY_SEPARATOR . $key;
    $file = fopen($path, 'c+');
    if (!$file || !flock($file, LOCK_EX)) {
        throw new RuntimeException('Request rate storage is unavailable.');
    }
    try {
        $state = json_decode((string) stream_get_contents($file), true) ?: [];
        $now = microtime(true);
        $blocked = (float) ($state['blocked'] ?? 0);
        if ($blocked <= $now) {
            $requests = array_values(array_filter($state['requests'] ?? [], static fn ($time) => $time > $now - 60));
            if (count($requests) >= 120) {
                $blocked = $now + 300;
                $requests = [];
            } else {
                $requests[] = $now;
            }
            rewind($file);
            ftruncate($file, 0);
            fwrite($file, json_encode(['blocked' => $blocked, 'requests' => $requests], JSON_THROW_ON_ERROR));
            fflush($file);
        }
    } finally {
        flock($file, LOCK_UN);
        fclose($file);
    }

    if ($blocked > $now) {
        header('Retry-After: ' . (int) ceil($blocked - $now));
        http_response_code(429);
        header('Content-Type: text/plain; charset=UTF-8');
        exit('Too many requests. Try again in a few minutes.');
    }
}
