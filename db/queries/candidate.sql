SELECT uuid, lease_token
FROM applications
WHERE (status IN ('pending','retry','reconcile_queued') AND available_at <= UTC_TIMESTAMP(6))
   OR (status IN ('preparing','reconciling') AND lease_until <= UTC_TIMESTAMP(6))
ORDER BY COALESCE(lease_until, available_at), created_at, uuid
LIMIT 1
