<?php
declare(strict_types=1);

function handle_activity(): void
{
    require_user(['admin']);

    $entities = array_column(rows('SELECT DISTINCT entity FROM activity_logs ORDER BY entity'), 'entity');
    $actions = array_column(rows('SELECT DISTINCT action FROM activity_logs ORDER BY action'), 'action');
    $entity = param($_GET, 'entity');
    $action = param($_GET, 'action');
    $entity = in_array($entity, $entities, true) ? $entity : '';
    $action = in_array($action, $actions, true) ? $action : '';
    $actor = mb_substr(param($_GET, 'actor'), 0, 100);
    $from = activity_date(param($_GET, 'from'));
    $to = activity_date(param($_GET, 'to'));
    $dateOrderError = $from !== '' && $to !== '' && $from > $to;
    $filters = array_filter(
        ['entity' => $entity, 'action' => $action, 'actor' => $actor, 'from' => $from, 'to' => $to],
        static fn (string $value): bool => $value !== ''
    );

    $conditions = [];
    $params = [];
    if ($entity !== '') {
        $conditions[] = 'a.entity = ?';
        $params[] = $entity;
    }
    if ($action !== '') {
        $conditions[] = 'a.action = ?';
        $params[] = $action;
    }
    if ($actor !== '') {
        $actorId = filter_var($actor, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($actorId !== false) {
            $conditions[] = 'a.user_id = ?';
            $params[] = $actorId;
        } else {
            $term = '%' . strtr($actor, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $conditions[] = "(CONCAT(u.first_name, ' ', u.last_name) LIKE ? ESCAPE '!' OR u.email LIKE ? ESCAPE '!')";
            array_push($params, $term, $term);
        }
    }
    if ($from !== '') {
        $conditions[] = 'a.created_at >= ?';
        $params[] = $from . ' 00:00:00';
    }
    if ($to !== '') {
        $conditions[] = 'a.created_at <= ?';
        $params[] = $to . ' 23:59:59';
    }
    $table = ' FROM activity_logs AS a LEFT JOIN users AS u ON u.id = a.user_id';
    $where = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
    $total = (int) one('SELECT COUNT(*) AS total' . $table . $where, $params)['total'];
    $pageSize = 30;
    $last = max(1, (int) ceil($total / $pageSize));
    $page = min($last, max(1, (int) param($_GET, 'p', '1')));
    $statement = db()->prepare(
        'SELECT a.id, a.user_id, a.action, a.entity, a.entity_id, a.details, a.ip_address, a.created_at, u.first_name, u.last_name' .
        $table . $where . ' ORDER BY a.created_at DESC, a.id DESC LIMIT ? OFFSET ?'
    );
    foreach ($params as $index => $value) {
        $statement->bindValue($index + 1, $value);
    }
    $statement->bindValue(count($params) + 1, $pageSize, PDO::PARAM_INT);
    $statement->bindValue(count($params) + 2, ($page - 1) * $pageSize, PDO::PARAM_INT);
    $statement->execute();
    $entries = $statement->fetchAll();

    render('Activity log', static function () use ($entities, $actions, $filters, $entries, $total, $page, $last, $dateOrderError): void {
        page_heading('Activity log', 'Review recorded changes and administrative actions.', 'dashboard', 'Back to dashboard');
        ?>
        <section class="panel">
            <?php if ($dateOrderError): ?><p class="form-error" role="alert">The start date must be on or before the end date.</p><?php endif; ?>
            <form class="form-grid" method="get" action="<?= e(base_path() . '/index.php') ?>">
                <input type="hidden" name="page" value="activity">
                <label class="field">Entity
                    <select name="entity">
                        <option value="">All entities</option>
                        <?php foreach ($entities as $entity): ?>
                            <option value="<?= e($entity) ?>" <?= ($filters['entity'] ?? '') === $entity ? 'selected' : '' ?>><?= e(ucfirst(str_replace('_', ' ', $entity))) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="field">Action
                    <select name="action">
                        <?php option_list(['' => 'All actions'] + array_combine($actions, $actions), $filters['action'] ?? ''); ?>
                    </select>
                </label>
                <label class="field span-2">Actor
                    <input type="search" name="actor" maxlength="100" value="<?= e($filters['actor'] ?? '') ?>" placeholder="Name, email address or account ID">
                </label>
                <label class="field">From<input type="date" name="from" value="<?= e($filters['from'] ?? '') ?>"></label>
                <label class="field">To<input type="date" name="to" value="<?= e($filters['to'] ?? '') ?>"></label>
                <div class="form-actions span-2">
                    <button class="button btn-primary" type="submit">Apply filters</button>
                    <?php if ($filters): ?><a class="button" href="<?= e(url('activity')) ?>">Clear filters</a><?php endif; ?>
                </div>
            </form>
        </section>
        <section class="panel">
            <h2>Recorded activity</h2>
            <?php if (!$entries): ?>
                <?php empty_state($filters ? 'No activity matches these filters' : 'No activity recorded yet'); ?>
            <?php else: ?>
                <p class="subtle"><?= e(number_format($total)) ?> <?= $total === 1 ? 'entry' : 'entries' ?></p>
                <div class="table-wrap" tabindex="0" role="region" aria-label="Audit entries">
                    <table>
                        <caption class="sr-only">Recorded activity</caption>
                        <thead><tr><th scope="col">Time</th><th scope="col">Action</th><th scope="col">Actor</th><th scope="col">Entity</th><th scope="col">Details</th></tr></thead>
                        <tbody>
                        <?php foreach ($entries as $entry): ?>
                            <tr>
                                <td><?= e(date_label($entry['created_at'], true)) ?></td>
                                <th scope="row"><code><?= e($entry['action']) ?></code></th>
                                <td>
                                    <?= e($entry['user_id'] === null ? 'System' : user_name($entry)) ?>
                                    <?php if ($entry['user_id'] !== null): ?><br><small>Account #<?= e($entry['user_id']) ?></small><?php endif; ?>
                                </td>
                                <td>
                                    <?= e(ucfirst(str_replace('_', ' ', $entry['entity']))) ?>
                                    <?php if ($entry['entity_id'] !== null): ?> #<?= e($entry['entity_id']) ?><?php endif; ?>
                                </td>
                                <td><?php activity_details($entry); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($last > 1): ?>
                    <nav class="form-actions pagination" aria-label="Audit entry pages">
                        <p class="subtle">Page <?= e($page) ?> of <?= e($last) ?></p>
                        <?php if ($page > 1): ?><a class="button" href="<?= e(url('activity', $filters + ['p' => $page - 1])) ?>">Previous page</a><?php endif; ?>
                        <?php if ($page < $last): ?><a class="button" href="<?= e(url('activity', $filters + ['p' => $page + 1])) ?>">Next page</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <?php
    });
}

function activity_date(string $input): string
{
    if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $input)) {
        return '';
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $input);
    return $date && $date->format('Y-m-d') === $input && (int) $date->format('Y') >= 1000 ? $input : '';
}

function activity_details(array $entry): void
{
    $details = json_decode($entry['details'], true);
    ?>
    <details>
        <summary>Details<span class="sr-only"> for activity <?= e($entry['id']) ?></span></summary>
        <dl>
            <dt>Entry ID</dt><dd><?= e($entry['id']) ?></dd>
            <dt>Source IP</dt><dd><?= e($entry['ip_address']) ?></dd>
            <?php foreach (is_array($details) ? $details : [] as $key => $value): ?>
                <dt><?= e(ucfirst(str_replace('_', ' ', (string) $key))) ?></dt>
                <dd class="pre-line"><?= e(match (true) {
                    is_string($value) => $value,
                    $value === null => '—',
                    default => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                }) ?></dd>
            <?php endforeach; ?>
        </dl>
    </details>
    <?php
}
