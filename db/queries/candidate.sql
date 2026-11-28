SELECT uuid, lease_token
FROM applications
WHERE (status IN ('pending', 'retry') AND available_at <= UTC_TIMESTAMP(6))
   OR (status = 'review' AND reconcile_pending = TRUE AND available_at <= UTC_TIMESTAMP(6))
   OR (status = 'working' AND step IN ('classify','reconcile') AND lease_until <= UTC_TIMESTAMP(6))
ORDER BY COALESCE(available_at, lease_until), id LIMIT 1
