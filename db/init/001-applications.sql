CREATE TABLE applications (
    uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    name VARCHAR(50) NOT NULL,
    phone VARCHAR(16) NOT NULL,
    email VARCHAR(254) NOT NULL,
    comment VARCHAR(2000) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    status ENUM('pending','preparing','adding','retry','fix','reconcile_queued','reconciling','review','sent') NOT NULL DEFAULT 'pending',
    priority ENUM('low','normal','high') DEFAULT NULL,
    priority_reason VARCHAR(40) DEFAULT NULL,
    portal_host VARCHAR(253) CHARACTER SET ascii DEFAULT NULL,
    originator_id VARCHAR(64) CHARACTER SET ascii DEFAULT NULL,
    lead_id BIGINT UNSIGNED DEFAULT NULL,
    lease_token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    lease_until DATETIME(6) DEFAULT NULL,
    temporary_failures INT UNSIGNED NOT NULL DEFAULT 0,
    available_at DATETIME(6) DEFAULT CURRENT_TIMESTAMP(6),
    error_code VARCHAR(40) DEFAULT NULL,
    CONSTRAINT applications_uuid_present CHECK (CHAR_LENGTH(uuid) = 36),
    CONSTRAINT applications_lease_pair CHECK ((lease_token IS NULL) = (lease_until IS NULL)),
    CONSTRAINT applications_active_owner CHECK (
        (status IN ('preparing','adding','reconciling')) = (lease_token IS NOT NULL)
    ),
    CONSTRAINT applications_sent_lead CHECK ((status = 'sent') = (lead_id IS NOT NULL)),
    CONSTRAINT applications_priority_reason CHECK (
        priority_reason IS NULL OR (priority IS NOT NULL AND CHAR_LENGTH(priority_reason) > 0)
    ),
    CONSTRAINT applications_crm_identity CHECK (
        (portal_host IS NULL) = (originator_id IS NULL)
        AND (status NOT IN ('adding','reconcile_queued','reconciling','review','sent')
             OR (priority IS NOT NULL AND portal_host IS NOT NULL))
    ),
    INDEX work_schedule (status, available_at),
    INDEX lease_schedule (status, lease_until),
    INDEX applications_listing (created_at DESC, uuid DESC)
) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_as_cs;
