UPDATE applications
SET status = :status, step = :next_step, lead_id = :lead_id,
    lease_token = NULL, lease_until = NULL, last_result = :result,
    error_code = :error_code, error_http = :error_http, reconcile_pending = :reconcile_pending,
    available_at = TIMESTAMPADD(SECOND, :delay, UTC_TIMESTAMP(6)),
    temporary_failures = temporary_failures + :temporary_increment
WHERE uuid = :uuid AND lease_token = :token AND lease_until > UTC_TIMESTAMP(6)
  AND status = 'working' AND step = :current_step
