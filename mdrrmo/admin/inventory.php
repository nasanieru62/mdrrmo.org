<?php
declare(strict_types=1);

function handle_inventory(string $page): void
{
    $admin = require_user(['admin']);
    if ($page === 'inventory-new') {
        inventory_add($admin);
        return;
    }

    $type = param($_GET, 'type');
    $search = mb_substr(param($_GET, 'search'), 0, 100);
    $types = ['cash' => 'Cash', 'goods' => 'Goods'];
    $type = isset($types[$type]) ? $type : '';
    $where = [];
    $parameters = [];
    if ($type) {
        $where[] = 'i.type = ?';
        $parameters[] = $type;
    }
    if ($search !== '') {
        $where[] = "i.name LIKE ? ESCAPE '!'";
        $parameters[] = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }
    $from = ' FROM inventory i' . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
    $count = (int) one('SELECT COUNT(*) AS count' . $from, $parameters)['count'];
    $pages = max(1, (int) ceil($count / 25));
    $current = min($pages, max(1, (int) param($_GET, 'p', '1')));
    $statement = db()->prepare('SELECT i.*' . $from . ' ORDER BY i.id DESC LIMIT 25 OFFSET ?');
    foreach ($parameters as $index => $parameter) {
        $statement->bindValue($index + 1, $parameter);
    }
    $statement->bindValue(count($parameters) + 1, ($current - 1) * 25, PDO::PARAM_INT);
    $statement->execute();
    $items = $statement->fetchAll();

    render('Inventory', static function () use ($items, $types, $type, $search, $count, $pages, $current): void {
        page_heading('Inventory', 'Track available stock and funds from confirmed donations and manual entries.', 'inventory-new', 'Add inventory');
        ?>
        <section class="panel">
            <form method="get" class="filter-bar" action="<?= e(base_path() . '/index.php') ?>">
                <input type="hidden" name="page" value="inventory">
                <label class="field">Search inventory<input type="search" name="search" value="<?= e($search) ?>" maxlength="100" placeholder="Item name"></label>
                <label class="field">Type<select name="type"><?php option_list(['' => 'Cash and goods'] + $types, $type); ?></select></label>
                <button class="button btn-primary" type="submit">Apply filters</button>
            </form>
            <?php if (!$items): ?>
                <?php empty_state($type || $search ? 'No matching inventory' : 'No inventory yet', 'Confirmed donations and staff entries will appear here.'); ?>
            <?php else: ?>
                <div class="table-wrap" tabindex="0" role="region" aria-label="Inventory records">
                    <table>
                        <thead><tr><th scope="col">Item</th><th scope="col">Type</th><th scope="col">Available</th><th scope="col">Value per unit</th><th scope="col">Source</th></tr></thead>
                        <tbody>
                        <?php foreach ($items as $item): ?>
                            <tr>
                                <th scope="row">
                                    <?php if ($item['image_id']): ?><a class="inventory-photo" href="<?= e(media_url((int) $item['image_id'])) ?>" target="_blank" rel="noopener"><img src="<?= e(media_url((int) $item['image_id'])) ?>" loading="lazy" alt="<?= e($item['name']) ?>"></a><?php endif; ?>
                                    <?= e($item['name']) ?>
                                    <small><?= e(date_label($item['created_at'])) ?></small>
                                </th>
                                <td><?= e($types[$item['type']]) ?></td>
                                <td><?= e($item['type'] === 'cash' ? money($item['quantity']) : quantity($item['quantity']) . ' ' . $item['unit']) ?></td>
                                <td><?= e($item['type'] === 'cash' ? '—' : ((float) $item['unit_value'] > 0 ? money($item['unit_value']) : '—')) ?></td>
                                <td><?php if ($item['donation_id']): ?><a href="<?= e(url('donation-review', ['id' => $item['donation_id']])) ?>">Donation #<?= e($item['donation_id']) ?></a><?php else: ?>Manual entry<?php endif; ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($pages > 1): ?>
                    <nav class="form-actions" aria-label="Inventory pages">
                        <span class="subtle"><?= e($count) ?> records · Page <?= e($current) ?> of <?= e($pages) ?></span>
                        <?php if ($current > 1): ?><a class="button" href="<?= e(url('inventory', ['p' => $current - 1, 'type' => $type, 'search' => $search])) ?>">Previous page</a><?php endif; ?>
                        <?php if ($current < $pages): ?><a class="button" href="<?= e(url('inventory', ['p' => $current + 1, 'type' => $type, 'search' => $search])) ?>">Next page</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <?php
    });
}

function inventory_add(array $admin): void
{
    $error = null;
    if (posted()) {
        try {
            $type = require_choice(param($_POST, 'type'), ['cash', 'goods'], 'inventory type');
            $name = form_text('name', 'Item name', 160);
            $amount = form_amount('quantity', $type === 'cash' ? 'Amount' : 'Quantity');
            $unit = $type === 'cash' ? 'PHP' : form_text('unit', 'Unit', 50);
            $value = $type === 'cash' ? '1.00' : param($_POST, 'unit_value', '0');
            if ($value === '') {
                $value = '0';
            }
            if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D', $value)) {
                throw new InvalidArgumentException('Enter a unit value with at most two decimal places.');
            }
            transaction(static function () use ($admin, $type, $name, $unit, $amount, $value): void {
                $image = upload('image', 'inventory');
                query('INSERT INTO inventory (type, name, unit, quantity, unit_value, image_id, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)', [
                    $type, $name, $unit, $amount, $value, $image, $admin['id'],
                ]);
                audit('inventory.created', 'inventory', new_id(), ['type' => $type, 'quantity' => $amount]);
            });
            flash('success', 'Inventory entry added.');
            redirect('inventory');
        } catch (InvalidArgumentException $exception) {
            $error = $exception->getMessage();
        }
    }
    render('Add inventory', static function () use ($error): void {
        page_heading('Add inventory', 'Record cash or goods received outside the donation queue.', 'inventory', 'View inventory');
        ?>
        <section class="panel">
            <?php if ($error): ?><p class="form-error" role="alert"><?= e($error) ?></p><?php endif; ?>
            <form method="post" enctype="multipart/form-data" action="<?= e(url('inventory-new')) ?>" class="form-grid">
                <?= csrf_field() ?>
                <label class="field">Type<select name="type" data-field-toggle><?php option_list(['goods' => 'Goods', 'cash' => 'Cash'], param($_POST, 'type', 'goods')); ?></select></label>
                <label class="field">Item name<input name="name" required maxlength="160" value="<?= e(param($_POST, 'name')) ?>"></label>
                <label class="field">Quantity or amount in pesos<input name="quantity" type="number" min="0.01" step="0.01" required value="<?= e(param($_POST, 'quantity')) ?>"></label>
                <label class="field" data-show-for="goods">Unit<input name="unit" maxlength="50" placeholder="e.g. packs" value="<?= e(param($_POST, 'unit')) ?>"></label>
                <label class="field" data-show-for="goods">Estimated value per unit (₱)<input name="unit_value" type="number" min="0" step="0.01" value="<?= e(param($_POST, 'unit_value')) ?>"></label>
                <label class="field">Image<input type="file" name="image" accept="image/jpeg,image/png,image/webp"></label>
                <div class="form-actions span-2"><button class="button btn-primary" type="submit">Save inventory</button></div>
            </form>
        </section>
        <?php
    });
}
