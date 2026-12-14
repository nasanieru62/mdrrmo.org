<?php

declare(strict_types=1);

const MESSAGE_KINDS = [
    'opportunity' => 'Opportunity',
    'job_offer' => 'Job offer',
    'partnership' => 'Partnership',
    'inquiry' => 'Inquiry',
];

function handle_messages(string $page): void
{
    if ($page === 'moderation' || $page === 'message-review') {
        $staff = require_user(['admin']);
        if ($page === 'moderation') {
            message_moderation_queue();
        } else {
            message_staff_review((int) $staff['id']);
        }
        return;
    }

    $viewer = require_user(['donor', 'beneficiary']);
    if ($page === 'message-new') {
        require_user(['donor']);
        message_compose($viewer);
    } elseif ($page === 'thread') {
        message_thread($viewer);
    } else {
        if (param($_GET, 'beneficiary_id') !== '') {
            require_user(['donor']);
            redirect('message-new', ['beneficiary_id' => record_id($_GET, 'beneficiary_id')]);
        }
        message_inbox($viewer);
    }
}

function message_participant_scope(bool $isDonor): array
{
    if ($isDonor) {
        return ['c.beneficiary_id', 'c.donor_id = ?'];
    }

    return [
        'c.donor_id',
        "c.beneficiary_id = ? AND EXISTS (
             SELECT id FROM messages first_approved
             WHERE first_approved.conversation_id = c.id AND first_approved.sender_id = c.donor_id AND first_approved.status = 'approved'
           )",
    ];
}

function message_inbox(array $viewer): void
{
    $userId = (int) $viewer['id'];
    $isDonor = $viewer['role'] === 'donor';
    [$partner, $membership] = message_participant_scope($isDonor);
    $threads = rows(
        "SELECT c.id, c.subject, c.kind, u.first_name, u.last_name,
         (SELECT MAX(m.created_at) FROM messages m WHERE m.conversation_id = c.id
          AND (m.sender_id = ? OR m.status = 'approved')) AS last_message_at
         FROM conversations c JOIN users u ON u.id = $partner
         WHERE $membership ORDER BY last_message_at DESC, c.id DESC",
        [$userId, $userId]
    );

    render('Inbox', static function () use ($isDonor, $threads): void {
        page_heading('Inbox', 'Read and reply to moderated messages.', $isDonor ? 'message-new' : null, 'New message');
        ?>
        <section class="panel">
            <?php if ($threads): ?>
                <?php foreach ($threads as $thread): ?>
                    <div class="list-row">
                        <div>
                            <a href="<?= e(url('thread', ['id' => $thread['id']])) ?>"><strong><?= e($thread['subject']) ?></strong></a>
                            <small class="subtle"><?= e(user_name($thread)) ?> · <?= e(MESSAGE_KINDS[$thread['kind']]) ?> · <?= e(date_label($thread['last_message_at'], true)) ?></small>
                        </div>
                        <a class="button btn-muted" href="<?= e(url('thread', ['id' => $thread['id']])) ?>">Open</a>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <?php empty_state('No conversations yet', $isDonor ? 'Start a conversation with a beneficiary.' : 'Approved donor messages will appear here.'); ?>
            <?php endif; ?>
        </section>
        <?php
    });
}

