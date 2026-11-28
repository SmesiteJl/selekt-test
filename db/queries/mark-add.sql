UPDATE applications
SET step = 'add', portal_host = COALESCE(portal_host, :portal_host),
    originator_id = COALESCE(originator_id, :originator_id), origin_id = COALESCE(origin_id, uuid),
    lease_until = UTC_TIMESTAMP(6) + INTERVAL 45 SECOND, error_code = NULL, error_http = NULL
WHERE uuid = :uuid AND lease_token = :token AND lease_until > UTC_TIMESTAMP(6)
  AND status = 'working' AND step = 'classify' AND priority IS NOT NULL
  AND (portal_host IS NULL OR portal_host = :current_host)
