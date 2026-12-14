<?php
declare(strict_types=1);

function handle_public_programs(string $page): void
{
    match ($page) {
        'campaign' => show_public_program(true),
        'event' => show_public_program(false),
        default => public_programs_catalog(),
    };
}

function public_programs_catalog(): void
{
    [$campaigns, $campaignPage, $campaignPages] = public_program_cards(true);
    [$events, $eventPage, $eventPages] = public_program_cards(false);

    render('Programs & events', static function () use ($campaigns, $campaignPage, $campaignPages, $events, $eventPage, $eventPages): void {
        page_heading('Programs & events', 'See how MDRRMO Polomolok is responding to community needs and bringing people together.');
        ?>
        <div class="stack">
            <section aria-labelledby="campaigns-heading">
                <h2 class="section-title" id="campaigns-heading">Campaigns</h2>
                <?php if (!$campaigns): ?>
                    <div class="panel"><?php empty_state('No published campaigns yet'); ?></div>
                <?php else: ?>
                    <div class="card-grid">
                        <?php foreach ($campaigns as $campaign): ?>
                            <article class="panel">
                                <?php program_card_heading($campaign); ?>
                                <dl>
                                    <dt>Dates</dt><dd><?= e(date_label($campaign['start_date'])) ?> – <?= e(date_label($campaign['end_date'])) ?></dd>
                                    <dt>Raised</dt><dd><?= e(money($campaign['raised_amount'])) ?> of <?= e(money($campaign['target_amount'])) ?></dd>
                                </dl>
                                <?php progress_meter($campaign['raised_amount'], $campaign['target_amount']); ?>
                                <div class="form-actions"><a class="button btn-muted" href="<?= e(url('campaign', ['id' => $campaign['id']])) ?>">View campaign<span class="sr-only"> <?= e($campaign['title']) ?></span></a></div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php program_catalog_pagination('campaigns', $campaignPage, $campaignPages, $eventPage); ?>
            </section>
            <section aria-labelledby="events-heading">
                <h2 class="section-title" id="events-heading">Community events</h2>
                <?php if (!$events): ?>
                    <div class="panel"><?php empty_state('No published events yet'); ?></div>
                <?php else: ?>
                    <div class="card-grid">
                        <?php foreach ($events as $event): ?>
                            <article class="panel">
                                <?php program_card_heading($event); ?>
                                <dl>
                                    <dt>Date and time</dt><dd><?= e(date_label($event['event_date'], true)) ?></dd>
                                    <dt>Location</dt><dd><?= e($event['location']) ?></dd>
                                    <dt>Capacity</dt><dd><?= e(number_format((int) $event['capacity'])) ?> people</dd>
                                </dl>
                                <div class="form-actions"><a class="button btn-muted" href="<?= e(url('event', ['id' => $event['id']])) ?>">View event<span class="sr-only"> <?= e($event['title']) ?></span></a></div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php program_catalog_pagination('events', $eventPage, $eventPages, $campaignPage); ?>
            </section>
        </div>
        <?php
    });
}

function public_program_cards(bool $campaign): array
{
    $table = $campaign ? 'campaigns' : 'events';
    $imageTable = $campaign ? 'campaign_images' : 'event_images';
    $imageForeignKey = $campaign ? 'campaign_id' : 'event_id';
    $dateField = $campaign ? 'end_date' : 'event_date';
    $visible = "p.archived_at IS NULL AND p.status IN ('active', 'completed')";
    $total = (int) one("SELECT COUNT(*) AS total FROM {$table} AS p WHERE {$visible}")['total'];
    $pageSize = 12;
    $pageCount = max(1, (int) ceil($total / $pageSize));
    $pageNumber = min($pageCount, max(1, (int) param($_GET, $table, '1')));
    $statement = db()->prepare(
        "SELECT p.*, (SELECT i.media_id FROM {$imageTable} AS i WHERE i.{$imageForeignKey} = p.id
                      ORDER BY i.sort_order, i.media_id LIMIT 1) AS cover_id
         FROM {$table} AS p WHERE {$visible}
         ORDER BY p.status = 'active' DESC,
                  CASE WHEN p.status = 'active' THEN p.{$dateField} END ASC,
                  p.{$dateField} DESC, p.id DESC
         LIMIT ? OFFSET ?"
    );
    $statement->bindValue(1, $pageSize, PDO::PARAM_INT);
    $statement->bindValue(2, ($pageNumber - 1) * $pageSize, PDO::PARAM_INT);
    $statement->execute();
    return [$statement->fetchAll(), $pageNumber, $pageCount];
}

function program_card_heading(array $record): void
{
    ?>
    <?php if ($record['cover_id']): ?>
        <img class="card-cover" src="<?= e(media_url((int) $record['cover_id'])) ?>" alt="" loading="lazy">
    <?php endif; ?>
    <h3 class="pre-line"><?= e($record['title']) ?></h3>
    <div class="record-meta"><?= badge($record['status']) ?></div>
    <?php
}

