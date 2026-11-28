'use strict';

const form = document.querySelector('#intake-form');
const submit = document.querySelector('#intake-submit');
const separate = document.querySelector('#intake-separate');
const status = document.querySelector('#intake-status');
const fields = ['name', 'phone', 'email', 'comment'].map((name) => ({
    name,
    control: form.elements.namedItem(name),
    error: document.getElementById(`${name}-error`),
}));

let state = 'ready';
let pending = null;

function trimWhite(value) {
    const white = /\p{White_Space}/u;
    let start = 0;
    let end = value.length;
    while (start < end && white.test(value[start])) start++;
    while (end > start && white.test(value[end - 1])) end--;
    return value.slice(start, end);
}

function exceedsLimit(value, limit) {
    let count = 0;
    for (const character of value) {
        if (++count > limit) return true;
    }
    return false;
}

function validEmail(value) {
    const at = value.indexOf('@');
    return at >= 1 && at <= 64
        && /^[A-Za-z0-9!#$%&'*+/=?^_`{|}~-]+(?:\.[A-Za-z0-9!#$%&'*+/=?^_`{|}~-]+)*$/.test(value.slice(0, at))
        && /^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/i.test(value.slice(at + 1));
}

function validate(values) {
    const limits = Object.fromEntries(fields.map(({ name, control }) => [name, Number(control.dataset.limit)]));
    const errors = {};
    const name = trimWhite(values.name);
    if (!name) {
        errors.name = 'Укажите имя.';
    } else if (exceedsLimit(name, limits.name)) {
        errors.name = `Имя должно содержать не больше ${limits.name} символов.`;
    } else if (!/^[\p{L} -]*\p{L}[\p{L} -]*$/u.test(name)) {
        errors.name = 'Используйте буквы, пробелы и дефисы.';
    }

    const phone = trimWhite(values.phone);
    if (!phone) {
        errors.phone = 'Укажите телефон.';
    } else if (exceedsLimit(values.phone, limits.phone)) {
        errors.phone = `Телефон должен содержать не больше ${limits.phone} символов.`;
    } else if (!/^\+?[0-9 ().-]+$/.test(phone)) {
        errors.phone = 'Цифры, пробелы, скобки, точки, дефисы и + в начале.';
    } else {
        const digits = phone.replace(/[^0-9]/g, '').length;
        if (digits < 7 || digits > 15) errors.phone = 'В номере должно быть от 7 до 15 цифр.';
    }

    const email = trimWhite(values.email);
    if (!email) {
        errors.email = 'Укажите электронную почту.';
    } else if (exceedsLimit(email, limits.email)) {
        errors.email = `Адрес должен содержать не больше ${limits.email} символов.`;
    } else if (!validEmail(email)) {
        errors.email = 'Проверьте адрес: например, name@example.ru.';
    }

    const comment = trimWhite(values.comment.replace(/\r\n?/g, '\n'));
    if (exceedsLimit(comment, limits.comment)) {
        errors.comment = `Комментарий должен содержать не больше ${limits.comment} символов.`;
    }
    return errors;
}

function setFieldError(field, message) {
    field.error.textContent = message;
    if (message) field.control.setAttribute('aria-invalid', 'true');
    else field.control.removeAttribute('aria-invalid');
}

function setErrors(errors) {
    let first = null;
    for (const field of fields) {
        const message = typeof errors[field.name] === 'string' ? errors[field.name] : '';
        setFieldError(field, message);
        if (message && first === null) first = field.control;
    }
    if (first !== null) {
        setNotice('error', 'Проверьте отмеченные поля.');
        first.focus();
    }
    return first !== null;
}

function setNotice(kind, message) {
    status.className = kind ? `notice ${kind}` : 'notice';
    status.textContent = message;
}

function setState(nextState) {
    state = nextState;
    const sending = state === 'sending';
    const uncertain = state === 'uncertain';
    const conflict = state === 'conflict';
    for (const { control } of fields) control.readOnly = sending || uncertain || conflict;
    submit.disabled = sending || conflict;
    submit.hidden = conflict;
    submit.textContent = sending ? 'Отправляем…' : uncertain ? 'Повторить исходную отправку' : 'Отправить заявку';
    separate.hidden = !(uncertain || conflict);
}

function uuid() {
    // getRandomValues also works on the local HTTP demo; randomUUID is HTTPS-only.
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

for (const field of fields) {
    field.control.addEventListener('input', () => {
        if (state === 'success') {
            setState('ready');
            setNotice('', '');
        }
        const hadError = field.control.getAttribute('aria-invalid') === 'true';
        setFieldError(field, '');
        if (hadError && !form.querySelector('[aria-invalid="true"]')) setNotice('', '');
    });
}

separate.addEventListener('click', () => {
    if (state !== 'uncertain' && state !== 'conflict') return;
    pending = null;
    setState('ready');
    setNotice('', 'При отправке будет создана отдельная заявка. Проверьте или измените данные.');
    fields[0].control.focus();
});

form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (state === 'sending' || state === 'conflict') return;

    if (pending === null) {
        const values = Object.fromEntries(fields.map(({ name, control }) => [name, control.value]));
        if (setErrors(validate(values))) return;
        try {
            pending = JSON.stringify({ uuid: uuid(), ...values });
        } catch {
            setNotice('error', 'Не удалось начать отправку. Попробуйте ещё раз в обновлённом браузере.');
            return;
        }
    }

    setState('sending');
    setNotice('', 'Отправляем заявку.');
    const controller = new AbortController();
    const timeout = window.setTimeout(() => controller.abort(), 12000);
    try {
        const response = await fetch(form.action, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: pending,
            signal: controller.signal,
        });
        const result = await response.json();
        if (response.status === 200 && result?.accepted === true) {
            pending = null;
            form.reset();
            setState('success');
            setNotice('success', 'Заявка принята.');
            return;
        }
        if (response.status === 422 && result?.errors && typeof result.errors === 'object' && !Array.isArray(result.errors)) {
            pending = null;
            setState('ready');
            if (!setErrors(result.errors)) setNotice('error', 'Не удалось прочитать заявку. Попробуйте отправить её ещё раз.');
            return;
        }
        if (response.status === 409) {
            pending = null;
            setState('conflict');
            setNotice('error', 'Эта отправка уже связана с другой заявкой. Чтобы отправить текущие данные, начните отдельную заявку.');
            return;
        }
    } catch {
        // The server may already have saved this exact submission.
    } finally {
        window.clearTimeout(timeout);
    }
    setState('uncertain');
    setNotice('error', 'Приём не подтверждён. Повторите исходную отправку без изменений. Если начать отдельную заявку, исходная могла уже сохраниться.');
});

setState('ready');
