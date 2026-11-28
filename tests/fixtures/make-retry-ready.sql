UPDATE applications
SET available_at = UTC_TIMESTAMP(6) - INTERVAL 1 SECOND
WHERE uuid = :uuid AND status = 'retry' AND lease_token IS NULL
