<?php
declare(strict_types=1);

ini_set('display_errors', '0');
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('Content-Security-Policy: default-src \'none\'; style-src \'self\'; script-src \'self\'; connect-src \'self\'; form-action \'self\'; frame-ancestors \'none\'; base-uri \'none\'');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

require_once __DIR__ . '/../src/Applications.php';
require_once __DIR__ . '/../src/Input.php';
require_once __DIR__ . '/../src/Views.php';

function respondJson(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

function acceptApplication(): void
{
    $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
    // Even fully JSON-escaped fields at their limits fit within this bound.
    $body = $type === 'application/json' ? file_get_contents('php://input', false, null, 0, 32769) : false;
    $payload = null;
    if ($body !== false && strlen($body) <= 32768) {
        $payload = json_decode($body, false, 8);
    }
    if (!$payload instanceof stdClass) {
        respondJson(422, ['errors' => ['_request' => 'Не удалось прочитать данные заявки.']]);
        return;
    }

    [$application, $errors] = validateApplication(get_object_vars($payload));
    if ($errors !== []) {
        respondJson(422, ['errors' => $errors]);
        return;
    }

    if (!(new Applications(db()))->accept($application)) {
        respondJson(409, ['error' => 'Эта отправка уже связана с другой заявкой.']);
        return;
    }
    respondJson(200, ['accepted' => true]);
}

function redirect(string $path): void
{
    header('Location: ' . $path, true, 303);
}

function operatorSession(): void
{
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    session_cache_limiter('');
    session_name('selekt_operator');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/admin',
        'secure' => strtolower($_SERVER['HTTPS'] ?? '') === 'on'
            || getenv('ADMIN_SECURE_COOKIE') === '1',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    if (!session_start()) {
        throw new RuntimeException('Session unavailable');
    }
}

function operatorCsrf(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function validOperatorCsrf(): bool
{
    return is_string($_SESSION['csrf'] ?? null)
        && is_string($_POST['csrf'] ?? null)
        && hash_equals($_SESSION['csrf'], $_POST['csrf']);
}

function operatorLogin(string $method): void
{
    if (($_SESSION['operator'] ?? false) === true) {
        redirect('/admin');
        return;
    }
    if ($method === 'GET') {
        showLogin();
        return;
    }
    if (!validOperatorCsrf()) {
        showLogin('Не удалось подтвердить вход. Повторите попытку.', 403);
        return;
    }

    $username = $_POST['username'] ?? null;
    $password = $_POST['password'] ?? null;
    $usernameOkay = hash_equals(setting('ADMIN_USERNAME'), is_string($username) ? $username : '');
    $passwordOkay = password_verify(is_string($password) ? $password : '', setting('ADMIN_PASSWORD_HASH'));
    if (!is_string($username) || !is_string($password) || !$usernameOkay || !$passwordOkay) {
        showLogin('Неверное имя пользователя или пароль.', 401);
        return;
    }
    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Session unavailable');
    }
    $_SESSION = ['operator' => true, 'csrf' => bin2hex(random_bytes(32))];
    redirect('/admin');
}

function operatorLogout(): void
{
    $_SESSION = [];
    $cookie = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => 1,
        'path' => $cookie['path'],
        'secure' => $cookie['secure'],
        'httponly' => $cookie['httponly'],
        'samesite' => $cookie['samesite'],
    ]);
    session_destroy();
    redirect('/admin/login');
}

function allowMethod(string $method, string ...$allowed): bool
{
    if (in_array($method, $allowed, true)) {
        return true;
    }
    header('Allow: ' . implode(', ', $allowed));
    showError(405, 'Метод не поддерживается');
    return false;
}

function dispatchOperator(string $path, string $method): void
{
    operatorSession();
    if ($path === '/admin/login') {
        if (allowMethod($method, 'GET', 'POST')) {
            operatorLogin($method);
        }
        return;
    }
    if (($_SESSION['operator'] ?? false) !== true) {
        if ($method === 'GET') {
            redirect('/admin/login');
        } else {
            showError(403, 'Требуется вход оператора');
        }
        return;
    }

    if ($path === '/admin/logout') {
        if (allowMethod($method, 'POST')) {
            if (!validOperatorCsrf()) {
                showError(403, 'Не удалось подтвердить действие');
                return;
            }
            operatorLogout();
        }
        return;
    }
    if ($path === '/admin') {
        if (allowMethod($method, 'GET')) {
            $before = filter_input(INPUT_GET, 'before', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($before === false) {
                showError(400, 'Некорректный номер страницы');
                return;
            }
            showListing((new Applications(db()))->listing($before));
        }
        return;
    }
    if (preg_match('~\A/admin/applications/([a-fA-F0-9-]{36})(?:/(retry|reconcile))?\z~', $path, $match) !== 1
        || ($uuid = applicationUuid($match[1])) === null
    ) {
        showError(404, 'Страница не найдена');
        return;
    }

    $action = $match[2] ?? null;
    if (!allowMethod($method, $action === null ? 'GET' : 'POST')) {
        return;
    }
    $details = '/admin/applications/' . $uuid;
    if ($action !== null) {
        if (!validOperatorCsrf()) {
            showError(403, 'Не удалось подтвердить действие');
            return;
        }
        $accepted = (new Applications(db()))->requestAction($uuid, $action);
        $_SESSION['notice'] = [$uuid, $accepted
            ? ($action === 'retry' ? 'Запрос на повтор сохранён.' : 'Запрос на проверку в CRM сохранён.')
            : 'Действие сейчас недоступно. Проверьте текущее состояние заявки.'];
        redirect($details);
        return;
    }

    $application = (new Applications(db()))->find($uuid);
    if ($application === null) {
        showError(404, 'Заявка не найдена');
        return;
    }
    $notice = null;
    if (($_SESSION['notice'][0] ?? null) === $uuid) {
        $notice = $_SESSION['notice'][1];
        unset($_SESSION['notice']);
    }
    showApplication($application, $notice);
}

$path = explode('?', $_SERVER['REQUEST_URI'] ?? '/', 2)[0];
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

try {
    if ($path === '/') {
        if (allowMethod($method, 'GET')) {
            showIntake();
        }
    } elseif ($path === '/applications') {
        if ($method === 'POST') {
            acceptApplication();
        } else {
            header('Allow: POST');
            respondJson(405, ['error' => 'Метод не поддерживается.']);
        }
    } elseif ($path === '/admin' || str_starts_with($path, '/admin/')) {
        dispatchOperator($path, $method);
    } else {
        showError(404, 'Страница не найдена');
    }
} catch (Throwable) {
    error_log($path === '/applications' ? 'Application acceptance was not confirmed' : 'Web request could not be completed');
    if ($path === '/applications') {
        respondJson(503, ['error' => 'Не удалось подтвердить приём заявки.']);
    } else {
        showError(503, 'Сервис временно недоступен', 'Попробуйте ещё раз позже.');
    }
}
