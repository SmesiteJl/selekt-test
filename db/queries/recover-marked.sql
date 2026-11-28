UPDATE applications
SET status = 'review', step = 'reconcile', reconcile_pending = TRUE,
    lease_token = NULL, lease_until = NULL, available_at = UTC_TIMESTAMP(6),
    last_result = 'expired', error_code = 'lease_expired', error_http = NULL
WHERE status = 'working' AND step = 'add' AND lease_until <= UTC_TIMESTAMP(6)
