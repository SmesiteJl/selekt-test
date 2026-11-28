UPDATE applications
SET lease_until = UTC_TIMESTAMP(6) - INTERVAL 1 SECOND
WHERE uuid = :uuid AND status IN ('preparing', 'adding', 'reconciling') AND lease_until > UTC_TIMESTAMP(6)