function message_compose(array $viewer): void
{
    if (posted()) {
        $beneficiaryId = record_id($_POST, 'beneficiary_id');
        $kind = require_choice(param($_POST, 'kind'), array_keys(MESSAGE_KINDS), 'message type');
        $subject = form_text('subject', 'Subject', 180);
        $body = form_text('body', 'Message', 5000);
        $conversationId = transaction(static function () use ($viewer, $beneficiaryId, $kind, $subject, $body): int {
            if (one("SELECT id FROM users WHERE id = ? AND role = 'beneficiary' AND status = 'active' FOR UPDATE", [$beneficiaryId]) === null) {
                throw new InvalidArgumentException('Choose an active beneficiary to message.');
            }
            query(
                'INSERT INTO conversations (donor_id, beneficiary_id, kind, subject) VALUES (?, ?, ?, ?)',
                [(int) $viewer['id'], $beneficiaryId, $kind, $subject]
            );
            $id = new_id();
            message_enqueue($id, (int) $viewer['id'], $body);
            return $id;
        });
        flash('success', 'Message submitted for MDRRMO review.');
        redirect('thread', ['id' => $conversationId]);
    }

    $selected = param($_GET, 'beneficiary_id');
    $recipients = rows("SELECT id, first_name, last_name FROM users WHERE role = 'beneficiary' AND status = 'active' ORDER BY last_name, first_name, id");
    render('New message', static function () use ($selected, $recipients): void {
        page_heading('New message', 'MDRRMO reviews every message before it reaches a beneficiary.', 'inbox', 'Inbox');
        ?>
        <section class="panel">
            <?php if (!$recipients): ?>
                <?php empty_state('No beneficiaries available to message'); ?>
            <?php else: ?>
                <form method="post" enctype="multipart/form-data" class="form-grid" action="<?= e(url('message-new', $selected === '' ? [] : ['beneficiary_id' => $selected])) ?>">
                    <?= csrf_field() ?>
                    <label class="field">Beneficiary
                        <select name="beneficiary_id" required>
                            <option value="">Select a beneficiary</option>
                            <?php foreach ($recipients as $beneficiary): ?>
                                <option value="<?= e($beneficiary['id']) ?>" <?= (string) $beneficiary['id'] === $selected ? 'selected' : '' ?>><?= e(user_name($beneficiary)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label class="field">Message type
                        <select name="kind" required>
                            <option value="">Select a type</option>
                            <?php option_list(MESSAGE_KINDS); ?>
                        </select>
                    </label>
                    <label class="field span-2">Subject
                        <input name="subject" maxlength="180" required>
                    </label>
                    <?php message_editor_fields('Message', 'Submit for review'); ?>
                </form>
            <?php endif; ?>
        </section>
        <?php
    });
}

function message_enqueue(int $conversationId, int $senderId, string $body): void
{
    query('INSERT INTO messages (conversation_id, sender_id, body) VALUES (?, ?, ?)', [$conversationId, $senderId, $body]);
    $id = new_id();
    foreach (uploads('attachments', 'private', ['image', 'document']) as $order => $mediaId) {
        query('INSERT INTO message_attachments (message_id, media_id, sort_order) VALUES (?, ?, ?)', [$id, $mediaId, $order]);
    }
    query('UPDATE conversations SET updated_at = CURRENT_TIMESTAMP WHERE id = ?', [$conversationId]);
    audit('message.submitted', 'message', $id, ['conversation_id' => $conversationId]);
    notify_admins('message', 'Message awaiting review', 'A donor or beneficiary submitted a message for moderation.', 'message-review', ['id' => $id]);
}

function message_thread(array $viewer): void
{
    $id = record_id($_GET);
    $viewerId = (int) $viewer['id'];
    [$partner, $membership] = message_participant_scope($viewer['role'] === 'donor');
    $thread = one(
        "SELECT c.id, c.subject, c.kind, u.first_name, u.last_name
         FROM conversations c JOIN users u ON u.id = $partner
         WHERE c.id = ? AND $membership",
        [$id, $viewerId]
    );
    if ($thread === null) {
        http_error(404, 'Conversation unavailable', 'The conversation could not be opened.');
    }

    if (posted()) {
        $body = form_text('body', 'Reply', 5000);
        transaction(static function () use ($id, $viewerId, $body): void {
            if (one('SELECT id FROM conversations WHERE id = ? FOR UPDATE', [$id]) === null) {
                throw new InvalidArgumentException('The conversation could not be opened.');
            }
            message_enqueue($id, $viewerId, $body);
        });
        flash('success', 'Reply submitted for MDRRMO review.');
        redirect('thread', ['id' => $id]);
    }

    $messages = rows(
        "SELECT m.id, m.sender_id, m.body, m.status, m.created_at, u.first_name, u.last_name
         FROM messages m JOIN users u ON u.id = m.sender_id
         WHERE m.conversation_id = ? AND (m.status = 'approved' OR m.sender_id = ?) ORDER BY m.created_at, m.id",
        [$id, $viewerId]
    );
    $attachments = rows(
        "SELECT a.message_id, m.id, m.mime_type, m.original_name FROM message_attachments a
         JOIN messages visible ON visible.id = a.message_id JOIN media_uploads m ON m.id = a.media_id
         WHERE visible.conversation_id = ? AND (visible.status = 'approved' OR visible.sender_id = ?)
         ORDER BY a.message_id, a.sort_order, a.media_id",
        [$id, $viewerId]
    );
    $files = [];
    foreach ($attachments as $attachment) {
        $files[$attachment['message_id']][] = $attachment;
    }

    render('Conversation', static function () use ($thread, $viewerId, $messages, $files): void {
        page_heading($thread['subject'], MESSAGE_KINDS[$thread['kind']] . ' with ' . user_name($thread), 'inbox', 'Inbox');
        foreach ($messages as $message):
            $own = (int) $message['sender_id'] === $viewerId;
            ?>
            <article class="panel">
                <div class="record-head">
                    <div><h2><?= e($own ? 'You' : user_name($message)) ?></h2><span class="subtle"><?= e(date_label($message['created_at'], true)) ?></span></div>
                    <?php if ($own): ?><?= badge($message['status']) ?><?php endif; ?>
                </div>
                <p><?= nl2br(e($message['body'])) ?></p>
                <?php file_links($files[$message['id']] ?? []); ?>
            </article>
            <?php
        endforeach;
        ?>
        <section class="panel">
            <div class="section-title"><h2>Reply</h2><p class="subtle">MDRRMO reviews your reply before delivery.</p></div>
            <form method="post" enctype="multipart/form-data" class="form-grid" action="<?= e(url('thread', ['id' => $thread['id']])) ?>">
                <?= csrf_field() ?>
                <?php message_editor_fields('Your reply', 'Submit reply for review'); ?>
            </form>
        </section>
        <?php
    });
}

function message_editor_fields(string $label, string $submit): void
{
    ?>
    <label class="field span-2"><?= e($label) ?>
        <textarea name="body" rows="5" maxlength="5000" required></textarea>
    </label>
    <label class="field file-field span-2">Attachments (optional)
        <input type="file" name="attachments[]" multiple accept="image/jpeg,image/png,image/webp,application/pdf" aria-describedby="message-attachment-help">
        <span class="help-text" id="message-attachment-help">Choose JPEG, PNG, WebP, or PDF files up to 10 MB each.</span>
    </label>
    <div class="form-actions span-2"><button class="button btn-primary" type="submit"><?= e($submit) ?></button></div>
    <?php
}

function message_moderation_queue(): void
{
    $options = ['pending' => 'Pending review', 'flagged' => 'Flagged', 'approved' => 'Approved', 'rejected' => 'Rejected', 'all' => 'All statuses'];
    $status = param($_GET, 'status', 'pending');
    $status = isset($options[$status]) ? $status : 'pending';
    $where = $status === 'all' ? '' : ' WHERE m.status = ?';
    $params = $where === '' ? [] : [$status];
    $count = (int) one('SELECT COUNT(*) AS total FROM messages m' . $where, $params)['total'];
    $pageCount = max(1, (int) ceil($count / 25));
    $page = min(max(1, (int) param($_GET, 'p', '1')), $pageCount);

    $queue = db()->prepare(
        'SELECT m.id, m.status, m.created_at, c.subject, c.kind, u.first_name, u.last_name
         FROM messages m JOIN conversations c ON c.id = m.conversation_id JOIN users u ON u.id = m.sender_id'
         . $where . ' ORDER BY m.created_at, m.id LIMIT 25 OFFSET ?'
    );
    if ($params) {
        $queue->bindValue(1, $status);
    }
    $queue->bindValue(count($params) + 1, ($page - 1) * 25, PDO::PARAM_INT);
    $queue->execute();
    $messages = $queue->fetchAll();

    render('Message review', static function () use ($options, $status, $messages, $page, $pageCount): void {
        page_heading('Message review', 'Review messages and replies before they reach their recipients.');
        ?>
        <section class="panel">
            <form class="filter-bar" method="get" action="<?= e(base_path() . '/index.php') ?>">
                <input type="hidden" name="page" value="moderation">
                <label class="field">Status
                    <select name="status"><?php option_list($options, $status); ?></select>
                </label>
                <button class="button btn-primary" type="submit">Apply filter</button>
            </form>
            <?php if ($messages): ?>
                <div class="table-wrap" tabindex="0">
                    <table>
                        <caption class="sr-only">Messages for moderation</caption>
                        <thead><tr><th scope="col">Conversation</th><th scope="col">Sender</th><th scope="col">Status</th><th scope="col">Submitted</th><th scope="col">Action</th></tr></thead>
                        <tbody>
                        <?php foreach ($messages as $message): ?>
                            <tr>
                                <th scope="row"><?= e($message['subject']) ?><small class="subtle"><?= e(MESSAGE_KINDS[$message['kind']]) ?></small></th>
                                <td><?= e(user_name($message)) ?></td>
                                <td><?= badge($message['status']) ?></td>
                                <td><?= e(date_label($message['created_at'], true)) ?></td>
                                <td><a class="button btn-muted" href="<?= e(url('message-review', ['id' => $message['id']])) ?>">Review</a></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($pageCount > 1): ?>
                    <nav class="form-actions" aria-label="Moderation pages">
                        <?php if ($page > 1): ?><a class="button btn-muted" href="<?= e(url('moderation', ['status' => $status, 'p' => $page - 1])) ?>">Previous page</a><?php endif; ?>
                        <span class="subtle">Page <?= e($page) ?> of <?= e($pageCount) ?></span>
                        <?php if ($page < $pageCount): ?><a class="button btn-muted" href="<?= e(url('moderation', ['status' => $status, 'p' => $page + 1])) ?>">Next page</a><?php endif; ?>
                    </nav>
                <?php endif; ?>
            <?php else: ?>
                <?php empty_state('No messages in this view'); ?>
            <?php endif; ?>
        </section>
        <?php
    });
}

function message_staff_review(int $staffId): void
{
    $id = record_id($_GET);
    if (posted()) {
        message_moderate($id, $staffId);
        redirect('message-review', ['id' => $id]);
    }
    $message = one(
        "SELECT m.*, c.subject, c.kind, s.first_name, s.last_name,
         r.first_name AS recipient_first, r.last_name AS recipient_last
         FROM messages m JOIN conversations c ON c.id = m.conversation_id JOIN users s ON s.id = m.sender_id
         JOIN users r ON r.id = CASE WHEN m.sender_id = c.donor_id THEN c.beneficiary_id ELSE c.donor_id END
         WHERE m.id = ?",
        [$id]
    );
    if ($message === null) {
        http_error(404, 'Message unavailable', 'The message could not be opened.');
    }
    $files = rows(
        'SELECT f.id, f.mime_type, f.original_name FROM message_attachments a JOIN media_uploads f ON f.id = a.media_id
         WHERE a.message_id = ? ORDER BY a.sort_order, a.media_id',
        [$id]
    );
    $reviews = rows(
        'SELECT r.status, r.notes, r.created_at, u.first_name, u.last_name FROM message_reviews r JOIN users u ON u.id = r.reviewed_by
         WHERE r.message_id = ? ORDER BY r.id DESC',
        [$id]
    );

    render('Review message', static function () use ($id, $message, $files, $reviews): void {
        page_heading('Review message', $message['subject'], 'moderation', 'Message queue');
        ?>
        <section class="panel">
            <div class="record-head"><h2>Message details</h2><?= badge($message['status']) ?></div>
            <dl class="detail-list">
                <div><dt>Type</dt><dd><?= e(MESSAGE_KINDS[$message['kind']]) ?></dd></div>
                <div><dt>Sender</dt><dd><?= e(user_name($message)) ?></dd></div>
                <div><dt>Recipient</dt><dd><?= e(trim($message['recipient_first'] . ' ' . $message['recipient_last'])) ?></dd></div>
                <div><dt>Submitted</dt><dd><?= e(date_label($message['created_at'], true)) ?></dd></div>
            </dl>
            <p><?= nl2br(e($message['body'])) ?></p>
            <?php file_links($files); ?>
        </section>
        <?php if (in_array($message['status'], ['pending', 'flagged'], true)): ?>
            <section class="panel">
                <div class="section-title"><h2>Moderation decision</h2></div>
                <form method="post" class="form-grid" action="<?= e(url('message-review', ['id' => $id])) ?>">
                    <?= csrf_field() ?>
                    <label class="field span-2">Admin notes
                        <textarea name="notes" rows="3" maxlength="4000"></textarea>
                        <span class="help-text">Add staff notes when flagging or rejecting.</span>
                    </label>
                    <div class="form-actions span-2">
                        <button class="button btn-primary" name="action" value="approve" type="submit">Approve message</button>
                        <?php if ($message['status'] === 'pending'): ?>
                            <button class="button btn-muted" name="action" value="flag" type="submit">Flag message</button>
                        <?php endif; ?>
                        <button class="button btn-danger" name="action" value="reject" type="submit">Reject message</button>
                    </div>
                </form>
            </section>
        <?php endif; ?>
        <section class="panel">
            <div class="section-title"><h2>Moderation history</h2></div>
            <?php if ($reviews): ?>
                <ul class="history-list">
                    <?php foreach ($reviews as $review): ?>
                        <li>
                            <?= badge($review['status']) ?>
                            <span class="subtle"><?= e(user_name($review)) ?> · <?= e(date_label($review['created_at'], true)) ?></span>
                            <?php if ($review['notes']): ?><p><?= nl2br(e($review['notes'])) ?></p><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p class="subtle">No decisions recorded.</p>
            <?php endif; ?>
        </section>
        <?php
    });
}

function message_moderate(int $id, int $staffId): void
{
    $action = require_choice(param($_POST, 'action'), ['approve', 'reject', 'flag'], 'moderation action');
    $notes = form_text('notes', 'Admin notes', 4000, $action !== 'approve');
    $status = match ($action) {
        'approve' => 'approved',
        'reject' => 'rejected',
        'flag' => 'flagged',
    };

    transaction(static function () use ($id, $staffId, $notes, $status): void {
        $message = one('SELECT * FROM messages WHERE id = ? FOR UPDATE', [$id]);
        if ($message === null) {
            throw new InvalidArgumentException('The message could not be opened.');
        }
        if (!in_array($message['status'], ['pending', 'flagged'], true) || $message['status'] === $status) {
            throw new InvalidArgumentException('This action is unavailable for the current message status.');
        }

        $conversationId = (int) $message['conversation_id'];
        $senderId = (int) $message['sender_id'];
        $thread = one('SELECT donor_id, beneficiary_id FROM conversations WHERE id = ?', [$conversationId]);
        if ($thread === null || !in_array($senderId, [(int) $thread['donor_id'], (int) $thread['beneficiary_id']], true)) {
            throw new InvalidArgumentException('The conversation participants could not be verified.');
        }

        query('UPDATE messages SET status = ? WHERE id = ?', [$status, $id]);
        query(
            'INSERT INTO message_reviews (message_id, reviewed_by, status, notes) VALUES (?, ?, ?, ?)',
            [$id, $staffId, $status, $notes === '' ? null : $notes]
        );
        audit('message.' . $status, 'message', $id, ['conversation_id' => $conversationId]);
        if ($status === 'approved') {
            $recipientId = (int) $thread[(int) $thread['donor_id'] === $senderId ? 'beneficiary_id' : 'donor_id'];
            foreach (rows('SELECT media_id FROM message_attachments WHERE message_id = ?', [$id]) as $file) {
                grant_media((int) $file['media_id'], $recipientId);
            }
            notify($recipientId, 'message', 'New inbox message', 'MDRRMO approved a message for your inbox.', 'thread', ['id' => $conversationId]);
        }

        $senderNotice = match ($status) {
            'approved' => 'MDRRMO approved your message and delivered it to the recipient.',
            'rejected' => 'MDRRMO reviewed your message and declined delivery.',
            'flagged' => 'MDRRMO flagged your message for further review.',
        };
        notify($senderId, 'message', 'Message ' . $status, $senderNotice, 'thread', ['id' => $conversationId]);
    });

    flash('success', 'Message ' . $status . '.');
}
