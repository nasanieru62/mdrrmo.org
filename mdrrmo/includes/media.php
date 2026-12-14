<?php
declare(strict_types=1);

function upload(string $field, string $scope, array $allowed = ['image']): ?int
{
    $files = uploads($field, $scope, $allowed);
    if (count($files) > 1) {
        throw new InvalidArgumentException('Upload only one file for ' . str_replace('_', ' ', $field) . '.');
    }
    return $files[0] ?? null;
}

function uploads(string $field, string $scope, array $allowed = ['image']): array
{
    $input = $_FILES[$field] ?? null;
    if (!$input) {
        return [];
    }
    $mimeTypes = [
        'image/jpeg' => ['image', 'jpg'],
        'image/png' => ['image', 'png'],
        'image/webp' => ['image', 'webp'],
        'application/pdf' => ['document', 'pdf'],
    ];
    $files = [];
    foreach ((array) $input['error'] as $index => $error) {
        if ($error === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $name = ((array) $input['name'])[$index] ?? '';
        $temporary = ((array) $input['tmp_name'])[$index] ?? '';
        $size = ((array) $input['size'])[$index] ?? 0;
        if ($error !== UPLOAD_ERR_OK || !is_string($temporary) || !is_uploaded_file($temporary) || !is_int($size) || $size <= 0 || $size > 10 * 1024 * 1024) {
            throw new InvalidArgumentException('Each attachment must be 10 MB or smaller.');
        }
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($temporary);
        $format = $mimeTypes[$mime] ?? null;
        if (!$format || !in_array($format[0], $allowed, true) || ($format[0] === 'image' && !@getimagesize($temporary))) {
            throw new InvalidArgumentException('Upload a JPG, PNG or WebP image' . (in_array('document', $allowed, true) ? ' or a PDF document.' : '.'));
        }
        $kind = $format[0];
        $GLOBALS['upload_count'][$kind] = ($GLOBALS['upload_count'][$kind] ?? 0) + 1;
        if ($GLOBALS['upload_count'][$kind] > 10) {
            throw new InvalidArgumentException('You can attach up to 10 ' . ($kind === 'image' ? 'images' : 'documents') . ' per submission.');
        }
        $files[] = [$temporary, $name, $size, $mime, $format[1]];
    }
    if ($files && !db()->inTransaction()) {
        throw new LogicException('Uploads require a database transaction.');
    }
    $ids = [];
    foreach ($files as [$temporary, $name, $size, $mime, $extension]) {
        $stored = bin2hex(random_bytes(24)) . '.' . $extension;
        $destination = storage_directory('media') . DIRECTORY_SEPARATOR . $stored;
        if (!move_uploaded_file($temporary, $destination)) {
            throw new RuntimeException('The attachment could not be saved.');
        }
        $GLOBALS['transaction_files'][] = $destination;
        chmod($destination, 0600);
        $name = mb_substr(preg_replace('/[\x00-\x1f\x7f]/u', '', basename(str_replace('\\', '/', $name))) ?: 'attachment.' . $extension, 0, 180);
        query('INSERT INTO media_uploads (owner_id, scope, original_name, stored_name, mime_type, byte_size) VALUES (?, ?, ?, ?, ?, ?)', [
            $_SESSION['user_id'] ?? null, $scope, $name, $stored, $mime, $size,
        ]);
        $ids[] = new_id();
    }
    return $ids;
}

function assign_media(array $ids, int $ownerId): void
{
    foreach (array_filter($ids) as $id) {
        query('UPDATE media_uploads SET owner_id = ? WHERE id = ?', [$ownerId, $id]);
    }
}

function media_url(int $id): string
{
    return url('media', ['id' => $id]);
}

function serve_media(): never
{
    $id = record_id($_GET);
    $file = one('SELECT * FROM media_uploads WHERE id = ?', [$id]);
    $user = current_user();
    $visible = $file && match ($file['scope']) {
        'public' => true,
        'id' => $user && $user['role'] === 'admin',
        'profile' => $user !== null,
        'request-cover' => $user && ($user['role'] === 'admin' || (int) $file['owner_id'] === (int) $user['id'])
            || one("SELECT id FROM requests WHERE cover_id = ? AND (status IN ('approved','fulfilled') OR beneficiary_id = ?) LIMIT 1", [$id, $user['id'] ?? 0]) !== null,
        'campaign-image' => ($user['role'] ?? null) === 'admin' ||
            one("SELECT c.id FROM campaign_images i JOIN campaigns c ON c.id = i.campaign_id WHERE i.media_id = ? AND c.archived_at IS NULL AND c.status IN ('active', 'completed') LIMIT 1", [$id]) !== null,
        'event-image' => ($user['role'] ?? null) === 'admin' ||
            one("SELECT e.id FROM event_images i JOIN events e ON e.id = i.event_id WHERE i.media_id = ? AND e.archived_at IS NULL AND e.status IN ('active', 'completed') LIMIT 1", [$id]) !== null,
        'distribution-proof' => ($user['role'] ?? null) === 'admin' || ($user && $user['role'] === 'beneficiary' &&
            one("SELECT d.id FROM distribution_images i JOIN distributions d ON d.id = i.distribution_id JOIN users u ON u.id = ? WHERE i.media_id = ? AND d.status = 'completed' AND
                ((d.recipient_type = 'individual' AND d.beneficiary_id = u.id) OR
                 (d.recipient_type = 'barangay' AND d.barangay = u.barangay AND u.purok_confirmed = 1 AND u.municipality = 'Polomolok' AND u.province = 'South Cotabato')) LIMIT 1", [$user['id'], $id]) !== null),
        'feed-image' => one('SELECT post_id FROM post_images WHERE media_id = ? LIMIT 1', [$id]) !== null,
        'forum-image' => $user !== null && (
            one('SELECT post_id FROM forum_post_images WHERE media_id = ? LIMIT 1', [$id]) !== null ||
            one('SELECT comment_id FROM forum_comment_images WHERE media_id = ? LIMIT 1', [$id]) !== null
        ),
        default => $user && ((int) $file['owner_id'] === (int) $user['id'] || $user['role'] === 'admin' ||
            one('SELECT user_id FROM media_access WHERE media_id = ? AND user_id = ?', [$id, $user['id']]) !== null),
    };
    if (!$visible) {
        http_error(404, 'Attachment unavailable', 'The attachment could not be opened.');
    }
    $path = storage_directory('media') . DIRECTORY_SEPARATOR . $file['stored_name'];
    if (!is_file($path)) {
        http_error(404, 'Attachment unavailable', 'The attachment could not be opened.');
    }
    if ($file['scope'] === 'id') {
        audit('view_identity_document', 'user', (int) $file['owner_id'], ['media_id' => $id]);
    }
    $disposition = str_starts_with($file['mime_type'], 'image/') ? 'inline' : 'attachment';
    header('Content-Type: ' . $file['mime_type']);
    header('Content-Disposition: ' . $disposition . "; filename*=UTF-8''" . rawurlencode($file['original_name']));
    header('Content-Length: ' . filesize($path));
    session_write_close();
    readfile($path);
    exit;
}

function grant_media(int $id, int $userId): void
{
    query('INSERT INTO media_access (media_id, user_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE user_id = VALUES(user_id)', [$id, $userId]);
}

function file_links(array $files): void
{
    if (!$files) {
        return;
    }
    echo '<div class="attachments">';
    foreach ($files as $file) {
        $id = (int) ($file['media_id'] ?? $file['id']);
        $name = $file['original_name'] ?? 'Attachment';
        $link = e(media_url($id));
        if (str_starts_with($file['mime_type'] ?? '', 'image/')) {
            echo '<a href="' . $link . '" target="_blank" rel="noopener"><img src="' . $link . '" loading="lazy" alt="' . e($name) . '"></a>';
        } else {
            echo '<a class="button" href="' . $link . '">' . e($name) . '</a>';
        }
    }
    echo '</div>';
}
