UPDATE applications
SET status = 'working', lease_token = :token, lease_until = UTC_TIMESTAMP(6) + INTERVAL 45 SECOND,
    attempt_count = attempt_count + 1, last_attempt_at = UTC_TIMESTAMP(6),
    last_result = 'running', available_at = NULL
WHERE uuid = :uuid AND lease_token <=> :previous_token
  AND ((status IN ('pending', 'retry') AND available_at <= UTC_TIMESTAMP(6))
       OR (status = 'review' AND reconcile_pending = TRUE AND available_at <= UTC_TIMESTAMP(6))
       OR (status = 'working' AND step IN ('classify','reconcile') AND lease_until <= UTC_TIMESTAMP(6)))
