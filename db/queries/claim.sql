UPDATE applications
SET status = CASE WHEN status IN ('reconcile_queued','reconciling') THEN 'reconciling' ELSE 'preparing' END,
    lease_token = :token, lease_until = UTC_TIMESTAMP(6) + INTERVAL 45 SECOND, available_at = NULL
WHERE uuid = :uuid AND lease_token <=> :previous_token
  AND ((status IN ('pending','retry','reconcile_queued') AND available_at <= UTC_TIMESTAMP(6))
       OR (status IN ('preparing','reconciling') AND lease_until <= UTC_TIMESTAMP(6)))
