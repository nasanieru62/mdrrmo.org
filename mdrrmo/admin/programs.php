<?php
declare(strict_types=1);

function handle_admin_programs(string $page): void
{
    $admin = require_user(['admin']);
    $kind = match ($page) {
        'campaigns', 'campaign-edit' => 'campaign',
        'events', 'event-edit' => 'event',
    };
    if ($page === $kind . '-edit') {
        program_editor($kind, $admin);
        return;
    }
    program_admin_list($kind);
}

function program_statuses(): array
{
    return ['draft' => 'Draft', 'active' => 'Active', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];
}

function program_admin_list(string $kind): void
{
    $campaign = $kind === 'campaign';
    $table = $kind . 's';
    $title = $campaign ? 'Campaigns' : 'Community events';
    $description = $campaign
        ? 'Manage fundraising goals, dates, and published campaigns.'
        : 'Manage event schedules, venues, and capacity.';
    $statuses = program_statuses();
    $status = param($_GET, 'status');
    $status = isset($statuses[$status]) ? $status : '';
    $where = 'WHERE archived_at IS NULL' . ($status !== '' ? ' AND status = ?' : '');
    $parameters = $status !== '' ? [$status] : [];
    $count = (int) one("SELECT COUNT(*) AS total FROM $table $where", $parameters)['total'];
    $pages = max(1, (int) ceil($count / 24));
    $current = min($pages, max(1, (int) param($_GET, 'p', '1')));
    $statement = db()->prepare("SELECT * FROM $table $where ORDER BY id DESC LIMIT 24 OFFSET ?");
    foreach ($parameters as $index => $value) {
        $statement->bindValue($index + 1, $value);
    }
    $statement->bindValue(count($parameters) + 1, ($current - 1) * 24, PDO::PARAM_INT);
    $statement->execute();
    $records = $statement->fetchAll();

    render($title, static function () use ($kind, $table, $title, $description, $campaign, $status, $statuses, $records, $pages, $current): void {
        page_heading($title, $description, $kind . '-edit', $campaign ? 'New campaign' : 'New event');
        ?>
        <section class="panel">
            <form method="get" class="filter-bar" action="<?= e(base_path() . '/index.php') ?>">
                <input type="hidden" name="page" value="<?= e($table) ?>">
                <label class="field">Status
                    <select name="status"><?php option_list(['' => 'All statuses'] + $statuses, $status); ?></select>
                </label>
                <button class="button btn-primary" type="submit">Filter <?= e($table) ?></button>
                <?php if ($status !== ''): ?><a class="button" href="<?= e(url($table)) ?>">Clear filter</a><?php endif; ?>
            </form>
            <?php if (!$records): ?>
                <?php empty_state($status !== '' ? 'No matching ' . $table : 'No ' . $table . ' yet', $status !== '' ? 'Choose a different status.' : 'Create one to get started.'); ?>
            <?php else: ?>
                <div class="table-wrap" tabindex="0" role="region" aria-label="<?= e($title) ?>">
                    <table>
                        <thead><tr><th scope="col">Title</th><th scope="col">Status</th><th scope="col"><?= $campaign ? 'Campaign dates' : 'Date and location' ?></th><th scope="col"><?= $campaign ? 'Funds raised' : 'Capacity' ?></th><th scope="col">Actions</th></tr></thead>
                        <tbody>
                        <?php foreach ($records as $record): ?>
                            <tr>
                                <th scope="row"><?= e($record['title']) ?></th>
                                <td><?= badge($record['status']) ?></td>
                                <?php if ($campaign): ?>
                                    <td><?= e(date_label($record['start_date'])) ?> to <?= e(date_label($record['end_date'])) ?></td>
                                    <td><?= e(money($record['raised_amount'])) ?> of <?= e(money($record['target_amount'])) ?></td>
                                <?php else: ?>
                                    <td><?= e(date_label($record['event_date'], true)) ?><br><?= e($record['location']) ?></td>
                                    <td><?= e(number_format((int) $record['capacity'])) ?></td>
                                <?php endif; ?>
                                <td><a class="button btn-muted" href="<?= e(url($kind . '-edit', ['id' => $record['id']])) ?>">Edit <?= e($kind) ?></a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($pages > 1): ?>
                    <nav class="form-actions" aria-label="<?= e($title) ?> pages">
                        <span class="subtle">Page <?= e($current) ?> of <?= e($pages) ?></span>
                        <?php if ($current > 1): ?><a class="button" href="<?= e(url($table, ['p' => $current - 1, 'status' => $status])) ?>">Previous page</a><?php endif; ?>
                        <?php if ($current < $pages): ?><a class="button" href="<?= e(url($table, ['p' => $current + 1, 'status' => $status])) ?>">Next page</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <?php
    });
}

