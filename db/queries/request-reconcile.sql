UPDATE applications
SET status = 'reconcile_queued', available_at = UTC_TIMESTAMP(6)
WHERE uuid = :uuid AND status = 'review'
