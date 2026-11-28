<?php
declare(strict_types=1);

const APPLICATION_NAME_LIMIT = 50;
const APPLICATION_PHONE_LIMIT = 40;
const APPLICATION_EMAIL_LIMIT = 254;
const APPLICATION_COMMENT_LIMIT = 2000;

function applicationUuid(mixed $value): ?string
{
    return is_string($value)
        && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $value) === 1
        ? strtolower($value)
        : null;
}

function applicationTrim(string $value): string
{
    // Unicode White_Space, the same set used by the browser.
    $white = '[\p{Z}\x{0009}-\x{000D}\x{0085}]';
    return preg_replace("/\A$white++|(?<!$white)$white++\z/u", '', $value) ?? $value;
}

function applicationLength(string $value): int|false
{
    return preg_match_all('/./us', $value);
}

/** @return array{0: array<string, string>, 1: array<string, string>} */
function validateApplication(array $fields): array
{
    $data = [];
    $errors = [];

    $uuid = applicationUuid($fields['uuid'] ?? null);
    if ($uuid === null) {
        $errors['uuid'] = 'Не удалось определить отправку заявки.';
    } else {
        $data['uuid'] = $uuid;
    }

    $name = is_string($fields['name'] ?? null) ? applicationTrim($fields['name']) : '';
    $nameLength = applicationLength($name);
    if ($name === '') {
        $errors['name'] = 'Укажите имя.';
    } elseif ($nameLength > APPLICATION_NAME_LIMIT) {
        $errors['name'] = 'Имя должно содержать не больше ' . APPLICATION_NAME_LIMIT . ' символов.';
    } elseif (preg_match('/\A[\p{L} -]*\p{L}[\p{L} -]*\z/u', $name) !== 1) {
        $errors['name'] = 'Используйте буквы, пробелы и дефисы.';
    } else {
        $data['name'] = $name;
    }

    $rawPhone = $fields['phone'] ?? null;
    $phone = is_string($rawPhone) ? applicationTrim($rawPhone) : '';
    if ($phone === '') {
        $errors['phone'] = 'Укажите телефон.';
    } elseif (applicationLength($rawPhone) > APPLICATION_PHONE_LIMIT) {
        $errors['phone'] = 'Телефон должен содержать не больше ' . APPLICATION_PHONE_LIMIT . ' символов.';
    } elseif (preg_match('/\A\+?[0-9 ().-]+\z/', $phone) !== 1) {
        $errors['phone'] = 'Используйте цифры, пробелы, скобки, дефисы, точки и + в начале номера.';
    } else {
        $digits = str_replace(['+', ' ', '(', ')', '.', '-'], '', $phone);
        if (strlen($digits) < 7 || strlen($digits) > 15) {
            $errors['phone'] = 'В номере должно быть от 7 до 15 цифр.';
        } else {
            $data['phone'] = ($phone[0] === '+' ? '+' : '') . $digits;
        }
    }

    $email = is_string($fields['email'] ?? null) ? applicationTrim($fields['email']) : '';
    if ($email === '') {
        $errors['email'] = 'Укажите электронную почту.';
    } elseif (applicationLength($email) > APPLICATION_EMAIL_LIMIT) {
        $errors['email'] = 'Адрес должен содержать не больше ' . APPLICATION_EMAIL_LIMIT . ' символов.';
    } elseif (preg_match('~\A[A-Za-z0-9!#$%&\x27*+/=?^_`{|}\x7E-]+(?:\.[A-Za-z0-9!#$%&\x27*+/=?^_`{|}\x7E-]+)*@~', $email) !== 1
        || preg_match('/\A[^@]+@(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/i', $email) !== 1
        || filter_var($email, FILTER_VALIDATE_EMAIL) === false
    ) {
        $errors['email'] = 'Проверьте адрес: например, name@example.ru.';
    } else {
        [$local, $domain] = explode('@', $email, 2);
        $data['email'] = $local . '@' . strtolower($domain);
    }

    $comment = array_key_exists('comment', $fields) ? $fields['comment'] : '';
    if (!is_string($comment)) {
        $errors['comment'] = 'Введите комментарий текстом.';
    } else {
        $comment = applicationTrim(str_replace(["\r\n", "\r"], "\n", $comment));
        $length = applicationLength($comment);
        if ($length === false) {
            $errors['comment'] = 'Введите комментарий текстом.';
        } elseif ($length > APPLICATION_COMMENT_LIMIT) {
            $errors['comment'] = 'Комментарий должен содержать не больше ' . APPLICATION_COMMENT_LIMIT . ' символов.';
        } else {
            $data['comment'] = $comment;
        }
    }

    return [$data, $errors];
}
