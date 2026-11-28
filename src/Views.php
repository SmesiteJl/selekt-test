<?php
declare(strict_types=1);

function viewText(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function pageStart(string $title, string $class, bool $script = false): void
{
    ?>
    <!doctype html>
    <html lang="ru">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?= viewText($title) ?></title>
        <link rel="stylesheet" href="/site.css">
        <?php if ($script): ?><script type="module" src="/intake.js"></script><?php endif; ?>
    </head>
    <body class="<?= viewText($class) ?>">
    <?php
}

function pageEnd(): void
{
    echo '</body></html>';
}

function showIntake(): void
{
    pageStart('Оставить заявку', 'intake-page', true);
    ?>
    <main class="intake">
        <header class="intake-cover">
            <div>
                <h1>Оставить заявку</h1>
                <p>Укажите контакты и напишите, с чем нужна помощь.</p>
            </div>
            <p class="intake-receipt">Подтверждение приёма появится рядом с кнопкой отправки.</p>
        </header>
        <section class="intake-sheet" aria-labelledby="contact-heading">
            <h2 id="contact-heading">Контактные данные</h2>
            <noscript><p class="notice error">Для отправки заявки включите JavaScript и обновите страницу.</p></noscript>
            <form id="intake-form" method="post" action="/applications" novalidate>
                <div class="field">
                    <label for="name">Имя</label>
                    <input id="name" name="name" type="text" autocomplete="name" required
                           data-limit="<?= APPLICATION_NAME_LIMIT ?>" aria-describedby="name-error">
                    <span class="field-error" id="name-error"></span>
                </div>
                <div class="contact-grid">
                    <div class="field">
                        <label for="phone">Телефон</label>
                        <input id="phone" name="phone" type="tel" autocomplete="tel" required
                               data-limit="<?= APPLICATION_PHONE_LIMIT ?>" aria-describedby="phone-error">
                        <span class="field-error" id="phone-error"></span>
                    </div>
                    <div class="field">
                        <label for="email">Электронная почта</label>
                        <input id="email" name="email" type="email" autocomplete="email" required
                               data-limit="<?= APPLICATION_EMAIL_LIMIT ?>" aria-describedby="email-error">
                        <span class="field-error" id="email-error"></span>
                    </div>
                </div>
                <div class="field">
                    <label for="comment">Комментарий <span class="optional">Необязательно</span></label>
                    <textarea id="comment" name="comment" rows="5" data-limit="<?= APPLICATION_COMMENT_LIMIT ?>"
                              aria-describedby="comment-error"></textarea>
                    <span class="field-error" id="comment-error"></span>
                </div>
                <div class="form-actions">
                    <button id="intake-submit" type="submit" disabled>Отправить заявку</button>
                    <button id="intake-separate" class="secondary" type="button" hidden>Начать отдельную заявку</button>
                </div>
                <p id="intake-status" class="notice" role="status" aria-atomic="true"></p>
            </form>
        </section>
    </main>
    <?php
    pageEnd();
}

function showLogin(?string $notice = null, int $status = 200): void
{
    http_response_code($status);
    pageStart('Вход для оператора', 'operator-page');
    ?>
    <main class="standalone">
        <p class="standalone-nav"><a href="/">На страницу заявки</a></p>
        <section class="standalone-content" aria-labelledby="login-heading">
            <h1 id="login-heading">Вход для оператора</h1>
            <?php if ($notice !== null): ?><p class="notice error" role="alert"><?= viewText($notice) ?></p><?php endif; ?>
            <form method="post" action="/admin/login">
                <input type="hidden" name="csrf" value="<?= viewText(operatorCsrf()) ?>">
                <div class="field">
                    <label for="username">Имя пользователя</label>
                    <input id="username" name="username" type="text" autocomplete="username" required>
                </div>
                <div class="field">
                    <label for="password">Пароль</label>
                    <input id="password" name="password" type="password" autocomplete="current-password" required>
                </div>
                <button type="submit">Войти</button>
            </form>
        </section>
    </main>
    <?php
    pageEnd();
}

function showError(int $status, string $heading, ?string $message = null): void
{
    http_response_code($status);
    pageStart($heading, 'operator-page');
    ?>
    <main class="standalone">
        <section class="standalone-content" aria-labelledby="error-heading">
            <h1 id="error-heading"><?= viewText($heading) ?></h1>
            <?php if ($message !== null): ?><p><?= viewText($message) ?></p><?php endif; ?>
            <p><a href="/">На страницу заявки</a></p>
        </section>
    </main>
    <?php
    pageEnd();
}

function operatorBar(): void
{
    ?>
    <header class="operator-bar">
        <a href="/admin">Журнал заявок</a>
        <form method="post" action="/admin/logout">
            <input type="hidden" name="csrf" value="<?= viewText(operatorCsrf()) ?>">
            <button class="secondary compact" type="submit">Выйти</button>
        </form>
    </header>
    <?php
}

function deliveryStatus(string $status): string
{
    return match ($status) {
        'pending' => 'Ожидает обработки',
        'working' => 'Обрабатывается',
        'retry' => 'Ожидает повтора',
        'fix' => 'Требуется исправление',
        'review' => 'Требуется сверка',
        'sent' => 'Отправлена',
        default => 'Неизвестный статус',
    };
}

function deliveryStep(string $step): string
{
    return match ($step) {
        'classify' => 'Подготовка к отправке',
        'add' => 'Создание лида',
        'reconcile' => 'Сверка с CRM',
        'done' => 'Завершено',
        default => '—',
    };
}

function deliveryReason(?string $code): string
{
    return match ($code) {
        'empty_comment' => 'Комментарий не указан.',
        'llm_timeout' => 'Модель не ответила вовремя.',
        'llm_transport' => 'Не удалось соединиться с моделью.',
        'llm_http' => 'Сервис модели вернул ошибку.',
        'llm_response' => 'Ответ модели не удалось разобрать.',
        'llm_refusal' => 'Модель отказалась оценивать комментарий.',
        'unknown_outcome' => 'Не подтверждено, был ли создан лид.',
        'lease_expired' => 'Обработка прервалась после возможной отправки.',
        'portal_changed' => 'Исходный портал недоступен с текущими настройками.',
        'crm_timeout' => 'CRM не ответила вовремя.',
        'crm_transport' => 'Связь с CRM прервалась.',
        'crm_response' => 'CRM вернула неожиданный ответ.',
        'crm_http' => 'CRM вернула ошибку HTTP.',
        'crm_rate_limit' => 'CRM ограничила частоту запросов.',
        'crm_access' => 'CRM отказала в доступе.',
        'crm_validation' => 'CRM отклонила данные лида.',
        'crm_method' => 'Метод CRM недоступен.',
        'not_found' => 'Лид с этим идентификатором не найден.',
        'multiple_matches' => 'Найдено несколько лидов с этим идентификатором.',
        'crm_incomplete' => 'CRM не вернула все результаты поиска.',
        null => '—',
        default => 'Причина не распознана.',
    };
}

function priorityLabel(?string $priority): string
{
    return match ($priority) {
        'low' => 'Низкий',
        'normal' => 'Обычный',
        'high' => 'Высокий',
        default => 'Не назначен',
    };
}

function prioritySource(?string $source): string
{
    return match ($source) {
        'llm' => 'Модель',
        'fallback' => 'Резервное правило',
        default => '—',
    };
}

function viewTime(?string $value): string
{
    if ($value === null) {
        return '—';
    }
    $time = substr($value, 0, 19);
    return '<time datetime="' . viewText(str_replace(' ', 'T', $time)) . 'Z">' . viewText($time) . '</time>';
}

function leadLink(array $row): ?string
{
    $id = (string) $row['lead_id'];
    $host = $row['portal_host'];
    if ($host === null || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
        || preg_match('/\A[1-9][0-9]*\z/', $id) !== 1
    ) {
        return null;
    }
    return "https://$host/crm/lead/details/$id/";
}

function showListing(array $rows): void
{
    $hasNext = count($rows) > 50;
    if ($hasNext) {
        array_pop($rows);
    }
    pageStart('Журнал заявок', 'operator-page');
    operatorBar();
    ?>
    <main class="operator-main">
        <header class="operator-heading">
            <h1>Журнал заявок</h1>
            <p>Приоритет и состояние доставки. Время указано в UTC.</p>
        </header>
        <?php if ($rows === []): ?>
            <p class="notice">На этой странице нет заявок.</p>
        <?php else: ?>
            <table class="applications-table" role="table" aria-label="Заявки по времени приёма">
                <thead role="rowgroup">
                    <tr role="row">
                        <th scope="col" role="columnheader">Заявка</th>
                        <th scope="col" role="columnheader">Принята</th>
                        <th scope="col" role="columnheader">Статус</th>
                        <th scope="col" role="columnheader">Приоритет</th>
                        <th scope="col" role="columnheader">Последняя попытка</th>
                        <th scope="col" role="columnheader">Следующий повтор</th>
                        <th scope="col" role="columnheader">Причина</th>
                    </tr>
                </thead>
                <tbody role="rowgroup">
                <?php foreach ($rows as $row): $lead = leadLink($row); ?>
                    <tr role="row">
                        <th scope="row" role="rowheader">
                            <a href="/admin/applications/<?= viewText($row['uuid']) ?>"><?= viewText($row['name']) ?></a>
                            <span class="detail-id"><?= viewText($row['uuid']) ?></span>
                        </th>
                        <td role="cell" data-label="Принята"><?= viewTime($row['created_at']) ?></td>
                        <td role="cell" data-label="Статус">
                            <span class="delivery-state state-<?= viewText($row['status']) ?>"><?= viewText(deliveryStatus($row['status'])) ?></span>
                            <?php if ($lead !== null): ?><a class="lead-link" href="<?= viewText($lead) ?>">Лид №<?= viewText($row['lead_id']) ?></a><?php endif; ?>
                        </td>
                        <td role="cell" data-label="Приоритет">
                            <?= viewText(priorityLabel($row['priority'])) ?>
                            <?php if ($row['priority_source'] === 'fallback'): ?><span class="table-note">Резервное правило</span><?php endif; ?>
                        </td>
                        <td role="cell" data-label="Последняя попытка"><?= viewTime($row['last_attempt_at']) ?></td>
                        <td role="cell" data-label="Следующий повтор"><?= viewTime($row['status'] === 'retry' ? $row['available_at'] : null) ?></td>
                        <td role="cell" data-label="Причина"><?= viewText(deliveryReason($row['error_code'] ?? $row['priority_reason'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
        <?php if ($hasNext || isset($_GET['before'])): ?>
            <nav class="pagination" aria-label="Страницы журнала">
                <?php if (isset($_GET['before'])): ?><a href="/admin">К новым заявкам</a><?php endif; ?>
                <?php if ($hasNext): ?><a href="/admin?before=<?= viewText($rows[array_key_last($rows)]['id']) ?>">Более ранние заявки</a><?php endif; ?>
            </nav>
        <?php endif; ?>
    </main>
    <?php
    pageEnd();
}

function showApplication(array $row, ?string $notice): void
{
    $lead = leadLink($row);
    $status = $row['status'];
    $retry = in_array($status, ['retry', 'fix'], true) && $row['step'] === 'classify'
        && in_array($row['last_result'], ['temporary', 'rejected'], true);
    $review = $status === 'review' && $row['step'] === 'reconcile';
    $reconcile = $review && !$row['reconcile_pending'];

    pageStart('Заявка: ' . $row['name'], 'operator-page');
    operatorBar();
    ?>
    <main class="operator-main detail-main">
        <header class="operator-heading">
            <p class="back-link"><a href="/admin">Все заявки</a></p>
            <h1><?= viewText($row['name']) ?></h1>
            <p class="detail-id"><?= viewText($row['uuid']) ?></p>
        </header>
        <?php if ($notice !== null): ?><p class="notice" role="status"><?= viewText($notice) ?></p><?php endif; ?>
        <div class="detail-grid">
            <section class="detail-section" aria-labelledby="details-heading">
                <h2 id="details-heading">Данные заявки</h2>
                <dl>
                    <dt>Принята, UTC</dt><dd><?= viewTime($row['created_at']) ?></dd>
                    <dt>Телефон</dt><dd><?= viewText($row['phone']) ?></dd>
                    <dt>Электронная почта</dt><dd><?= viewText($row['email']) ?></dd>
                    <dt>Комментарий</dt><dd class="application-comment"><?= $row['comment'] === '' ? '—' : viewText($row['comment']) ?></dd>
                </dl>
            </section>
            <section class="detail-section" aria-labelledby="delivery-heading">
                <h2 id="delivery-heading">Доставка</h2>
                <dl>
                    <dt>Статус</dt><dd><span class="delivery-state state-<?= viewText($status) ?>"><?= viewText(deliveryStatus($status)) ?></span></dd>
                    <dt>Шаг</dt><dd><?= viewText(deliveryStep($row['step'])) ?></dd>
                    <dt>Приоритет</dt><dd><?= viewText(priorityLabel($row['priority'])) ?></dd>
                    <dt>Источник приоритета</dt><dd><?= viewText(prioritySource($row['priority_source'])) ?></dd>
                    <?php if ($row['priority_reason'] !== null): ?>
                        <dt>Причина резервной оценки</dt><dd><?= viewText(deliveryReason($row['priority_reason'])) ?></dd>
                    <?php endif; ?>
                    <dt>Число попыток</dt><dd><?= viewText($row['attempt_count']) ?></dd>
                    <dt>Последняя попытка, UTC</dt><dd><?= viewTime($row['last_attempt_at']) ?></dd>
                    <?php if ($status === 'retry'): ?><dt>Следующий повтор, UTC</dt><dd><?= viewTime($row['available_at']) ?></dd><?php endif; ?>
                    <?php if ($row['error_code'] !== null): ?>
                        <dt>Причина сбоя доставки</dt><dd><?= viewText(deliveryReason($row['error_code'])) ?></dd>
                    <?php endif; ?>
                    <?php if ($row['error_http'] !== null): ?><dt>HTTP-статус CRM</dt><dd><?= viewText($row['error_http']) ?></dd><?php endif; ?>
                    <?php if ($lead !== null): ?>
                        <dt>Карточка CRM</dt><dd><a href="<?= viewText($lead) ?>">Лид №<?= viewText($row['lead_id']) ?></a></dd>
                    <?php endif; ?>
                </dl>
                <?php if ($retry || $reconcile): ?>
                    <form method="post" action="/admin/applications/<?= viewText($row['uuid']) ?>/<?= $retry ? 'retry' : 'reconcile' ?>" class="delivery-action">
                        <input type="hidden" name="csrf" value="<?= viewText(operatorCsrf()) ?>">
                        <p><?= $retry
                            ? ($status === 'fix' ? 'Запросите повтор после устранения причины сбоя.' : 'Повтор не начнётся раньше указанного времени.')
                            : 'Будет выполнен поиск исходного лида без создания нового.' ?></p>
                        <button type="submit"><?= $retry ? 'Повторить' : 'Проверить в CRM' ?></button>
                    </form>
                <?php elseif ($review && $row['reconcile_pending']): ?>
                    <p class="notice">Проверка в CRM ожидает запуска.</p>
                <?php endif; ?>
            </section>
        </div>
    </main>
    <?php
    pageEnd();
}
