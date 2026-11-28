<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Delivery.php';

$lock = fopen(sys_get_temp_dir() . '/selekt-worker.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "worker: другой цикл уже выполняется\n");
    exit(1);
}

$stopping = false;
pcntl_async_signals(true);
$stop = static function () use (&$stopping): void { $stopping = true; };
pcntl_signal(SIGTERM, $stop);
pcntl_signal(SIGINT, $stop);

try {
    $integrations = new Integrations();
    foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $name) {
        setting($name);
    }
} catch (RuntimeException $e) {
    // Startup validation emits setting names only. Never log transport or PDO exceptions.
    fwrite(STDERR, 'worker: ' . $e->getMessage() . "\n");
    exit(1);
}

$delivery = null;
$databaseFailed = false;
fwrite(STDOUT, "worker: запущен\n");
while (!$stopping) {
    try {
        $delivery ??= new Delivery(new Applications(db()), $integrations);
        if ($stopping) {
            break;
        }
        $worked = $delivery->runOne();
        if ($databaseFailed) {
            fwrite(STDOUT, "worker: связь с MySQL восстановлена\n");
            $databaseFailed = false;
        }
        if (!$worked && !$stopping) {
            sleep(1);
        }
    } catch (PDOException) {
        if (!$databaseFailed) {
            fwrite(STDERR, "worker: MySQL недоступна; неподтверждённая попытка будет восстановлена по состоянию\n");
        }
        $databaseFailed = true;
        $delivery = null;
        if (!$stopping) {
            sleep(2);
        }
    } catch (Throwable) {
        fwrite(STDERR, "worker: непредвиденный сбой; работа восстановится по состоянию\n");
        exit(1);
    }
}
fwrite(STDOUT, "worker: остановлен\n");
