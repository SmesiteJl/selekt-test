UPDATE applications
SET status = :status, lead_id = :lead_id,
    lease_token = NULL, lease_until = NULL, error_code = :error_code,
    available_at = TIMESTAMPADD(
        SECOND,
        LEAST(CAST(:delay AS SIGNED), TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(6), '9999-12-31 23:59:59.999999')),
        UTC_TIMESTAMP(6)
    ),
    temporary_failures = temporary_failures + :temporary_increment
WHERE uuid = :uuid AND lease_token = :token AND lease_until > UTC_TIMESTAMP(6)
  AND status = :current_status
