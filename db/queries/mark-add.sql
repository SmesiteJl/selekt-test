UPDATE applications
SET status = 'adding', portal_host = COALESCE(portal_host, :portal_host),
    originator_id = COALESCE(originator_id, :originator_id),
    lease_until = UTC_TIMESTAMP(6) + INTERVAL 45 SECOND, error_code = NULL
WHERE uuid = :uuid AND lease_token = :token AND lease_until > UTC_TIMESTAMP(6)
  AND status = 'preparing' AND priority IS NOT NULL
  AND (portal_host IS NULL OR portal_host = :current_host)
