<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '0');
ini_set('zend.exception_ignore_args', '1');

if (PHP_SAPI !== 'cli') {
    exit(2);
}
if (getenv('ACCEPTANCE_QA') !== '1' || getenv('DB_NAME') !== 'selekt_acceptance' || getenv('DB_HOST') !== 'db') {
    fwrite(STDERR, "Acceptance requires CLI, ACCEPTANCE_QA=1 and the isolated selekt_acceptance Compose database.\n");
    exit(2);
}

$mode = $argv[1] ?? '';
if ($argc > 2 || ($argc === 2 && $mode !== 'live')) {
    fwrite(STDERR, "Usage: php tests/acceptance.php [live]\n");
    exit(2);
}

require_once __DIR__ . '/../src/Db.php';
require_once __DIR__ . '/../src/Delivery.php';
require_once __DIR__ . '/harness.php';

$database = qaCase('isolated QA database is ready', static function (): QaDatabase {
    $database = new QaDatabase(db());
    $database->guard();
    return $database;
});

if ($mode === 'live') {
    require __DIR__ . '/live.php';
    qaLive($database);
    exit(0);
}

// The deterministic suite never calls either provider and needs no real provider credentials.
foreach ([
    'BITRIX_WEBHOOK_BASE_URL' => 'https://portal.example.test/rest/1/test-token/',
    'BITRIX_PRIORITY_FIELD' => 'UF_CRM_TEST',
    'BITRIX_PRIORITY_LOW_ID' => '101',
    'BITRIX_PRIORITY_NORMAL_ID' => '102',
    'BITRIX_PRIORITY_HIGH_ID' => '103',
    'LLM_BASE_URL' => 'https://openrouter.ai/api/v1',
    'LLM_MODEL' => 'test-model:free',
    'LLM_API_KEY' => 'test-key',
] as $name => $value) {
    putenv("$name=$value");
}

qaCase('validation, concurrent replay, conflict and independent submissions', static function () use ($database): void {
    $invalid = qaSubmission();
    $invalid['email'] = ['not a string'];
    [[$status]] = qaHttp($invalid);
    qaEqual(422, $status, 'server accepted an invalid field');
    qaEqual([], $database->rows($invalid), 'invalid form was saved');
    qaWork(new QaTransport(), false);

    $first = qaSubmission('');
    // Ignore the response as a client that lost the acknowledgement would do.
    qaHttp($first);
    qaEqual('pending', $database->row($first)['status'], 'first submission did not commit before delivery');
    qaAccepted($first);

    $second = array_replace($first, ['uuid' => qaSubmission()['uuid']]);
    qaAccepted(...array_fill(0, 6, $second));
    $pending = $database->row($second);
    qaEqual('pending', $pending['status'], 'simultaneous submissions did not stay pending');
    $changed = array_replace($second, ['comment' => 'Независимое изменение']);
    [[$status]] = qaHttp($changed);
    qaEqual(409, $status, 'same UUID with changed fields was not rejected');
    qaEqual($pending['comment'], $database->row($second)['comment'], 'conflict overwrote the existing row');

    foreach ([$first, $second] as $index => $submission) {
        $id = 1001 + $index;
        $remote = new QaTransport();
        $remote->expect('add', static function (array $payload, string $url) use ($database, $submission, $id): array {
            $row = $database->row($submission);
            qaEqual('normal', $row['priority'], 'empty comment did not default to normal');
            qaCheckAdd($url, $payload, $row, 'normal');
            return qaLead($id);
        });
        qaWork($remote);
        qaSent($database, $submission, $id);
    }
    qaAccepted($first, $second);
    qaWork(new QaTransport(), false);
});

