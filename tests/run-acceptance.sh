#!/usr/bin/env bash
set -euo pipefail

# Explicit defaults override the caller's environment; Compose must not load .env.
export DB_HOST=db DB_PORT=3306 DB_NAME=selekt_acceptance DB_USER=selekt_acceptance
export DB_PASSWORD=acceptance-db DB_ROOT_PASSWORD=acceptance-root
export WEB_PORT=8081 ADMIN_USERNAME=acceptance ADMIN_PASSWORD_HASH=unused ADMIN_SECURE_COOKIE=0
export BITRIX_WEBHOOK_BASE_URL=https://portal.invalid/rest/1/unused/ BITRIX_PRIORITY_FIELD=UF_CRM_TEST
export BITRIX_PRIORITY_LOW_ID=101 BITRIX_PRIORITY_NORMAL_ID=102 BITRIX_PRIORITY_HIGH_ID=103
export LLM_BASE_URL= LLM_MODEL= LLM_API_KEY=

qa=(docker compose --env-file /dev/null -p "selekt-ci-$$-$RANDOM"
    -f compose.yaml -f tests/compose.acceptance.yaml -f tests/compose.ci.yaml)

cleanup() {
    local status=$? cleanup_status=0
    if (( status != 0 )); then
        "${qa[@]}" logs --no-color --tail=100 db web worker >&2 || true
    fi
    "${qa[@]}" down --volumes --remove-orphans || cleanup_status=$?
    exit "$(( status == 0 ? cleanup_status : status ))"
}

"${qa[@]}" config --quiet
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
"${qa[@]}" up --build -d --wait db web worker
for ((attempt = 0; attempt < 20; attempt++)); do
    if "${qa[@]}" logs --no-color worker | grep -Fq 'worker: запущен'; then
        break
    fi
    sleep 1
done
"${qa[@]}" logs --no-color worker | grep -Fq 'worker: запущен'
"${qa[@]}" stop --timeout 5 worker
worker=$("${qa[@]}" ps --all --quiet worker)
test "$(docker inspect --format '{{.State.ExitCode}}' "$worker")" = 0
"${qa[@]}" logs --no-color worker | grep -Fq 'worker: остановлен'
echo 'PASS Compose starts without LLM credentials and stops the worker gracefully'
"${qa[@]}" rm -f worker >/dev/null
"${qa[@]}" run --rm --no-deps -e ACCEPTANCE_QA=1 worker php tests/acceptance.php
