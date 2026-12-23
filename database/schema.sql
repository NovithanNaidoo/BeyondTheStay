SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS sent_emails;
DROP TABLE IF EXISTS invoices;
DROP TABLE IF EXISTS ticket_messages;
DROP TABLE IF EXISTS support_tickets;
DROP TABLE IF EXISTS audit_logs;
DROP TABLE IF EXISTS user_documents;
DROP TABLE IF EXISTS deposits;
DROP TABLE IF EXISTS bookings;
DROP TABLE IF EXISTS property_media;
DROP TABLE IF EXISTS properties;
DROP TABLE IF EXISTS users;
SET FOREIGN_KEY_CHECKS = 1;

CREATE TABLE users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    role ENUM('student','landlord','admin') NOT NULL,
    first_name VARCHAR(80) NOT NULL,
    last_name VARCHAR(80) NOT NULL,
    email VARCHAR(190) NOT NULL UNIQUE,
    phone VARCHAR(30) NOT NULL,
    student_number VARCHAR(30) NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    status ENUM('active','suspended') NOT NULL DEFAULT 'active',
    verified_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_users_role_status (role, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE properties (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    landlord_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(160) NOT NULL,
    description TEXT NOT NULL,
    address_line VARCHAR(190) NOT NULL,
    suburb VARCHAR(100) NOT NULL,
    city VARCHAR(100) NOT NULL,
    province VARCHAR(80) NOT NULL,
    near_institution VARCHAR(160) NOT NULL,
    monthly_rent DECIMAL(10,2) NOT NULL,
    deposit_amount DECIMAL(10,2) NOT NULL,
    available_rooms SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    instant_book TINYINT(1) NOT NULL DEFAULT 0,
    nsfas_accredited TINYINT(1) NOT NULL DEFAULT 0,
    rating DECIMAL(2,1) NOT NULL DEFAULT 0.0,
    cover_image VARCHAR(190) NOT NULL DEFAULT 'property-1.svg',
    amenities_json JSON NOT NULL,
    status ENUM('draft','pending_review','published','suspended') NOT NULL DEFAULT 'pending_review',
    verified_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_properties_landlord FOREIGN KEY (landlord_id) REFERENCES users(id),
    CONSTRAINT chk_monthly_rent CHECK (monthly_rent > 0),
    CONSTRAINT chk_deposit_amount CHECK (deposit_amount >= 0),
    INDEX idx_property_search (status, city, monthly_rent),
    INDEX idx_property_flags (nsfas_accredited, instant_book)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE property_media (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id BIGINT UNSIGNED NOT NULL,
    media_type ENUM('image','video','floor_plan','tour_360') NOT NULL,
    media_url VARCHAR(500) NOT NULL,
    caption VARCHAR(190) NULL,
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    -- Where this image came from. 'upload' is a landlord's own photograph;
    -- the stock providers require visible credit under their licences, so
    -- attribution and source_url are not optional for those rows.
    source ENUM('upload','pexels','unsplash','openverse','placeholder') NOT NULL DEFAULT 'upload',
    source_ref VARCHAR(120) NULL COMMENT 'the provider photo id, so the same image is never fetched twice',
    attribution VARCHAR(190) NULL COMMENT 'photographer name, displayed on the listing',
    source_url VARCHAR(500) NULL COMMENT 'link back to the original, as the licence requires',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_media_property FOREIGN KEY (property_id) REFERENCES properties(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE bookings (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    property_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,
    move_in_date DATE NOT NULL,
    message VARCHAR(1000) NULL,
    monthly_rent DECIMAL(10,2) NOT NULL,
    deposit_amount DECIMAL(10,2) NOT NULL,
    status ENUM('pending','approved','deposit_held','checked_in','completed','rejected','cancelled') NOT NULL DEFAULT 'pending',
    response_deadline DATETIME NULL,
    responded_at DATETIME NULL,
    checked_in_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_booking_property FOREIGN KEY (property_id) REFERENCES properties(id),
    CONSTRAINT fk_booking_student FOREIGN KEY (student_id) REFERENCES users(id),
    INDEX idx_booking_student (student_id, status),
    INDEX idx_booking_property (property_id, status),
    INDEX idx_booking_deadline (status, response_deadline)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE deposits (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    booking_id BIGINT UNSIGNED NOT NULL UNIQUE,
    amount DECIMAL(10,2) NOT NULL,
    status ENUM('not_paid','held','released','refunded') NOT NULL DEFAULT 'not_paid',
    reference_code VARCHAR(40) NULL UNIQUE,

    -- What the payment gateway reported. Kept so a disagreement between
    -- our record and theirs can be investigated rather than argued about.
    gateway VARCHAR(30) NULL COMMENT 'paystack, or simulated',
    gateway_status VARCHAR(40) NULL COMMENT 'success, failed, abandoned',
    paid_amount DECIMAL(10,2) NULL COMMENT 'what was actually taken',
    gateway_payload JSON NULL COMMENT 'the verification response',

    paid_at DATETIME NULL,
    released_at DATETIME NULL,
    refunded_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_deposit_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,
    -- Named for the table, not the column: properties already has a
    -- chk_deposit_amount, and MySQL requires CHECK names to be unique
    -- across the whole database rather than per table.
    CONSTRAINT chk_deposits_amount CHECK (amount >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_documents (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    document_type ENUM('nsfas_proof','identity','accreditation','ownership') NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    stored_name VARCHAR(255) NOT NULL UNIQUE,
    mime_type VARCHAR(100) NOT NULL,
    file_size INT UNSIGNED NOT NULL,
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_document_owner FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_document_reviewer FOREIGN KEY (reviewed_by) REFERENCES users(id),
    INDEX idx_document_review (status, uploaded_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NULL,
    action VARCHAR(100) NOT NULL,
    entity_type VARCHAR(60) NULL,
    entity_id BIGINT UNSIGNED NULL,
    details_json JSON NULL,
    ip_address VARCHAR(45) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_audit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_audit_action_time (action, created_at),
    INDEX idx_audit_entity (entity_type, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ═══════════════════════════════════════════════════════════════════════
-- SUPPORT TICKETS
--
-- A student who has moved in and found the geyser broken, or who has paid
-- a deposit that has not appeared, needs somewhere to raise it. Email is
-- not somewhere: it has no status, no owner and no record.
--
-- Two tables, deliberately:
--
--   support_tickets   the issue itself, and its current state
--   ticket_messages   the conversation, one row per message
--
-- The state lives on the ticket, not on the latest message. That matters
-- because "who is this waiting on?" is a property of the issue, and a
-- message does not change it reliably - staff can add a note without
-- handing the ticket back to the student.
-- ═══════════════════════════════════════════════════════════════════════

CREATE TABLE support_tickets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    -- Human-readable, e.g. BTS-0001. Students quote this; nobody quotes
    -- a primary key. Generated on insert, never reused.
    reference VARCHAR(20) NOT NULL UNIQUE,

    raised_by BIGINT UNSIGNED NOT NULL,

    -- Optional context. A ticket may be about a specific booking or
    -- property, or about nothing in particular ("I can't log in").
    -- ON DELETE SET NULL: deleting a property must not erase the
    -- complaint that was made about it.
    booking_id  BIGINT UNSIGNED NULL,
    property_id BIGINT UNSIGNED NULL,

    category ENUM(
        'maintenance',      -- something is broken at the property
        'payment',          -- deposit, refund, release to landlord
        'landlord_conduct', -- behaviour, access, unlawful entry
        'listing_accuracy', -- the advert did not match reality
        'safety',           -- security, habitability - never auto-closed
        'account',          -- login, verification, documents
        'other'
    ) NOT NULL,

    subject VARCHAR(190) NOT NULL,

    priority ENUM('low','normal','high','urgent') NOT NULL DEFAULT 'normal',

    -- awaiting_student: staff have replied, the ball is with the student.
    -- awaiting_staff:   the student has replied, the ball is with us.
    -- resolved:         we believe it is fixed, but it can be reopened.
    -- closed:           finished. Reopening creates a new ticket.
    status ENUM('open','awaiting_student','awaiting_staff','resolved','closed')
        NOT NULL DEFAULT 'open',

    assigned_to BIGINT UNSIGNED NULL COMMENT 'admin handling it; NULL means unassigned',

    -- Stored rather than derived. Computing "time to first response" from
    -- the messages table means a join and a MIN() on every report, and it
    -- breaks the moment a message is deleted.
    first_response_at DATETIME NULL,
    resolved_at       DATETIME NULL,
    closed_at         DATETIME NULL,

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,

    CONSTRAINT fk_ticket_raiser   FOREIGN KEY (raised_by)   REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_ticket_assignee FOREIGN KEY (assigned_to) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_ticket_booking  FOREIGN KEY (booking_id)  REFERENCES bookings(id) ON DELETE SET NULL,
    CONSTRAINT fk_ticket_property FOREIGN KEY (property_id) REFERENCES properties(id) ON DELETE SET NULL,

    -- "My tickets", newest first.
    INDEX idx_ticket_owner (raised_by, status, created_at),
    -- The staff queue: what is waiting, worst first.
    INDEX idx_ticket_queue (status, priority, created_at),
    INDEX idx_ticket_assignee (assigned_to, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE ticket_messages (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_id BIGINT UNSIGNED NOT NULL,

    -- NULL once the author's account is deleted. The message stays, because
    -- removing half a conversation makes the other half misleading.
    author_id BIGINT UNSIGNED NULL,

    body TEXT NOT NULL,

    -- An internal note is staff-only. It must never be rendered on the
    -- student's view of the ticket. This flag is the whole protection, so
    -- every query that builds the student view has to filter on it - and
    -- there is a test for exactly that.
    is_internal TINYINT(1) NOT NULL DEFAULT 0,

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    CONSTRAINT fk_message_ticket FOREIGN KEY (ticket_id) REFERENCES support_tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_message_author FOREIGN KEY (author_id) REFERENCES users(id) ON DELETE SET NULL,

    INDEX idx_message_thread (ticket_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ═══════════════════════════════════════════════════════════════════════
-- INVOICES AND SENT EMAIL
--
-- Kept identical to database/migrate_add_invoices.php. If you change one,
-- change the other, or a fresh install and an upgraded one stop matching.
-- ═══════════════════════════════════════════════════════════════════════

CREATE TABLE invoices (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    invoice_number VARCHAR(20) NOT NULL UNIQUE
        COMMENT 'BTS-INV-0001. Sequential, never reused, never renumbered.',

    booking_id BIGINT UNSIGNED NOT NULL,
    student_id BIGINT UNSIGNED NOT NULL,

    -- Frozen at issue. Deliberately not read from the booking later.
    deposit_amount DECIMAL(10,2) NOT NULL,
    rent_amount    DECIMAL(10,2) NOT NULL,
    total_amount   DECIMAL(10,2) NOT NULL,
    currency       CHAR(3) NOT NULL DEFAULT 'ZAR',

    -- A copy of who it was billed to, for the same reason. If the
    -- student later changes their surname, the issued document does
    -- not silently change with it.
    billed_to_name  VARCHAR(190) NOT NULL,
    billed_to_email VARCHAR(190) NOT NULL,

    status ENUM('issued','paid','void') NOT NULL DEFAULT 'issued',

    pdf_path VARCHAR(255) NULL COMMENT 'relative to storage/invoices',

    issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    paid_at   DATETIME NULL,
    voided_at DATETIME NULL,

    -- An invoice is never deleted when a booking is. Cancelling a
    -- booking does not un-issue a document that has already been sent
    -- to somebody; it is voided instead.
    CONSTRAINT fk_invoice_booking FOREIGN KEY (booking_id)
        REFERENCES bookings(id) ON DELETE RESTRICT,
    CONSTRAINT fk_invoice_student FOREIGN KEY (student_id)
        REFERENCES users(id) ON DELETE RESTRICT,

    INDEX idx_invoice_booking (booking_id),
    INDEX idx_invoice_student (student_id, issued_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sent_emails (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,

    recipient_email VARCHAR(190) NOT NULL,
    recipient_id    BIGINT UNSIGNED NULL,

    template  VARCHAR(60) NOT NULL COMMENT 'booking_confirmed, invoice_issued, …',
    subject   VARCHAR(255) NOT NULL,
    body_html MEDIUMTEXT NOT NULL,

    -- What it was about, so a booking page can show its own history.
    booking_id BIGINT UNSIGNED NULL,
    invoice_id BIGINT UNSIGNED NULL,

    attachment_name VARCHAR(190) NULL,

    status ENUM('queued','sent','failed') NOT NULL DEFAULT 'queued',
    error_message VARCHAR(500) NULL,

    sent_by BIGINT UNSIGNED NULL COMMENT 'the admin who pressed send; NULL if automatic',

    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at    DATETIME NULL,

    -- SET NULL rather than CASCADE throughout: deleting a booking must
    -- not erase the evidence that an email about it was sent.
    CONSTRAINT fk_email_recipient FOREIGN KEY (recipient_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_email_booking   FOREIGN KEY (booking_id)   REFERENCES bookings(id) ON DELETE SET NULL,
    CONSTRAINT fk_email_invoice   FOREIGN KEY (invoice_id)   REFERENCES invoices(id) ON DELETE SET NULL,
    CONSTRAINT fk_email_sender    FOREIGN KEY (sent_by)      REFERENCES users(id) ON DELETE SET NULL,

    INDEX idx_email_booking (booking_id, created_at),
    INDEX idx_email_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