qaCase('LLM success, timeout and malformed output affect only priority', static function () use ($database): void {
    $valid = qaLlm('{"priority":"high"}');
    $cases = [
        [$valid, 'high', false],
        [qaLlm('{"priority":"normal"}'), 'normal', false],
        [qaTimeout(), 'normal', true],
        [qaLlm('{"priority":"high","unexpected":true}'), 'normal', true],
    ];
    $fallbackReasons = [];
    foreach ($cases as $index => [$response, $priority, $fallback]) {
        $submission = qaSubmission();
        qaAccepted($submission);
        $id = 1101 + $index;
        $remote = new QaTransport();
        $remote->expect('llm', static function (array $payload) use ($submission, $response): array {
            $request = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            qaCheck(str_contains($request, $submission['comment']), 'LLM request omitted the comment');
            foreach (['name', 'phone', 'email', 'uuid'] as $field) {
                qaCheck(!str_contains($request, $submission[$field]), 'LLM request received an unrelated application field');
            }
            return $response;
        });
        $reason = null;
        $remote->expect('add', static function (array $payload, string $url) use ($database, $submission, $priority, $fallback, $id, &$reason): array {
            $row = $database->row($submission);
            qaEqual($priority, $row['priority'], 'priority was not persisted before add');
            $reason = $row['priority_reason'];
            if ($fallback) {
                qaCheck(is_string($reason) && $reason !== '', 'fallback reason was not persisted before add');
            } else {
                qaEqual(null, $reason, 'successful classification persisted a fallback reason');
            }
            qaCheckAdd($url, $payload, $row, $priority);
            return qaLead($id);
        });
        qaWork($remote);
        $sent = qaSent($database, $submission, $id);
        qaEqual($reason, $sent['priority_reason'], 'delivery changed the priority reason');
        if ($fallback) {
            $fallbackReasons[] = $reason;
        }
    }
    qaEqual(2, count(array_unique($fallbackReasons)), 'timeout and malformed output lacked distinct reasons');
});

qaCase('missing optional LLM key never calls the model and still delivers', static function () use ($database): void {
    $key = getenv('LLM_API_KEY');
    putenv('LLM_API_KEY=');
    try {
        $submission = qaSubmission();
        qaAccepted($submission);
        $remote = new QaTransport();
        $remote->expect('add', static function (array $payload, string $url) use ($database, $submission): array {
            $row = $database->row($submission);
            qaEqual('llm_config', $row['priority_reason'], 'missing key did not persist the fallback reason');
            qaCheckAdd($url, $payload, $row, 'normal');
            return qaLead(1105);
        });
        qaWork($remote);
        qaSent($database, $submission, 1105);
    } finally {
        putenv('LLM_API_KEY=' . $key);
    }
});

qaCase('a real DNS failure can retry safely without waiting for reconciliation', static function () use ($database): void {
    $webhook = getenv('BITRIX_WEBHOOK_BASE_URL');
    putenv('BITRIX_WEBHOOK_BASE_URL=https://selekt-unresolvable.invalid/rest/1/test-token/');
    try {
        $submission = qaSubmission('');
        qaAccepted($submission);
        $worker = new Delivery(new Applications(db()), new Integrations());
        qaEqual(true, $worker->runOne(), 'worker did not attempt the add');
        $row = $database->row($submission);
        qaEqual('retry', $row['status'], 'failed DNS resolution required reconciliation');
        qaEqual('crm_connect', $row['error_code'], 'DNS failure lost its connection diagnosis');
        qaEqual(1, (int) $row['temporary_failures'], 'DNS failure did not consume one retry');
        qaWork(new QaTransport(), false);

        $database->fixture('make-retry-ready', $submission);
        $remote = new QaTransport();
        $remote->expect('add', static function (array $payload, string $url) use ($database, $submission): array {
            qaCheckAdd($url, $payload, $database->row($submission), 'normal');
            return qaLead(1106);
        });
        qaWork($remote);
        qaSent($database, $submission, 1106);
    } finally {
        putenv('BITRIX_WEBHOOK_BASE_URL=' . $webhook);
    }
});

qaCase('confirmed temporary refusal honors retry timing and ownership', static function () use ($database): void {
    $submission = qaSubmission();
    qaAccepted($submission);
    $actions = new Applications(db());
    $remote = new QaTransport();
    $remote->expect('llm', qaLlm('{"priority":"low"}'));
    $remote->expect('add', qaResponse(503, ['error' => ['code' => 'QUERY_LIMIT_EXCEEDED']], 90));
    qaWork($remote);
    $retry = $database->row($submission);
    qaEqual('retry', $retry['status'], 'known temporary refusal was not retryable');
    qaEqual('crm_rate_limit', $retry['error_code'], 'rate-limit diagnosis was not persisted');
    qaEqual(1, (int) $retry['temporary_failures'], 'temporary refusal counter was not persisted');
    qaCheck((int) $retry['seconds_until_ready'] >= 85, 'Retry-After was not honored');
    qaEqual(true, $actions->requestAction($submission['uuid'], 'retry'), 'already scheduled retry was not acknowledged');
    $scheduled = $database->row($submission);
    qaEqual($retry['available_at'], $scheduled['available_at'], 'repeated retry changed the schedule');
    qaEqual($retry['temporary_failures'], $scheduled['temporary_failures'], 'repeated retry reset the budget');
    qaWork(new QaTransport(), false);
    $database->fixture('make-retry-ready', $submission);

    $remote = new QaTransport();
    $remote->expect('add', static function (array $payload, string $url) use ($database, $submission, $actions, $retry): array {
        qaEqual(false, $actions->requestAction($submission['uuid'], 'retry'), 'operator bypassed an active attempt');
        qaWork(new QaTransport(), false);
        $row = $database->row($submission);
        qaEqual($retry['originator_id'], $row['originator_id'], 'retry changed the saved originator');
        qaEqual($retry['portal_host'], $row['portal_host'], 'retry changed the saved portal');
        qaCheckAdd($url, $payload, $row, 'low');
        return qaResponse(429, ['error' => ['code' => 'BITRIX_REST_V3_EXCEPTION_RATELIMITEXCEPTION']], 60);
    });
    qaWork($remote);
    $blocked = $database->row($submission);
    qaEqual('retry', $blocked['status'], 'documented REST 3.0 block was not retryable');
    qaEqual(2, (int) $blocked['temporary_failures'], 'second refusal did not consume the retry budget');
    qaCheck((int) $blocked['seconds_until_ready'] >= 55, 'REST 3.0 Retry-After was not honored');
    qaWork(new QaTransport(), false);
    $database->fixture('make-retry-ready', $submission);
    $remote = new QaTransport();
    $remote->expect('add', qaLead(1201));
    qaWork($remote);
    qaSent($database, $submission, 1201);
});

