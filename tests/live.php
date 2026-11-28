<?php
declare(strict_types=1);

const QA_LIVE_CHECKPOINT_EXIT = 71;

function qaLiveAddChild(string $stage, string $uuid): never
{
    require_once __DIR__ . '/harness.php';
    qaCheck(getenv('ACCEPTANCE_QA') === '1' && getenv('DB_NAME') === 'selekt_acceptance' && getenv('DB_HOST') === 'db',
        'live child requires the isolated QA database');
    qaCheck(in_array($stage, ['review_queued', 'add_returned'], true), 'unexpected live checkpoint');
    require_once __DIR__ . '/../src/Delivery.php';
    $database = new QaDatabase(db());
    $submission = array_replace(qaSubmission(''), ['uuid' => $uuid]);
    $accepted = $database->row($submission);
    qaEqual('pending', $accepted['status'], 'live add requires a fresh application');
    foreach ($submission as $field => $value) {
        qaEqual($value, $accepted[$field], 'refusing live add for a non-synthetic application');
    }

    $id = null;
    $post = static function (string $url, array $payload, array $headers, int $timeout) use (
        $database, $submission, $stage, &$id,
    ): array {
        qaEqual('add', qaMethod($url), 'live add process must not call another remote operation');
        qaEqual(null, $id, 'refusing a second real add');
        $row = $database->row($submission);
        qaEqual('add', $row['step'], 'refusing live add without a durable marker');
        qaEqual($row['portal_host'], parse_url($url, PHP_URL_HOST), 'live add selected a different portal');
        qaCheckAdd($payload, $row, 'normal');
        $response = Integrations::postJson($url, $payload, $headers, $timeout);
        qaCheck($response['status'] === 200 && $response['error'] === null, 'live add did not return a confirmed success');
        $body = json_decode($response['body'], true, 32, JSON_THROW_ON_ERROR);
        $id = $body['result']['id'] ?? null;
        qaCheck(is_int($id) && $id > 0 && !array_key_exists('error', $body), 'live add did not return a valid lead ID');
        // Replace only a confirmed real success; the CRM has already created the lead.
        return $stage === 'review_queued' ? qaTimeout() : $response;
    };
    qaWorker($post, static function (string $checkpoint, array $row) use ($submission, $stage, &$id): void {
        qaEqual($submission['uuid'], $row['uuid'], 'live checkpoint belongs to a different application');
        if ($checkpoint === $stage) {
            qaCheck(is_int($id), 'cannot interrupt before the confirmed live add');
            // Private parent pipe, not test output. Exiting here prevents Delivery from persisting the ID.
            fwrite(STDOUT, (string) $id);
            exit(QA_LIVE_CHECKPOINT_EXIT);
        }
    })->runOne();
    throw new QaFailure('live add process did not reach its checkpoint');
}

function qaInterruptLiveAdd(string $stage, string $uuid): int
{
    $process = proc_open([
        PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', '-d', 'zend.exception_ignore_args=1', '-r',
        'require $argv[1]; qaLiveAddChild($argv[2], $argv[3]);', __FILE__, $stage, $uuid,
    ], [
        0 => ['file', '/dev/null', 'r'],
        1 => ['pipe', 'w'],
        2 => ['file', '/dev/null', 'w'],
    ], $pipes);
    qaCheck(is_resource($process), 'could not start the isolated live worker process');
    $output = stream_get_contents($pipes[1], 32);
    fclose($pipes[1]);
    qaEqual(QA_LIVE_CHECKPOINT_EXIT, proc_close($process), 'live worker did not exit at the selected checkpoint');
    $id = filter_var($output, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    qaCheck(is_int($id), 'live process did not confirm exactly one created lead');
    return $id;
}

function qaLive(QaDatabase $database): void
{
    foreach ([
        'live: response lost after confirmed CRM creation' => 'review_queued',
        'live: interruption after CRM response before saving ID' => 'add_returned',
    ] as $label => $stage) {
        qaCase($label, static function () use ($database, $stage): void {
            // Every live scenario creates exactly one new lead from a separate synthetic application.
            $submission = qaSubmission('');
            qaAccepted($submission);
            $id = qaInterruptLiveAdd($stage, $submission['uuid']);
            $row = $database->row($submission);
            qaEqual(null, $row['lead_id'], 'interruption happened after persisting the lead ID');
            if ($stage === 'add_returned') {
                qaEqual('add', $row['step'], 'interrupted live add lost its marker');
                $database->fixture('expire-lease', $submission);
            } else {
                qaReview($database, $submission, true);
            }
            $lists = 0;
            $post = static function (string $url, array $payload, array $headers, int $timeout) use (
                $database, $submission, &$lists,
            ): array {
                qaEqual('list', qaMethod($url), 'refusing a second real add during reconciliation');
                qaEqual(0, $lists++, 'unexpected additional real list');
                $row = $database->row($submission);
                qaEqual($row['portal_host'], parse_url($url, PHP_URL_HOST), 'live list selected a different portal');
                qaCheckList($payload, $row);
                return Integrations::postJson($url, $payload, $headers, $timeout);
            };
            qaEqual(true, qaWorker($post)->runOne(), 'restart did not handle live reconciliation');
            qaEqual(1, $lists, 'restart did not make exactly one real list call');
            qaSent($database, $submission, $id);
        });
    }
}