function program_catalog_pagination(string $section, int $page, int $pageCount, int $otherPage): void
{
    if ($pageCount < 2) {
        return;
    }
    $otherSection = $section === 'campaigns' ? 'events' : 'campaigns';
    $sectionName = $section === 'campaigns' ? 'Campaign' : 'Event';
    $urlFor = static fn (int $number): string => url('programs', [$section => $number, $otherSection => $otherPage]) . '#' . $section . '-heading';
    ?>
    <nav class="form-actions pagination" aria-label="<?= e($sectionName . ' pages') ?>">
        <p class="subtle">Page <?= e($page) ?> of <?= e($pageCount) ?></p>
        <?php if ($page > 1): ?><a class="button" href="<?= e($urlFor($page - 1)) ?>">Previous page</a><?php endif; ?>
        <?php if ($page < $pageCount): ?><a class="button" href="<?= e($urlFor($page + 1)) ?>">Next page</a><?php endif; ?>
    </nav>
    <?php
}

function show_public_program(bool $campaign): void
{
    $kind = $campaign ? 'campaign' : 'event';
    $id = record_id($_GET);
    $viewer = current_user();
    $role = $viewer['role'] ?? null;
    $editor = $role === 'admin';
    $record = one(
        $campaign
            ? "SELECT *, (status = 'active' AND archived_at IS NULL
                           AND start_date <= CURRENT_DATE AND end_date >= CURRENT_DATE) AS accepts_donations
               FROM campaigns WHERE id = ?"
            : 'SELECT * FROM events WHERE id = ?',
        [$id]
    );
    if (!$record || (!$editor && ($record['archived_at'] !== null || !in_array($record['status'], ['active', 'completed'], true)))) {
        http_error(404, ucfirst($kind) . ' unavailable', 'This ' . $kind . ' could not be opened.');
    }

    $images = rows(
        "SELECT i.media_id, m.original_name, m.mime_type
         FROM {$kind}_images AS i JOIN media_uploads AS m ON m.id = i.media_id
         WHERE i.{$kind}_id = ? ORDER BY i.sort_order, i.media_id",
        [$id]
    );
    $cover = array_shift($images);
    $editRoute = $editor && $record['archived_at'] === null ? $kind . '-edit' : null;
    render($record['title'], static function () use ($record, $campaign, $kind, $id, $role, $cover, $images, $editRoute): void {
        page_heading($record['title'], $campaign ? 'MDRRMO campaign' : 'Community event', $editRoute, 'Edit ' . $kind, ['id' => $id]);
        ?>
        <div class="stack">
            <section class="panel">
                <?php if ($cover): ?>
                    <a href="<?= e(media_url((int) $cover['media_id'])) ?>" aria-label="Open cover photo"><img class="card-cover" src="<?= e(media_url((int) $cover['media_id'])) ?>" alt=""></a>
                <?php endif; ?>
                <div class="record-meta">
                    <?= badge($record['status']) ?>
                    <?php if ($record['archived_at']): ?><?= badge('archived') ?><?php endif; ?>
                </div>
                <dl>
                    <?php if ($campaign): ?>
                        <dt>Campaign dates</dt><dd><?= e(date_label($record['start_date'])) ?> – <?= e(date_label($record['end_date'])) ?></dd>
                        <dt>Amount raised</dt><dd><?= e(money($record['raised_amount'])) ?></dd>
                        <dt>Fundraising goal</dt><dd><?= e(money($record['target_amount'])) ?></dd>
                    <?php else: ?>
                        <dt>Date and time</dt><dd><?= e(date_label($record['event_date'], true)) ?></dd>
                        <dt>Location</dt><dd class="pre-line"><?= e($record['location']) ?></dd>
                        <dt>Capacity</dt><dd><?= e(number_format((int) $record['capacity'])) ?> people</dd>
                    <?php endif; ?>
                </dl>
                <?php if ($campaign) progress_meter($record['raised_amount'], $record['target_amount']); ?>
                <h2 class="section-title">About this <?= e($kind) ?></h2>
                <p class="pre-line"><?= e($record['description']) ?></p>
                <div class="form-actions">
                    <?php if ($campaign && $record['accepts_donations'] && $role === 'donor'): ?>
                        <a class="button btn-primary" href="<?= e(url('donate', ['campaign_id' => $id])) ?>">Donate</a>
                    <?php elseif ($campaign && $record['accepts_donations'] && $role === null): ?>
                        <a class="button btn-primary" href="<?= e(url('login')) ?>">Sign in to donate</a>
                    <?php endif; ?>
                    <a class="button" href="<?= e(url('programs')) ?>">Back to programs &amp; events</a>
                </div>
            </section>
            <?php if ($images): ?>
                <section class="panel">
                    <h2>More photos</h2>
                    <?php file_links($images); ?>
                </section>
            <?php endif; ?>
        </div>
        <?php
    });
}
