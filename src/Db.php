<?php
declare(strict_types=1);

function setting(string $name): string
{
    $value = getenv($name);
    if ($value === false || $value === '') {
        throw new RuntimeException("Не задана переменная $name");
    }
    return $value;
}

function db(): PDO
{
    $host = setting('DB_HOST');
    $port = setting('DB_PORT');
    $name = setting('DB_NAME');
    return new PDO(
        "mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4",
        setting('DB_USER'),
        setting('DB_PASSWORD'),
        [PDO::ATTR_TIMEOUT => 3, PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => file_get_contents(__DIR__ . '/../db/queries/connection.sql')],
    );
}
