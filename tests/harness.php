<?php
declare(strict_types=1);

final class QaFailure extends RuntimeException {}
final class QaRestart extends RuntimeException {}

function qaCheck(bool $condition, string $label): void
{
    if (!$condition) {
        throw new QaFailure($label);
    }
}

function qaEqual(mixed $expected, mixed $actual, string $label): void
{
    qaCheck($expected === $actual, $label);
}

function qaCase(string $label, Closure $test): mixed
{
    try {
        $result = $test();
        fwrite(STDOUT, "PASS $label\n");
        return $result;
    } catch (Throwable $error) {
        // Never print provider/driver errors, exception arguments, URLs, or payloads.
        $reason = $error instanceof QaFailure ? $error->getMessage() : 'unexpected exception';
        $where = basename($error->getFile()) . ':' . $error->getLine();
        fwrite(STDERR, "FAIL $label ($where): $reason\n");
        exit(1);
    }
}

function qaSubmission(string $comment = 'Синтетический комментарий для проверки'): array
{
    $hex = bin2hex(random_bytes(16));
    $uuid = substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-4' . substr($hex, 13, 3)
        . '-8' . substr($hex, 17, 3) . '-' . substr($hex, 20, 12);
    return [
        'uuid' => $uuid,
        'name' => 'Тестовый Лид',
        'phone' => '+12025550123',
        'email' => 'selekt-qa@example.invalid',
        'comment' => $comment,
    ];
}

function qaHttp(array ...$requests): array
{
    // A shared event loop submits all requests before waiting for any response.
    $multi = curl_multi_init();
    $handles = [];
    try {
        foreach ($requests as $payload) {
            $handle = curl_init('http://web/applications');
            curl_setopt_array($handle, [
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 8,
            ]);
            qaEqual(CURLM_OK, curl_multi_add_handle($multi, $handle), 'could not queue web request');
            $handles[] = $handle;
        }
        do {
            $result = curl_multi_exec($multi, $running);
            qaEqual(CURLM_OK, $result, 'web request loop failed');
            if ($running && curl_multi_select($multi, 0.2) === -1) {
                usleep(1_000);
            }
        } while ($running);
        return array_map(static function (CurlHandle $handle): array {
            qaEqual(CURLE_OK, curl_errno($handle), 'web transport failed');
            return [
                curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
                json_decode(curl_multi_getcontent($handle), true, 32, JSON_THROW_ON_ERROR),
            ];
        }, $handles);
    } finally {
        foreach ($handles as $handle) {
            curl_multi_remove_handle($multi, $handle);
        }
    }
}

function qaWebStatus(string $path, bool $post = false): int
{
    $handle = curl_init('http://web' . $path);
    curl_setopt_array($handle, [
        CURLOPT_POST => $post,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 8,
    ]);
    if ($post) {
        curl_setopt($handle, CURLOPT_POSTFIELDS, '');
    }
    qaCheck(curl_exec($handle) !== false, 'operator route transport failed');
    return curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
}

function qaAccepted(array ...$requests): void
{
    foreach (qaHttp(...$requests) as [$status, $body]) {
        qaEqual(200, $status, 'web did not accept submission');
        qaEqual(true, $body['accepted'] ?? null, 'acceptance was not confirmed');
    }
}

function qaResponse(int $status, array $body = [], ?int $retryAfter = null, ?string $error = null): array
{
    return [
        'status' => $status,
        'body' => $status === 0 ? '' : json_encode($body, JSON_THROW_ON_ERROR),
        'retryAfter' => $retryAfter,
        'error' => $error,
    ];
}

function qaLlm(string $content): array
{
    return qaResponse(200, ['choices' => [['message' => ['content' => $content]]]]);
}

function qaTimeout(): array
{
    return qaResponse(0, error: 'timeout');
}

function qaLead(int $id): array
{
    return qaResponse(200, ['result' => ['id' => $id]]);
}

function qaListing(array $row, int ...$ids): array
{
    return qaResponse(200, ['result' => ['items' => array_map(static fn(int $id): array => [
        'id' => $id, 'originatorId' => $row['originator_id'], 'originId' => $row['uuid'],
    ], $ids)]]);
}

function qaMethod(string $url): string
{
    $path = parse_url($url, PHP_URL_PATH);
    return match (basename(is_string($path) ? $path : '')) {
        'completions' => 'llm',
        'crm.lead.add' => 'add',
        'crm.lead.list' => 'list',
        default => throw new QaFailure('unexpected remote endpoint'),
    };
}

function qaCheckAdd(string $url, array $payload, array $row, string $priority): void
{
    qaEqual('adding', $row['status'], 'add reached the network before its durable marker');
    qaCheck(is_string($row['portal_host']) && $row['portal_host'] !== '', 'add portal was not saved');
    qaEqual($row['portal_host'], parse_url($url, PHP_URL_HOST), 'add did not use the saved portal');
    $fields = $payload['fields'] ?? [];
    qaEqual($row['name'], $fields['name'] ?? null, 'add omitted the original name');
    qaEqual($row['comment'], $fields['comments'] ?? null, 'add changed the original comment');
    qaEqual($row['phone'], $fields['phone'][0]['value'] ?? null, 'add omitted the original phone');
    qaEqual($row['email'], $fields['email'][0]['value'] ?? null, 'add omitted the original email');
    qaEqual($row['uuid'], $fields['originId'] ?? null, 'add omitted the application UUID');
    qaCheck(is_string($row['originator_id']) && $row['originator_id'] !== '', 'originator was not saved');
    qaEqual($row['originator_id'], $fields['originatorId'] ?? null, 'add omitted the saved originator');
    $priorityField = setting('BITRIX_PRIORITY_FIELD');
    $priorityId = setting('BITRIX_PRIORITY_' . strtoupper($priority) . '_ID');
    qaEqual($priorityId, (string) ($fields[$priorityField] ?? ''), 'add did not use the configured priority enum');
}

