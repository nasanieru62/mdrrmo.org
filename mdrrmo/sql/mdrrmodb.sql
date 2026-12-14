-- Municipal Bayanihan | Fresh installation schema
-- This import resets the 33 application tables.
CREATE DATABASE IF NOT EXISTS mdrrmodb CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE mdrrmodb;
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS distribution_images;
DROP TABLE IF EXISTS distribution_items;
DROP TABLE IF EXISTS distributions;
DROP TABLE IF EXISTS inventory;
DROP TABLE IF EXISTS donation_receipts;
DROP TABLE IF EXISTS donations;
DROP TABLE IF EXISTS request_verifications;
DROP TABLE IF EXISTS request_attachments;
DROP TABLE IF EXISTS requests;
DROP TABLE IF EXISTS request_categories;
DROP TABLE IF EXISTS message_reviews;
DROP TABLE IF EXISTS message_attachments;
DROP TABLE IF EXISTS messages;
DROP TABLE IF EXISTS conversations;
DROP TABLE IF EXISTS forum_comment_images;
DROP TABLE IF EXISTS forum_comments;
DROP TABLE IF EXISTS forum_post_images;
DROP TABLE IF EXISTS forum_posts;
DROP TABLE IF EXISTS post_comments;
DROP TABLE IF EXISTS post_reactions;
DROP TABLE IF EXISTS post_images;
DROP TABLE IF EXISTS admin_posts;
DROP TABLE IF EXISTS event_images;
DROP TABLE IF EXISTS events;
DROP TABLE IF EXISTS campaign_images;
DROP TABLE IF EXISTS campaigns;
DROP TABLE IF EXISTS notifications;
DROP TABLE IF EXISTS activity_logs;
DROP TABLE IF EXISTS login_attempts;
DROP TABLE IF EXISTS account_tokens;
DROP TABLE IF EXISTS media_access;
DROP TABLE IF EXISTS media_uploads;
DROP TABLE IF EXISTS users;
SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    role ENUM('admin','donor','beneficiary') NOT NULL,
    email VARCHAR(254) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    first_name VARCHAR(100) NOT NULL,
    last_name VARCHAR(100) NOT NULL,
    phone VARCHAR(40) NOT NULL DEFAULT '',
    region VARCHAR(120) NOT NULL,
    province VARCHAR(120) NOT NULL,
    municipality VARCHAR(120) NOT NULL,
    barangay VARCHAR(120) NOT NULL,
    purok VARCHAR(120) NOT NULL,
    purok_confirmed TINYINT(1) NOT NULL DEFAULT 0,
    status ENUM('pending_email','pending','active','rejected','suspended') NOT NULL DEFAULT 'pending_email',
    status_reason VARCHAR(1000) NULL,
    id_front_id BIGINT UNSIGNED NULL,
    id_back_id BIGINT UNSIGNED NULL,
    photo_id BIGINT UNSIGNED NULL,
    verified_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY users_review (status, role, created_at),
    KEY users_locality (barangay, role, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE media_uploads (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    owner_id BIGINT UNSIGNED NULL,
    scope VARCHAR(24) NOT NULL,
    original_name VARCHAR(180) NOT NULL,
    stored_name VARCHAR(64) NOT NULL UNIQUE,
    mime_type VARCHAR(64) NOT NULL,
    byte_size INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE users
    ADD CONSTRAINT user_id_front FOREIGN KEY (id_front_id) REFERENCES media_uploads(id) ON DELETE SET NULL,
    ADD CONSTRAINT user_id_back FOREIGN KEY (id_back_id) REFERENCES media_uploads(id) ON DELETE SET NULL,
    ADD CONSTRAINT user_photo FOREIGN KEY (photo_id) REFERENCES media_uploads(id) ON DELETE SET NULL;

CREATE TABLE media_access (
    media_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (media_id, user_id),
    FOREIGN KEY (media_id) REFERENCES media_uploads(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE account_tokens (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    kind ENUM('verify','reset') NOT NULL,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY account_token_users (user_id, kind, created_at),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
    email_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE activity_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NULL,
    action VARCHAR(80) NOT NULL,
    entity VARCHAR(40) NOT NULL,
    entity_id BIGINT UNSIGNED NULL,
    details JSON NOT NULL,
    ip_address VARCHAR(45) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY activity_recent (created_at, id),
    KEY activity_entity (entity, entity_id, created_at),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    type ENUM('request','donation','verification','fulfillment','system','distribution','message') NOT NULL,
    title VARCHAR(160) NOT NULL,
    message VARCHAR(600) NOT NULL,
    link_page VARCHAR(80) NOT NULL,
    link_query JSON NOT NULL,
    read_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY notification_inbox (user_id, read_at, created_at, id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE campaigns (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    created_by BIGINT UNSIGNED NOT NULL,
    title VARCHAR(180) NOT NULL,
    description TEXT NOT NULL,
    target_amount DECIMAL(12,2) NOT NULL,
    raised_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    status ENUM('draft','active','completed','cancelled') NOT NULL DEFAULT 'draft',
    archived_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_campaigns_state (status, archived_at, start_date, end_date),
    CONSTRAINT fk_campaigns_author FOREIGN KEY (created_by) REFERENCES users(id),
    CONSTRAINT chk_campaigns_amounts CHECK (target_amount > 0 AND raised_amount >= 0),
    CONSTRAINT chk_campaigns_dates CHECK (end_date >= start_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE campaign_images (
    campaign_id BIGINT UNSIGNED NOT NULL,
    media_id BIGINT UNSIGNED NOT NULL,
    sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (campaign_id, media_id),
    CONSTRAINT fk_campaign_images_campaign FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
    CONSTRAINT fk_campaign_images_media FOREIGN KEY (media_id) REFERENCES media_uploads(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    created_by BIGINT UNSIGNED NOT NULL,
    title VARCHAR(180) NOT NULL,
    description TEXT NOT NULL,
    location VARCHAR(255) NOT NULL,
    event_date DATETIME NOT NULL,
    capacity INT UNSIGNED NOT NULL,
    status ENUM('draft','active','completed','cancelled') NOT NULL DEFAULT 'draft',
    archived_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_events_state (status, archived_at, event_date),
    CONSTRAINT fk_events_author FOREIGN KEY (created_by) REFERENCES users(id),
    CONSTRAINT chk_events_capacity CHECK (capacity > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE event_images (
    event_id BIGINT UNSIGNED NOT NULL,
    media_id BIGINT UNSIGNED NOT NULL,
    sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (event_id, media_id),
    CONSTRAINT fk_event_images_event FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE CASCADE,
    CONSTRAINT fk_event_images_media FOREIGN KEY (media_id) REFERENCES media_uploads(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE admin_posts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    created_by BIGINT UNSIGNED NOT NULL,
    post_type ENUM('announcement','distribution','event','campaign','activity') NOT NULL,
    campaign_id BIGINT UNSIGNED NULL,
    event_id BIGINT UNSIGNED NULL,
    title VARCHAR(180) NOT NULL,
    body TEXT NOT NULL,
    is_pinned BOOLEAN NOT NULL DEFAULT FALSE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_admin_posts_feed (is_pinned, created_at, id),
    CONSTRAINT fk_admin_posts_author FOREIGN KEY (created_by) REFERENCES users(id),
    CONSTRAINT fk_admin_posts_campaign FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE SET NULL,
    CONSTRAINT fk_admin_posts_event FOREIGN KEY (event_id) REFERENCES events(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE post_images (
    post_id BIGINT UNSIGNED NOT NULL,
    media_id BIGINT UNSIGNED NOT NULL,
    sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (post_id, media_id),
    CONSTRAINT fk_post_images_post FOREIGN KEY (post_id) REFERENCES admin_posts(id) ON DELETE CASCADE,
    CONSTRAINT fk_post_images_media FOREIGN KEY (media_id) REFERENCES media_uploads(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE post_reactions (
    post_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    reaction ENUM('like','heart') NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (post_id, user_id),
    CONSTRAINT fk_post_reactions_post FOREIGN KEY (post_id) REFERENCES admin_posts(id) ON DELETE CASCADE,
    CONSTRAINT fk_post_reactions_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE post_comments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    post_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    body TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_post_comments_post (post_id, created_at, id),
    CONSTRAINT fk_post_comments_post FOREIGN KEY (post_id) REFERENCES admin_posts(id) ON DELETE CASCADE,
    CONSTRAINT fk_post_comments_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE forum_posts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(180) NOT NULL,
    body TEXT NOT NULL,
    locked_by BIGINT UNSIGNED NULL,
    locked_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_forum_posts_recent (created_at, id),
    CONSTRAINT fk_forum_posts_author FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_forum_posts_moderator FOREIGN KEY (locked_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE forum_post_images (
    post_id BIGINT UNSIGNED NOT NULL,
    media_id BIGINT UNSIGNED NOT NULL,
    sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (post_id, media_id),
    CONSTRAINT fk_forum_post_images_post FOREIGN KEY (post_id) REFERENCES forum_posts(id) ON DELETE CASCADE,
    CONSTRAINT fk_forum_post_images_media FOREIGN KEY (media_id) REFERENCES media_uploads(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE forum_comments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    post_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    body TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_forum_comments_post (post_id, created_at, id),
    CONSTRAINT fk_forum_comments_post FOREIGN KEY (post_id) REFERENCES forum_posts(id) ON DELETE CASCADE,
    CONSTRAINT fk_forum_comments_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE forum_comment_images (
    comment_id BIGINT UNSIGNED NOT NULL,
    media_id BIGINT UNSIGNED NOT NULL,
    sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (comment_id, media_id),
    CONSTRAINT fk_forum_comment_images_comment FOREIGN KEY (comment_id) REFERENCES forum_comments(id) ON DELETE CASCADE,
    CONSTRAINT fk_forum_comment_images_media FOREIGN KEY (media_id) REFERENCES media_uploads(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE conversations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    donor_id BIGINT UNSIGNED NOT NULL,
    beneficiary_id BIGINT UNSIGNED NOT NULL,
    kind ENUM('opportunity','job_offer','partnership','inquiry') NOT NULL,
    subject VARCHAR(180) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_conversations_donor (donor_id, updated_at, id),
    KEY idx_conversations_beneficiary (beneficiary_id, updated_at, id),
    CONSTRAINT fk_conversations_donor FOREIGN KEY (donor_id) REFERENCES users(id),
    CONSTRAINT fk_conversations_beneficiary FOREIGN KEY (beneficiary_id) REFERENCES users(id),
    CONSTRAINT chk_conversations_distinct_people CHECK (donor_id <> beneficiary_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    conversation_id BIGINT UNSIGNED NOT NULL,
    sender_id BIGINT UNSIGNED NOT NULL,
    body TEXT NOT NULL,
    status ENUM('pending','approved','rejected','flagged') NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_messages_conversation (conversation_id, created_at, id),
    KEY idx_messages_queue (status, created_at, id),
    CONSTRAINT fk_messages_conversation FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE,
    CONSTRAINT fk_messages_sender FOREIGN KEY (sender_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE message_attachments (
    message_id BIGINT UNSIGNED NOT NULL,
    media_id BIGINT UNSIGNED NOT NULL,
    sort_order TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (message_id, media_id),
    CONSTRAINT fk_message_attachments_message FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
    CONSTRAINT fk_message_attachments_media FOREIGN KEY (media_id) REFERENCES media_uploads(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE message_reviews (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    message_id BIGINT UNSIGNED NOT NULL,
    reviewed_by BIGINT UNSIGNED NOT NULL,
    status ENUM('approved','rejected','flagged') NOT NULL,
    notes TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_message_reviews_message (message_id, id),
    CONSTRAINT fk_message_reviews_message FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE,
    CONSTRAINT fk_message_reviews_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE request_categories (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    beneficiary_id BIGINT UNSIGNED NULL,
    category_id BIGINT UNSIGNED NOT NULL,
    type ENUM('cash','goods','services') NOT NULL,
    title VARCHAR(160) NOT NULL,
    description TEXT NOT NULL,
    target_amount DECIMAL(15,2) NOT NULL,
    fulfilled_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
    unit VARCHAR(50) NOT NULL,
    target_date DATE NOT NULL,
    status ENUM('pending','approved','rejected','fulfilled','closed') NOT NULL DEFAULT 'pending',
    urgency ENUM('low','normal','high','critical') NOT NULL DEFAULT 'normal',
    cover_id BIGINT UNSIGNED NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT request_amounts CHECK (target_amount > 0 AND fulfilled_amount >= 0),
    KEY request_browse (status, category_id, urgency, created_at),
    KEY request_tracking (beneficiary_id, created_at),
    FOREIGN KEY (beneficiary_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (category_id) REFERENCES request_categories(id) ON DELETE RESTRICT,
    FOREIGN KEY (cover_id) REFERENCES media_uploads(id) ON DELETE SET NULL,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE request_attachments (
    request_id BIGINT UNSIGNED NOT NULL,
    media_id BIGINT UNSIGNED NOT NULL,
    kind ENUM('proof','document') NOT NULL,
    PRIMARY KEY (request_id, media_id),
    FOREIGN KEY (request_id) REFERENCES requests(id) ON DELETE CASCADE,
    FOREIGN KEY (media_id) REFERENCES media_uploads(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE request_verifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    request_id BIGINT UNSIGNED NOT NULL,
    admin_id BIGINT UNSIGNED NOT NULL,
    action ENUM('approved','rejected','urgency_updated','closed','created') NOT NULL,
    urgency ENUM('low','normal','high','critical') NOT NULL,
    reason VARCHAR(500) NULL,
    notes TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY request_verification_history (request_id, id),
    FOREIGN KEY (request_id) REFERENCES requests(id) ON DELETE RESTRICT,
    FOREIGN KEY (admin_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE donations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    donor_id BIGINT UNSIGNED NOT NULL,
    request_id BIGINT UNSIGNED NULL,
    campaign_id BIGINT UNSIGNED NULL,
    type ENUM('cash','goods','services') NOT NULL,
    amount DECIMAL(15,2) NOT NULL,
    unit VARCHAR(50) NOT NULL,
    item_name VARCHAR(160) NULL,
    payment_method ENUM('gcash','bank_card') NULL,
    reference_number VARCHAR(120) NULL,
    handoff_method ENUM('dropoff','pickup') NULL,
    handoff_location VARCHAR(255) NULL,
    anonymous TINYINT(1) NOT NULL DEFAULT 0,
    message TEXT NULL,
    proof_id BIGINT UNSIGNED NULL,
    status ENUM('pending','approved','rejected','confirmed') NOT NULL DEFAULT 'pending',
    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    review_notes TEXT NULL,
    confirmed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT donation_single_target CHECK ((request_id IS NULL) <> (campaign_id IS NULL)),
    CONSTRAINT donation_positive_amount CHECK (amount > 0),
    CONSTRAINT donation_cash_reference CHECK (
        type <> 'cash' OR (payment_method IS NOT NULL AND reference_number IS NOT NULL)
    ),
    KEY donation_review (status, created_at),
    KEY donor_tracking (donor_id, created_at),
    KEY request_donations (request_id, status),
    KEY campaign_donations (campaign_id, status),
    FOREIGN KEY (donor_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (request_id) REFERENCES requests(id) ON DELETE RESTRICT,
    FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE RESTRICT,
    FOREIGN KEY (proof_id) REFERENCES media_uploads(id) ON DELETE RESTRICT,
    FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE donation_receipts (
    donation_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    received_by BIGINT UNSIGNED NOT NULL,
    method ENUM('dropoff','pickup') NOT NULL,
    received_at DATETIME NOT NULL,
    location VARCHAR(255) NOT NULL,
    notes TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (donation_id) REFERENCES donations(id) ON DELETE RESTRICT,
    FOREIGN KEY (received_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inventory (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    donation_id BIGINT UNSIGNED NULL UNIQUE,
    type ENUM('cash','goods') NOT NULL,
    name VARCHAR(160) NOT NULL,
    unit VARCHAR(50) NOT NULL,
    quantity DECIMAL(15,2) NOT NULL,
    unit_value DECIMAL(15,2) NOT NULL DEFAULT 0,
    image_id BIGINT UNSIGNED NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT inventory_nonnegative_values CHECK (quantity >= 0 AND unit_value >= 0),
    KEY inventory_lookup (type, name),
    FOREIGN KEY (donation_id) REFERENCES donations(id) ON DELETE RESTRICT,
    FOREIGN KEY (image_id) REFERENCES media_uploads(id) ON DELETE SET NULL,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE distributions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    request_id BIGINT UNSIGNED NULL,
    recipient_type ENUM('individual','barangay') NOT NULL,
    beneficiary_id BIGINT UNSIGNED NULL,
    barangay VARCHAR(120) NULL,
    method ENUM('pickup','delivery') NOT NULL,
    scheduled_at DATETIME NOT NULL,
    location VARCHAR(255) NOT NULL,
    notes TEXT NULL,
    status ENUM('scheduled','released','completed','cancelled') NOT NULL DEFAULT 'scheduled',
    created_by BIGINT UNSIGNED NOT NULL,
    released_by BIGINT UNSIGNED NULL,
    released_at DATETIME NULL,
    completed_by BIGINT UNSIGNED NULL,
    completed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT distribution_recipient CHECK (
        (recipient_type = 'individual' AND beneficiary_id IS NOT NULL AND barangay IS NULL)
        OR (recipient_type = 'barangay' AND beneficiary_id IS NULL AND barangay IS NOT NULL)
    ),
    KEY distribution_queue (status, scheduled_at),
    KEY distribution_request (request_id, status),
    KEY distribution_beneficiary (beneficiary_id, scheduled_at),
    KEY distribution_barangay (barangay, scheduled_at),
    FOREIGN KEY (request_id) REFERENCES requests(id) ON DELETE RESTRICT,
    FOREIGN KEY (beneficiary_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (released_by) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (completed_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE distribution_items (
    distribution_id BIGINT UNSIGNED NOT NULL,
    inventory_id BIGINT UNSIGNED NOT NULL,
    quantity DECIMAL(15,2) NOT NULL,
    PRIMARY KEY (distribution_id, inventory_id),
    CONSTRAINT distribution_positive_quantity CHECK (quantity > 0),
    FOREIGN KEY (distribution_id) REFERENCES distributions(id) ON DELETE RESTRICT,
    FOREIGN KEY (inventory_id) REFERENCES inventory(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE distribution_images (
    distribution_id BIGINT UNSIGNED NOT NULL,
    media_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (distribution_id, media_id),
    FOREIGN KEY (distribution_id) REFERENCES distributions(id) ON DELETE RESTRICT,
    FOREIGN KEY (media_id) REFERENCES media_uploads(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO request_categories (name) VALUES
    ('Disaster Relief'),
    ('Education'),
    ('Food and Essentials'),
    ('Health and Medical'),
    ('Livelihood'),
    ('Other'),
    ('Shelter');
