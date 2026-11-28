UPDATE applications
SET temporary_failures = IF(status = 'fix', 0, temporary_failures),
    available_at = GREATEST(COALESCE(available_at, UTC_TIMESTAMP(6)), UTC_TIMESTAMP(6)),
    status = 'retry'
WHERE uuid = :uuid AND status IN ('fix','retry') AND step = 'classify'
  AND last_result IN ('temporary','rejected') AND lease_token IS NULL