qaCase('exhausted retry budget requires operator retry without bypassing the cooldown', static function () use ($database): void {
    $submission = qaSubmission('');
    qaAccepted($submission);
    $refusal = qaResponse(503, ['error' => ['code' => 'QUERY_LIMIT_EXCEEDED']], 90);
    for ($failures = 1; $failures <= 4; $failures++) {
        $remote = new QaTransport();
        $remote->expect('add', $refusal);
        qaWork($remote);
        $row = $database->row($submission);
        qaEqual($failures, (int) $row['temporary_failures'], 'temporary refusal consumed the wrong retry budget');
        qaEqual($failures < 4 ? 'retry' : 'fix', $row['status'], 'retry budget stopped at the wrong attempt');
        if ($failures < 4) {
            $database->fixture('make-retry-ready', $submission);
        }
    }
    qaCheck((int) $row['seconds_until_ready'] >= 85, 'exhaustion lost the provider cooldown');
    qaWork(new QaTransport(), false);
    $actions = new Applications(db());
    qaEqual(true, $actions->requestAction($submission['uuid'], 'retry'), 'operator could not rearm exhausted retries');
    $rearmed = $database->row($submission);
    qaEqual('retry', $rearmed['status'], 'operator did not rearm exhausted retries');
    qaEqual(0, (int) $rearmed['temporary_failures'], 'operator did not reset the exhausted retry budget');
    qaEqual($row['available_at'], $rearmed['available_at'], 'operator retry bypassed the provider cooldown');
    qaWork(new QaTransport(), false);
    $database->fixture('make-retry-ready', $submission);
    $remote = new QaTransport();
    $remote->expect('add', qaLead(1202));
    qaWork($remote);
    qaSent($database, $submission, 1202);
});

qaCase('Retry-After beyond the database date range never enables an early retry', static function () use ($database): void {
    $submission = qaSubmission('');
    qaAccepted($submission);
    $remote = new QaTransport();
    $remote->expect('add', qaResponse(429, ['error' => ['code' => 'OPERATION_TIME_LIMIT']], PHP_INT_MAX));
    qaWork($remote);
    $row = $database->row($submission);
    qaEqual('retry', $row['status'], 'an extreme delay stopped delivery from recording a confirmed refusal');
    qaCheck(str_starts_with($row['available_at'] ?? '', '9999-12-31'), 'extreme delay was not safely bounded');
    qaWork(new QaTransport(), false);
});

qaCase('confirmed permanent refusal requires operator retry', static function () use ($database): void {
    $submission = qaSubmission('');
    qaAccepted($submission);
    $remote = new QaTransport();
    $remote->expect('add', qaResponse(401, ['error' => ['code' => 'INVALID_CREDENTIALS']]));
    qaWork($remote);
    $row = $database->row($submission);
    qaEqual('fix', $row['status'], 'known permanent refusal was not held for a fix');
    qaEqual('crm_access', $row['error_code'], 'permanent refusal lost its access diagnosis');
    qaWork(new QaTransport(), false);
    $actions = new Applications(db());
    qaEqual(true, $actions->requestAction($submission['uuid'], 'retry'), 'operator could not rearm a confirmed refusal');
    $remote = new QaTransport();
    $remote->expect('add', qaLead(1301));
    qaWork($remote);
    qaSent($database, $submission, 1301);
    qaEqual(false, $actions->requestAction($submission['uuid'], 'retry'), 'sent application could be rearmed');
});

