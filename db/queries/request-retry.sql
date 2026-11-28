UPDATE applications
SET temporary_failures = 0,
    available_at = GREATEST(COALESCE(available_at, UTC_TIMESTAMP(6)), UTC_TIMESTAMP(6)),
    status = 'retry'
WHERE uuid = :uuid AND status = 'fix' AND lease_token IS NULL