function program_editor(string $kind, array $admin): void
{
    $campaign = $kind === 'campaign';
    $table = $kind . 's';
    $imageTable = $kind . '_images';
    $parentColumn = $kind . '_id';
    $id = isset($_GET['id']) ? record_id($_GET) : null;
    $record = $id ? one("SELECT * FROM $table WHERE id = ? AND archived_at IS NULL", [$id]) : null;
    if ($id && !$record) {
        http_error(404, ucfirst($kind) . ' unavailable', 'This ' . $kind . ' could not be found.');
    }

    $statuses = program_statuses();
    $error = null;
    $form = $record ?? ['status' => 'draft'];
    if ($record && !$campaign) {
        $form['event_date'] = str_replace(' ', 'T', substr($record['event_date'], 0, 16));
    }

    if (posted()) {
        try {
            $action = require_choice(param($_POST, 'action', 'save'), ['save', 'archive'], 'action');
            if ($action === 'archive') {
                if (!$id) {
                    throw new InvalidArgumentException('Choose the ' . $kind . ' to delete.');
                }
                transaction(static function () use ($id, $table, $kind): void {
                    $changed = query("UPDATE $table SET archived_at = CURRENT_TIMESTAMP WHERE id = ? AND archived_at IS NULL", [$id])->rowCount();
                    if ($changed !== 1) {
                        throw new InvalidArgumentException('This ' . $kind . ' has already been deleted.');
                    }
                    audit($kind . '.archived', $kind, $id);
                });
                flash('success', ucfirst($kind) . ' deleted.');
                redirect($table);
            }

            foreach (['title', 'description', 'status', 'target_amount', 'start_date', 'end_date', 'location', 'event_date', 'capacity'] as $field) {
                if (array_key_exists($field, $_POST)) {
                    $form[$field] = param($_POST, $field);
                }
            }
            $fields = [
                'title' => form_text('title', 'Title', 180),
                'description' => form_text('description', 'Description', 5000),
                'status' => require_choice(param($_POST, 'status'), array_keys($statuses), 'status'),
            ];
            if ($campaign) {
                $fields['target_amount'] = form_amount('target_amount', 'Fundraising target');
                $fields['start_date'] = form_date('start_date', 'start date');
                $fields['end_date'] = form_date('end_date', 'end date');
                if ($fields['end_date'] < $fields['start_date']) {
                    throw new InvalidArgumentException('The end date must be on or after the start date.');
                }
            } else {
                $fields['location'] = form_text('location', 'Location', 255);
                $fields['event_date'] = form_date('event_date', 'event date and time', true, true);
                $fields['capacity'] = filter_var(param($_POST, 'capacity'), FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => 1, 'max_range' => 4294967295],
                ]);
                if ($fields['capacity'] === false) {
                    throw new InvalidArgumentException('Capacity must be a positive whole number.');
                }
            }

            $removed = $_POST['remove_images'] ?? [];
            if (!is_array($removed) || count($removed) > 10) {
                throw new InvalidArgumentException('Choose valid images to remove.');
            }
            transaction(static function () use ($kind, $table, $imageTable, $parentColumn, $id, $admin, $fields, $removed): void {
                $recordId = $id;
                $columns = array_keys($fields);
                $values = array_values($fields);
                $previousStatus = null;
                if ($recordId) {
                    $current = one("SELECT status FROM $table WHERE id = ? AND archived_at IS NULL FOR UPDATE", [$recordId]);
                    if (!$current) {
                        throw new InvalidArgumentException('This ' . $kind . ' has been deleted.');
                    }
                    $previousStatus = $current['status'];
                    $assignments = implode(' = ?, ', $columns) . ' = ?';
                    query("UPDATE $table SET $assignments WHERE id = ?", [...$values, $recordId]);
                } else {
                    $columnList = implode(', ', $columns);
                    $placeholders = implode(', ', array_fill(0, count($columns), '?'));
                    query("INSERT INTO $table (created_by, $columnList) VALUES (?, $placeholders)", [$admin['id'], ...$values]);
                    $recordId = new_id();
                }
                foreach ($removed as $mediaId) {
                    query("DELETE FROM $imageTable WHERE $parentColumn = ? AND media_id = ?", [
                        $recordId, record_id(['media_id' => $mediaId], 'media_id'),
                    ]);
                }
                $retained = rows("SELECT media_id FROM $imageTable WHERE $parentColumn = ? ORDER BY sort_order, media_id", [$recordId]);
                $newImages = uploads('images', $kind . '-image');
                if (count($retained) + count($newImages) > 10) {
                    throw new InvalidArgumentException('Keep up to 10 images. Choose existing images to remove before adding more.');
                }
                if ($removed && $retained) {
                    foreach ($retained as $position => $image) {
                        query("UPDATE $imageTable SET sort_order = ? WHERE $parentColumn = ? AND media_id = ?", [$position, $recordId, $image['media_id']]);
                    }
                }
                foreach ($newImages as $position => $mediaId) {
                    query("INSERT INTO $imageTable ($parentColumn, media_id, sort_order) VALUES (?, ?, ?)", [
                        $recordId, $mediaId, count($retained) + $position,
                    ]);
                }
                audit($kind . ($id ? '.updated' : '.created'), $kind, $recordId, [
                    'previous_status' => $previousStatus,
                    'status' => $fields['status'],
                    'image_count' => count($retained) + count($newImages),
                ]);
            });
            flash('success', ucfirst($kind) . ' saved.');
            redirect($table);
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        }
    }

    $images = $id ? rows(
        "SELECT m.* FROM $imageTable AS i JOIN media_uploads AS m ON m.id = i.media_id
         WHERE i.$parentColumn = ? ORDER BY i.sort_order, i.media_id",
        [$id]
    ) : [];
    $title = ($id ? 'Edit ' : 'New ') . $kind;
    $actionUrl = url($kind . '-edit', $id ? ['id' => $id] : []);
    render($title, static function () use ($title, $actionUrl, $table, $kind, $campaign, $id, $statuses, $form, $error, $images): void {
        page_heading($title, '', $table, $campaign ? 'All campaigns' : 'All events');
        ?>
        <section class="panel">
            <?php if ($error !== null): ?><p class="form-error" role="alert"><?= e($error) ?></p><?php endif; ?>
            <form method="post" action="<?= e($actionUrl) ?>" enctype="multipart/form-data" class="form-grid">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save">
                <label class="field">Title
                    <input name="title" value="<?= e($form['title'] ?? '') ?>" maxlength="180" required>
                </label>
                <label class="field">Status
                    <select name="status"><?php option_list($statuses, $form['status']); ?></select>
                </label>
                <label class="field span-2">Description
                    <textarea name="description" maxlength="5000" required><?= e($form['description'] ?? '') ?></textarea>
                </label>
                <?php if ($campaign): ?>
                    <label class="field span-2">Fundraising target (₱)
                        <input type="number" name="target_amount" value="<?= e($form['target_amount'] ?? '') ?>" min="0.01" max="9999999999.99" step="0.01" required>
                    </label>
                    <label class="field">Start date
                        <input type="date" name="start_date" value="<?= e($form['start_date'] ?? '') ?>" required>
                    </label>
                    <label class="field">End date
                        <input type="date" name="end_date" value="<?= e($form['end_date'] ?? '') ?>" required>
                    </label>
                <?php else: ?>
                    <label class="field span-2">Location
                        <input name="location" value="<?= e($form['location'] ?? '') ?>" maxlength="255" required>
                    </label>
                    <label class="field">Date and time
                        <input type="datetime-local" name="event_date" value="<?= e($form['event_date'] ?? '') ?>" required>
                        <span class="subtle">Philippine time</span>
                    </label>
                    <label class="field">Capacity
                        <input type="number" name="capacity" value="<?= e($form['capacity'] ?? '') ?>" min="1" max="4294967295" step="1" required>
                    </label>
                <?php endif; ?>
                <?php if ($images): ?>
                    <fieldset class="span-2">
                        <legend>Existing images</legend>
                        <div class="attachments">
                            <?php foreach ($images as $image): ?>
                                <div>
                                    <a href="<?= e(media_url((int) $image['id'])) ?>" target="_blank" rel="noopener"><img src="<?= e(media_url((int) $image['id'])) ?>" loading="lazy" alt="<?= e($image['original_name']) ?>"></a>
                                    <label class="check-field"><input type="checkbox" name="remove_images[]" value="<?= e($image['id']) ?>" aria-label="<?= e('Remove ' . $image['original_name']) ?>">Remove</label>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                <?php endif; ?>
                <label class="field span-2">Add images
                    <input name="images[]" type="file" accept="image/jpeg,image/png,image/webp" multiple>
                    <span class="subtle">Up to 10 images total. JPG, PNG, or WebP, 10 MB per image.</span>
                </label>
                <div class="form-actions span-2">
                    <button type="submit" class="button btn-primary">Save <?= e($kind) ?></button>
                    <a class="button" href="<?= e(url($table)) ?>">Cancel</a>
                    <?php if ($id): ?><a class="button" href="<?= e(url($kind, ['id' => $id])) ?>">View <?= e($kind) ?></a><?php endif; ?>
                </div>
            </form>
            <?php if ($id): ?>
                <form method="post" action="<?= e($actionUrl) ?>" data-confirm="<?= e('Delete this ' . $kind . ' from the program directory?') ?>">
                    <?= csrf_field() ?><input type="hidden" name="action" value="archive">
                    <button type="submit" class="button btn-danger">Delete <?= e($kind) ?></button>
                </form>
            <?php endif; ?>
        </section>
        <?php
    });
}
