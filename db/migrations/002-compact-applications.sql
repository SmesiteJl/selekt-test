-- Stop all application writers and take an external backup before running this file.
-- From the project directory, against the running MySQL service (no --force):
-- docker compose exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -u root "$MYSQL_DATABASE"' < db/migrations/002-compact-applications.sql
-- On error keep writers stopped. Inspect SHOW COLUMNS FROM applications and SHOW TABLES LIKE 'applications%'.
-- If applications still has id, resolve the error, remove any leftover applications_compact
-- and compact_applications_v2 procedure, then rerun against the untouched legacy table.
-- If applications has no id, the rename completed. Do not rerun; verify applications,
-- then remove any leftover applications_pre_compact and compact_applications_v2 procedure.

SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION';

DELIMITER //
CREATE PROCEDURE compact_applications_v2()
BEGIN
    IF EXISTS (SELECT 1 FROM applications WHERE origin_id IS NOT NULL AND origin_id <> uuid) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Legacy origin_id differs from uuid';
    END IF;

    IF EXISTS (
        SELECT 1 FROM applications
        WHERE status IN ('fix','retry')
          AND (step <> 'classify' OR last_result IS NULL OR last_result NOT IN ('temporary','rejected'))
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Legacy fix/retry without a proven safe outcome';
    END IF;

    IF EXISTS (
        SELECT 1 FROM applications
        WHERE CASE priority_source
            WHEN 'llm' THEN priority IS NULL OR priority_reason IS NOT NULL
            WHEN 'fallback' THEN priority IS NULL OR COALESCE(CHAR_LENGTH(priority_reason), 0) = 0
            ELSE priority_source IS NOT NULL OR priority IS NOT NULL OR priority_reason IS NOT NULL
        END
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Legacy priority values do not match their recorded source';
    END IF;

    CREATE TABLE applications_compact (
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

    -- The NOT NULL status and table checks reject invalid rows in the whole insert before the rename.
    INSERT INTO applications_compact (
        uuid, name, phone, email, comment, created_at, status, priority, priority_reason,
        portal_host, originator_id, lead_id, lease_token, lease_until, temporary_failures, available_at, error_code
    )
    SELECT uuid, name, phone, email, comment, created_at,
           CASE
               WHEN status = 'pending' AND step = 'classify' THEN 'pending'
               WHEN status = 'retry' AND step = 'classify' THEN 'retry'
               WHEN status = 'fix' AND step = 'classify' THEN 'fix'
               WHEN status = 'working' AND step = 'classify' THEN 'preparing'
               WHEN status = 'working' AND step = 'add' THEN 'adding'
               WHEN status = 'working' AND step = 'reconcile' AND reconcile_pending IN (FALSE, TRUE) THEN 'reconciling'
               WHEN status = 'review' AND step = 'reconcile' AND reconcile_pending = TRUE THEN 'reconcile_queued'
               WHEN status = 'review' AND step = 'reconcile' AND reconcile_pending = FALSE THEN 'review'
               WHEN status = 'sent' AND step = 'done' THEN 'sent'
               ELSE NULL
           END,
           priority, priority_reason, portal_host, originator_id, lead_id,
           lease_token, lease_until, temporary_failures, available_at, error_code
    FROM applications;

    RENAME TABLE applications TO applications_pre_compact, applications_compact TO applications;
    DROP TABLE applications_pre_compact;
END//
DELIMITER ;

CALL compact_applications_v2();
DROP PROCEDURE compact_applications_v2;