qaCase('restart before marker reuses any saved priority', static function () use ($database): void {
    foreach (['claimed', 'prioritized'] as $index => $stage) {
        $submission = qaSubmission();
        qaAccepted($submission);
        $remote = new QaTransport();
        if ($stage === 'prioritized') {
            $remote->expect('llm', qaLlm('{"priority":"high"}'));
        }
        qaCrash($remote, $stage, $submission);
        $row = $database->row($submission);
        qaEqual('preparing', $row['status'], 'interruption reached the add marker too early');
        qaEqual($stage === 'claimed' ? null : 'high', $row['priority'], 'priority checkpoint was not durable');
        qaWork(new QaTransport(), false);
        $database->fixture('expire-lease', $submission);

        $id = 1401 + $index;
        $remote = new QaTransport();
        if ($stage === 'claimed') {
            $remote->expect('llm', qaLlm('{"priority":"high"}'));
        }
        $remote->expect('add', qaLead($id));
        qaWork($remote);
        qaEqual('high', qaSent($database, $submission, $id)['priority'], 'priority was lost during restart');
    }
});

qaCase('restart after marker only lists; empty result needs manual recheck', static function () use ($database): void {
    $submission = qaSubmission('');
    qaAccepted($submission);
    qaCrash(new QaTransport(), 'marked', $submission);
    qaEqual('adding', $database->row($submission)['status'], 'add marker was not durable');
    $database->fixture('expire-lease', $submission);
    $remote = new QaTransport();
    $remote->expect('list', static function (array $payload, string $url) use ($database, $submission): array {
        $row = $database->row($submission);
        qaCheckList($url, $payload, $row);
        return qaListing($row);
    });
    qaWork($remote);
    qaReview($database, $submission, false);
    qaWork(new QaTransport(), false);
    $operatorPath = '/admin/applications/' . $submission['uuid'];
    qaEqual(303, qaWebStatus('/admin'), 'operator list is not protected');
    qaEqual(303, qaWebStatus($operatorPath), 'operator details are not protected');
    qaEqual(403, qaWebStatus($operatorPath . '/reconcile', true), 'operator action is not protected');
    qaReview($database, $submission, false);
    $actions = new Applications(db());
    qaEqual(false, $actions->requestAction($submission['uuid'], 'retry'), 'unknown add allowed a delivery retry');
    qaEqual(true, $actions->requestAction($submission['uuid'], 'reconcile'), 'operator could not queue a new list');
    $firstRequest = qaReview($database, $submission, true);
    qaEqual(true, $actions->requestAction($submission['uuid'], 'reconcile'), 'repeat of the same operator request was not acknowledged');
    qaEqual($firstRequest['available_at'], qaReview($database, $submission, true)['available_at'],
        'repeat of the same operator request queued the work again');
    $remote = new QaTransport();
    $remote->expect('list', static function (array $payload, string $url) use ($database, $submission): array {
        $row = $database->row($submission);
        qaCheckList($url, $payload, $row);
        return qaListing($row, 1501);
    });
    qaWork($remote);
    qaSent($database, $submission, 1501);
});

qaCase('queued and active reconciliation survive separate restarts', static function () use ($database): void {
    $submission = qaSubmission('');
    qaAccepted($submission);
    $remote = new QaTransport();
    $remote->expect('add', qaTimeout());
    qaCrash($remote, 'review_queued', $submission);
    qaReview($database, $submission, true);
    $remote = new QaTransport();
    $remote->expect('list', static function (array $payload, string $url) use ($database, $submission): array {
        $row = $database->row($submission);
        qaCheckList($url, $payload, $row);
        return qaListing($row, 1601);
    });
    qaCrash($remote, 'list_returned', $submission);
    $row = $database->row($submission);
    qaEqual('reconciling', $row['status'], 'interrupted lookup did not retain its active status');
    qaEqual(null, $row['lead_id'], 'test interrupted after the list result was persisted');
    qaWork(new QaTransport(), false);
    $database->fixture('expire-lease', $submission);
    $actions = new Applications(db());
    qaEqual(false, $actions->finish($row, 'sent', ['id' => 1698]), 'expired owner persisted a result before a new claim');
    $restarted = new QaTransport();
    $restarted->expect('list', static function (array $payload, string $url) use ($actions, $database, $submission, $row): array {
        $current = $database->row($submission);
        qaCheckList($url, $payload, $current);
        qaCheck($current['lease_token'] !== $row['lease_token'], 'replacement reused the expired token');
        qaEqual(false, $actions->finish($row, 'sent', ['id' => 1699]), 'stale owner persisted a result during a new claim');
        return qaListing($row, 1601);
    });
    qaWork($restarted);
    qaSent($database, $submission, 1601);
});

