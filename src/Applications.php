<?php
declare(strict_types=1);

require_once __DIR__ . '/Db.php';

final class Applications
{
    public const ORIGINATOR = 'selekt-website';

    public function __construct(private readonly PDO $pdo) {}

    private function query(string $name, array $parameters = []): PDOStatement
    {
        static $sql = [];
        $sql[$name] ??= file_get_contents(__DIR__ . '/../db/queries/' . $name . '.sql');
        $stmt = $this->pdo->prepare($sql[$name]);
        $stmt->execute($parameters);
        return $stmt;
    }

    public function accept(array $data): bool
    {
        try {
            // One autocommitted INSERT. No worker can see the row before commit.
            $this->query('insert', $data);
            return true;
        } catch (PDOException $failedInsert) {
            // Includes a duplicate UUID and a potentially lost acknowledgement of commit.
            try {
                $confirmed = (new self(db()))->find($data['uuid']);
            } catch (PDOException) {
                throw $failedInsert;
            }
            if ($confirmed === null) {
                throw $failedInsert;
            }
            return $confirmed['name'] === $data['name']
                && $confirmed['phone'] === $data['phone']
                && $confirmed['email'] === $data['email']
                && $confirmed['comment'] === $data['comment'];
        }
    }

    public function listing(?int $before): array
    {
        return $this->query('listing', ['before' => $before ?? PHP_INT_MAX])->fetchAll(PDO::FETCH_ASSOC);
    }

    public function find(string $uuid): ?array
    {
        return $this->query('find', ['uuid' => $uuid])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function requestAction(string $uuid, string $action): bool
    {
        $query = match ($action) {
            'retry' => 'request-retry', 'reconcile' => 'request-reconcile', default => null,
        };
        if ($query === null) {
            return false;
        }
        if ($this->query($query, ['uuid' => $uuid])->rowCount() === 1) {
            return true;
        }
        $row = $this->find($uuid);
        return $action === 'reconcile'
            ? $row !== null && $row['status'] === 'review' && (bool) $row['reconcile_pending']
            : $row !== null && $row['status'] === 'retry';
    }

    public function claim(): ?array
    {
        $this->query('recover-marked');
        $candidate = $this->query('candidate')->fetch(PDO::FETCH_ASSOC);
        if (!$candidate) {
            return null;
        }
        $token = bin2hex(random_bytes(16));
        if ($this->query('claim', ['uuid' => $candidate['uuid'], 'token' => $token,
            'previous_token' => $candidate['lease_token']])->rowCount() !== 1) {
            return null;
        }
        $row = $this->find($candidate['uuid']);
        return $row !== null && $row['lease_token'] === $token ? $row : null;
    }

    public function savePriority(array $row, array $priority): bool
    {
        return $this->query('priority', $priority + $this->owner($row))->rowCount() === 1;
    }

    public function markAdd(array $row, string $host): bool
    {
        return $this->query('mark-add', $this->owner($row) + [
            'portal_host' => $host, 'current_host' => $host, 'originator_id' => self::ORIGINATOR,
        ])->rowCount() === 1;
    }

    public function finish(array $row, string $status, string $step, string $result, array $details = []): bool
    {
        return $this->query('finish', $this->owner($row) + [
            'current_step' => $row['step'], 'status' => $status, 'next_step' => $step,
            'lead_id' => $details['id'] ?? null, 'result' => $result,
            'error_code' => $details['code'] ?? null, 'error_http' => $details['http'] ?? null,
            'reconcile_pending' => !empty($details['reconcile']) ? 1 : 0,
            'delay' => $details['delay'] ?? null, 'temporary_increment' => $result === 'temporary' ? 1 : 0,
        ])->rowCount() === 1;
    }

    private function owner(array $row): array
    {
        return ['uuid' => $row['uuid'], 'token' => $row['lease_token']];
    }
}
