SELECT id, uuid, name, created_at, status, step, priority, priority_source, priority_reason, lead_id,
       portal_host, attempt_count, last_attempt_at, last_result, available_at, error_code, error_http,
       reconcile_pending, lease_until
FROM applications WHERE id < :before ORDER BY id DESC LIMIT 51
