CREATE TABLE applications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    name VARCHAR(50) NOT NULL,
    phone VARCHAR(16) NOT NULL,
    email VARCHAR(254) NOT NULL,
    comment VARCHAR(2000) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    status ENUM('pending','working','retry','fix','review','sent') NOT NULL DEFAULT 'pending',
    step ENUM('classify','add','reconcile','done') NOT NULL DEFAULT 'classify',
    priority ENUM('low','normal','high') DEFAULT NULL,
    priority_source ENUM('llm','fallback') DEFAULT NULL,
    priority_reason VARCHAR(40) DEFAULT NULL,
    portal_host VARCHAR(253) CHARACTER SET ascii DEFAULT NULL,
    originator_id VARCHAR(64) CHARACTER SET ascii DEFAULT NULL,
    origin_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    lead_id BIGINT UNSIGNED DEFAULT NULL,
    lease_token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    lease_until DATETIME(6) DEFAULT NULL,
    attempt_count INT UNSIGNED NOT NULL DEFAULT 0,
    temporary_failures INT UNSIGNED NOT NULL DEFAULT 0,
    last_attempt_at DATETIME(6) DEFAULT NULL,
    last_result VARCHAR(20) DEFAULT NULL,
    available_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    reconcile_pending BOOLEAN NOT NULL DEFAULT FALSE,
    error_code VARCHAR(40) DEFAULT NULL,
    error_http SMALLINT UNSIGNED DEFAULT NULL,
    CONSTRAINT uuid_present CHECK (CHAR_LENGTH(uuid) = 36),
    CONSTRAINT lease_pair CHECK ((lease_token IS NULL) = (lease_until IS NULL)),
    CONSTRAINT owner_only_while_working CHECK ((status = 'working') = (lease_token IS NOT NULL)),
    CONSTRAINT lead_only_when_sent CHECK ((status = 'sent') = (lead_id IS NOT NULL)),
    CONSTRAINT reconciliation_is_read_only CHECK (
        (step <> 'reconcile' OR status IN ('working','review'))
        AND (reconcile_pending = FALSE OR step = 'reconcile')
        AND (status <> 'review' OR step = 'reconcile')
    ),
    CONSTRAINT crm_identity_before_add CHECK (
        step NOT IN ('add','reconcile','done') OR
        (priority IS NOT NULL AND portal_host IS NOT NULL AND originator_id IS NOT NULL AND origin_id IS NOT NULL)
    ),
    INDEX work_schedule (status, available_at, id),
    INDEX lease_schedule (status, step, lease_until)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_as_cs;
