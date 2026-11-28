UPDATE applications
SET priority = :priority, priority_reason = :reason
WHERE uuid = :uuid AND lease_token = :token AND lease_until > UTC_TIMESTAMP(6)
  AND status = 'preparing' AND priority IS NULL