qaCase('empty, ambiguous, incomplete, failed and wrong-portal lookups hold review', static function () use ($database): void {
    $actions = new Applications(db());
    $submission = qaSubmission('');
    qaAccepted($submission);
    $remote = new QaTransport();
    $remote->expect('add', qaResponse(200, ['result' => ['unconfirmed' => true]]));
    qaCrash($remote, 'review_queued', $submission);
    $queued = qaReview($database, $submission, true);
    $incomplete = qaResponse(200, ['result' => [
        'items' => [['id' => 1701, 'originatorId' => $queued['originator_id'], 'originId' => $queued['uuid']]],
        'next' => 2,
    ]]);
    $cases = [qaListing($queued), qaListing($queued, 1701, 1702), $incomplete, qaResponse(500), null];
    $reasons = [];
    foreach ($cases as $index => $response) {
        if ($index !== 0) {
            qaEqual(true, $actions->requestAction($submission['uuid'], 'reconcile'), 'could not recheck a reviewed application');
        }
        $remote = new QaTransport();
        if ($response === null) {
            $portal = setting('BITRIX_WEBHOOK_BASE_URL');
            putenv('BITRIX_WEBHOOK_BASE_URL=https://changed.example.test/rest/1/test-token/');
            try {
                qaWork($remote);
            } finally {
                putenv('BITRIX_WEBHOOK_BASE_URL=' . $portal);
            }
        } else {
            $remote->expect('list', $response);
            qaWork($remote);
        }
        $reasons[] = qaReview($database, $submission, false)['error_code'];
        qaEqual(false, $actions->requestAction($submission['uuid'], 'retry'), 'failed lookup made add retryable');
        qaWork(new QaTransport(), false);
    }
    qaEqual(count($cases), count(array_unique($reasons)), 'lookup failures lacked distinct reasons');
});

qaCase('late add result cannot overwrite a newer reconciliation', static function () use ($database): void {
    $submission = qaSubmission('');
    qaAccepted($submission);
    $remote = new QaTransport();
    $remote->expect('add', qaLead(1801));
    $fenced = false;
    $worker = qaWorker($remote, static function (string $stage) use ($database, $submission, &$fenced): void {
        if ($stage !== 'add_returned') {
            return;
        }
        $database->fixture('expire-lease', $submission);
        $replacement = new QaTransport();
        $replacement->expect('list', qaListing($database->row($submission), 1802));
        qaWork($replacement);
        qaSent($database, $submission, 1802);
        $fenced = true;
    });
    $worker->runOne();
    $remote->done();
    qaCheck($fenced, 'test did not interleave the reconciliation with a stale result');
    qaSent($database, $submission, 1802);
});

qaCase('listing continues strictly after a UUID when timestamps tie', static function (): void {
    $pdo = db();
    $applications = new Applications($pdo);
    $uuids = array_column([qaSubmission(), qaSubmission(), qaSubmission(), qaSubmission()], 'uuid');
    rsort($uuids, SORT_STRING);
    $older = array_shift($uuids); // Its UUID alone would sort before all three newer rows.
    $ordered = [...$uuids, $older];
    $data = qaSubmission('');
    $insert = $pdo->prepare('INSERT INTO applications (uuid, name, phone, email, comment, created_at)
        VALUES (:uuid, :name, :phone, :email, :comment, :created_at)');
    $pdo->beginTransaction();
    try {
        foreach ($ordered as $uuid) {
            $insert->execute(array_replace($data, [
                'uuid' => $uuid,
                'created_at' => $uuid === $older ? '2099-01-01 00:00:00' : '2099-01-02 00:00:00',
            ]));
        }
        $first = array_column($applications->listing(null), 'uuid');
        qaEqual($ordered, array_slice($first, 0, 4), 'listing did not sort by descending timestamp and UUID');
        $next = array_column($applications->listing($uuids[1]), 'uuid');
        qaEqual([$uuids[2], $older], array_slice($next, 0, 2), 'cursor skipped or repeated rows at the same timestamp');
        qaEqual($first, array_column($applications->listing(qaSubmission()['uuid']), 'uuid'), 'missing cursor did not start at the first page');
    } finally {
        $pdo->rollBack();
    }
});
