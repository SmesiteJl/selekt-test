SELECT app.uuid, app.name, app.created_at, app.status, app.priority, app.priority_reason,
       app.lead_id, app.portal_host, app.available_at, app.error_code
FROM applications AS app
LEFT JOIN applications AS anchor ON anchor.uuid = :before
WHERE anchor.uuid IS NULL
   OR app.created_at < anchor.created_at
   OR (app.created_at = anchor.created_at AND app.uuid < anchor.uuid)
ORDER BY app.created_at DESC, app.uuid DESC
LIMIT 51
