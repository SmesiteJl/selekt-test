UPDATE applications
SET reconcile_pending = TRUE, available_at = UTC_TIMESTAMP(6)
WHERE uuid = :uuid AND status = 'review' AND step = 'reconcile' AND reconcile_pending = FALSE