function qaCheckList(string $url, array $payload, array $row): void
{
    qaEqual('reconciling', $row['status'], 'list reached the network without an active reconciliation');
    qaCheck(is_string($row['portal_host']) && $row['portal_host'] !== '', 'saved list portal is missing');
    qaEqual($row['portal_host'], parse_url($url, PHP_URL_HOST), 'list did not use the saved portal');
    qaCheck(is_string($row['originator_id']) && $row['originator_id'] !== '', 'saved originator is missing');
    qaEqual([
        ['originatorId', '=', $row['originator_id']],
        ['originId', '=', $row['uuid']],
    ], $payload['filter'] ?? null, 'list must filter by both saved identifiers only');
}

final class QaTransport
{
    /** @var list<array{string, array|Closure}> */
    private array $expected = [];
    private int $offset = 0;

    public function expect(string $method, array|Closure $response): void
    {
        $this->expected[] = [$method, $response];
    }

    public function __invoke(string $url, array $payload, array $headers, int $timeout): array
    {
        qaCheck($timeout > 0, 'remote call has no finite timeout');
        $call = $this->expected[$this->offset++] ?? null;
        qaCheck($call !== null, 'unexpected remote call (possibly a second add)');
        [$method, $response] = $call;
        qaEqual($method, qaMethod($url), 'remote operation ran in an unsafe order');
        return $response instanceof Closure ? $response($payload, $url) : $response;
    }

    public function done(): void
    {
        qaEqual(count($this->expected), $this->offset, 'expected remote operations did not finish');
    }
}

final class QaDatabase
{
    public function __construct(private PDO $pdo) {}

    public function guard(): void
    {
        qaEqual('selekt_acceptance', $this->pdo->query('SELECT DATABASE()')->fetchColumn(), 'not the disposable QA database');
        qaEqual(1, (int) $this->pdo->query("SELECT GET_LOCK('selekt_acceptance_cli', 0)")->fetchColumn(), 'another acceptance run is active');
        qaEqual(0, (int) $this->pdo->query("SELECT COUNT(*) FROM applications
            WHERE status IN ('pending','preparing','adding','retry','reconcile_queued','reconciling')")->fetchColumn(),
            'QA database contains unfinished work; use a fresh disposable Compose volume');
    }

    public function rows(array $submission): array
    {
        $statement = $this->pdo->prepare('SELECT applications.*,
            TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(6), available_at) AS seconds_until_ready
            FROM applications WHERE uuid = :uuid');
        $statement->execute(['uuid' => $submission['uuid']]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function row(array $submission): array
    {
        $rows = $this->rows($submission);
        qaEqual(1, count($rows), 'expected exactly one saved application');
        return $rows[0];
    }

    public function fixture(string $file, array $submission): void
    {
        $statement = $this->pdo->prepare(file_get_contents(__DIR__ . '/fixtures/' . $file . '.sql'));
        $statement->execute(['uuid' => $submission['uuid']]);
        qaEqual(1, $statement->rowCount(), 'expected exactly one row changed by the clock fixture');
    }
}

function qaWorker(Closure|QaTransport $post, ?Closure $checkpoint = null): Delivery
{
    return new Delivery(new Applications(db()), $post instanceof Closure ? new Integrations($post) : new Integrations($post(...)), $checkpoint);
}

function qaWork(QaTransport $post, bool $expectedWork = true): void
{
    qaEqual($expectedWork, qaWorker($post)->runOne(), 'worker handled an unexpected amount of work');
    $post->done();
}

function qaCrash(Closure|QaTransport $post, string $stage, array $submission): void
{
    try {
        qaWorker($post, static function (string $checkpoint, array $row) use ($stage, $submission): void {
            qaEqual($submission['uuid'], $row['uuid'] ?? null, 'checkpoint belongs to a different application');
            if ($checkpoint === $stage) {
                throw new QaRestart();
            }
        })->runOne();
        throw new QaFailure('simulated interruption did not escape the worker');
    } catch (QaRestart) {
        // Do not reuse that Delivery instance or its database connection after the interruption.
    }
    if ($post instanceof QaTransport) {
        $post->done();
    }
}

function qaSent(QaDatabase $db, array $submission, int $id): array
{
    $row = $db->row($submission);
    qaEqual('sent', $row['status'], 'application was not sent');
    qaEqual($id, (int) $row['lead_id'], 'incorrect CRM lead ID persisted');
    qaEqual(null, $row['lease_token'], 'completed work still holds a lease');
    qaEqual(null, $row['lease_until'], 'completed work still has a lease deadline');
    return $row;
}

function qaReview(QaDatabase $db, array $submission, bool $queued): array
{
    $row = $db->row($submission);
    qaEqual($queued ? 'reconcile_queued' : 'review', $row['status'], 'reconciliation job has the wrong durable state');
    qaEqual(null, $row['lead_id'], 'ambiguous result was treated as an identified lead');
    qaEqual(null, $row['lease_token'], 'inactive reconciliation still holds a lease');
    qaCheck(is_string($row['error_code']) && $row['error_code'] !== '', 'review did not retain a diagnostic code');
    return $row;
}
