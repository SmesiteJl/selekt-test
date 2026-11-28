<?php
declare(strict_types=1);

require_once __DIR__ . '/Applications.php';
require_once __DIR__ . '/Integrations.php';

final class Delivery
{
    private const RETRY_DELAYS = [10, 30, 120];

    public function __construct(
        private readonly Applications $applications,
        private readonly Integrations $integrations,
        private readonly ?Closure $checkpoint = null,
    ) {}

    public function runOne(): bool
    {
        $row = $this->applications->claim();
        if ($row === null) {
            return false;
        }
        $this->observe('claimed', $row);
        if ($row['step'] === 'reconcile') {
            $outcome = $this->integrations->reconcile($row);
            $this->observe('list_returned', $row);
            $this->observe('before_result', $row);
            if ($outcome['kind'] === 'sent') {
                $this->applications->finish($row, 'sent', 'done', 'found', $outcome);
            } else {
                $this->applications->finish($row, 'review', 'reconcile', 'not_found', $outcome);
            }
            return true;
        }

        if ($row['portal_host'] !== null && $row['portal_host'] !== $this->integrations->portalHost) {
            $this->applications->finish($row, 'fix', 'classify', 'rejected', ['code' => 'portal_changed']);
            return true;
        }
        if ($row['priority'] === null) {
            $priority = $this->integrations->classify($row['comment']);
            if (!$this->applications->savePriority($row, $priority)) {
                return true;
            }
            $row['priority'] = $priority['priority'];
            $this->observe('prioritized', $row);
        }
        if (!$this->applications->markAdd($row, $this->integrations->portalHost)) {
            return true;
        }
        $row['step'] = 'add';
        $row['portal_host'] ??= $this->integrations->portalHost;
        $row['originator_id'] ??= Applications::ORIGINATOR;
        $row['origin_id'] ??= $row['uuid'];
        $this->observe('marked', $row);

        // Once marked, all failures other than a proven refusal lead to read-only reconciliation.
        $outcome = $this->integrations->add($row);
        $this->observe('add_returned', $row);
        $this->observe('before_result', $row);
        switch ($outcome['kind']) {
            case 'sent':
                $this->applications->finish($row, 'sent', 'done', 'sent', $outcome);
                break;
            case 'rejected':
                $this->applications->finish($row, 'fix', 'classify', 'rejected', $outcome);
                break;
            case 'temporary':
                $delay = self::RETRY_DELAYS[$row['temporary_failures']] ?? null;
                $retryAfter = $outcome['retryAfter'] ?? 0;
                if ($delay !== null || $retryAfter > 0) {
                    $outcome['delay'] = max($delay ?? 0, $retryAfter);
                }
                $this->applications->finish($row, $delay === null ? 'fix' : 'retry', 'classify', 'temporary', $outcome);
                break;
            default:
                $outcome['delay'] = 0;
                $outcome['reconcile'] = true;
                if ($this->applications->finish($row, 'review', 'reconcile', 'unknown', $outcome)) {
                    $this->observe('review_queued', $row);
                }
        }
        return true;
    }

    private function observe(string $stage, array $row): void
    {
        if ($this->checkpoint !== null) {
            ($this->checkpoint)($stage, $row);
        }
    }
}
