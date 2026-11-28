UPDATE applications
SET status = 'reconcile_queued', lease_token = NULL, lease_until = NULL,
    available_at = UTC_TIMESTAMP(6), error_code = 'lease_expired'
WHERE status = 'adding' AND lease_until <= UTC_TIMESTAMP(6)
