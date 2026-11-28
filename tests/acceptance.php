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
        $remote->expect('add', static function (array $payload) use ($database, $submission, $id): array {
            $row = $database->row($submission);
            qaEqual('add', $row['step'], 'add reached the network before its durable marker');
            qaEqual('normal', $row['priority'], 'empty comment did not default to normal');
            qaCheckAdd($payload, $row, 'normal');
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
        [$valid, 'high', 'llm'],
        [qaLlm('{"priority":"normal"}'), 'normal', 'llm'],
        [qaTimeout(), 'normal', 'fallback'],
        [qaLlm('{"priority":"high","unexpected":true}'), 'normal', 'fallback'],
    ];
    $fallbackReasons = [];
    foreach ($cases as $index => [$response, $priority, $source]) {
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
        $remote->expect('add', static function (array $payload) use ($database, $submission, $priority, $source, $id): array {
            $row = $database->row($submission);
            qaEqual($priority, $row['priority'], 'priority was not persisted before add');
            qaEqual($source, $row['priority_source'], 'incorrect priority source');
            qaCheckAdd($payload, $row, $priority);
            return qaLead($id);
        });
        qaWork($remote);
        $sent = qaSent($database, $submission, $id);
        if ($source === 'fallback') {
            qaCheck(is_string($sent['priority_reason']) && $sent['priority_reason'] !== '', 'fallback reason was not persisted');
            $fallbackReasons[] = $sent['priority_reason'];
        }
    }
    qaEqual(2, count(array_unique($fallbackReasons)), 'timeout and malformed output lacked distinct reasons');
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
    qaEqual('temporary', $retry['last_result'], 'temporary diagnosis was not persisted');
    qaEqual(1, (int) $retry['temporary_failures'], 'temporary refusal counter was not persisted');
    qaCheck((int) $retry['seconds_until_ready'] >= 85, 'Retry-After was not honored');
    $actions->requestAction($submission['uuid'], 'retry');
    qaWork(new QaTransport(), false);
    $database->fixture('make-retry-ready', $submission);

    $remote = new QaTransport();
    $remote->expect('add', static function (array $payload) use ($database, $submission, $actions, $retry): array {
        qaEqual(false, $actions->requestAction($submission['uuid'], 'retry'), 'operator bypassed an active attempt');
        qaWork(new QaTransport(), false);
        $row = $database->row($submission);
        qaEqual($retry['originator_id'], $row['originator_id'], 'retry changed the saved originator');
        qaEqual($retry['origin_id'], $row['origin_id'], 'retry changed the saved origin ID');
        qaEqual($retry['portal_host'], $row['portal_host'], 'retry changed the saved portal');
        qaCheckAdd($payload, $row, 'low');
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

qaCase('confirmed permanent refusal requires operator retry', static function () use ($database): void {
    $submission = qaSubmission('');
    qaAccepted($submission);
    $remote = new QaTransport();
    $remote->expect('add', qaResponse(401, ['error' => ['code' => 'INVALID_CREDENTIALS']]));
    qaWork($remote);
    $row = $database->row($submission);
    qaEqual('fix', $row['status'], 'known permanent refusal was not held for a fix');
    qaEqual('rejected', $row['last_result'], 'permanent diagnosis was not persisted');
    qaEqual(401, (int) $row['error_http'], 'permanent refusal lost its safe HTTP status');
    qaWork(new QaTransport(), false);
    $actions = new Applications(db());
    qaEqual(true, $actions->requestAction($submission['uuid'], 'retry'), 'operator could not rearm a confirmed refusal');
    $remote = new QaTransport();
    $remote->expect('add', qaLead(1301));
    qaWork($remote);
    qaSent($database, $submission, 1301);
    qaEqual(false, $actions->requestAction($submission['uuid'], 'retry'), 'sent application could be rearmed');
});

qaCase('restart before marker resumes from the last saved step', static function () use ($database): void {
    foreach (['claimed', 'prioritized'] as $index => $stage) {
        $submission = qaSubmission();
        qaAccepted($submission);
        $remote = new QaTransport();
        if ($stage === 'prioritized') {
            $remote->expect('llm', qaLlm('{"priority":"high"}'));
        }
        qaCrash($remote, $stage, $submission);
        $row = $database->row($submission);
        qaEqual('classify', $row['step'], 'interruption reached the add marker too early');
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
    qaEqual('add', $database->row($submission)['step'], 'add marker was not durable');
    $database->fixture('expire-lease', $submission);
    $remote = new QaTransport();
    $remote->expect('list', static function (array $payload) use ($database, $submission): array {
        $row = $database->row($submission);
        qaCheckList($payload, $row);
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
    $remote->expect('list', static function (array $payload) use ($database, $submission): array {
        $row = $database->row($submission);
        qaCheckList($payload, $row);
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
    $remote->expect('list', static function (array $payload) use ($database, $submission): array {
        $row = $database->row($submission);
        qaCheckList($payload, $row);
        return qaListing($row, 1601);
    });
    qaCrash($remote, 'list_returned', $submission);
    $row = $database->row($submission);
    qaEqual('working', $row['status'], 'active reconciliation was not held by a lease');
    qaEqual('reconcile', $row['step'], 'active reconciliation lost its work type');
    qaEqual(null, $row['lead_id'], 'test interrupted after the list result was persisted');
    qaWork(new QaTransport(), false);
    $database->fixture('expire-lease', $submission);
    $restarted = new QaTransport();
    $restarted->expect('list', qaListing($row, 1601));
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
        'items' => [['id' => 1701, 'originatorId' => $queued['originator_id'], 'originId' => $queued['origin_id']]],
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
        if ($stage !== 'before_result') {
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
