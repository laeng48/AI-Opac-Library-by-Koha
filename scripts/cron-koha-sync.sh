#!/usr/bin/env bash
# ==============================================================================
# Next-Gen AI OPAC — Scheduled Koha Auto-Sync Cron Wrapper
# ==============================================================================
# Runs incremental Koha biblios sync via PHP CLI (`web/scripts/koha_sync_cli.php`)
# with flock overlap protection and structured JSON logging.
#
# Example crontab (every 6 hours):
#   0 */6 * * * /opt/opac/scripts/cron-koha-sync.sh >> /var/log/opac/koha-sync.log 2>&1
# ==============================================================================

set -Eeuo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(cd "${SCRIPT_DIR}/.." && pwd)"
ENV_FILE="${ENV_FILE:-${PROJECT_ROOT}/.env}"
LOCK_FILE="${LOCK_FILE:-/tmp/opac-cron-koha-sync.lock}"
PHP_BIN="${PHP_BIN:-php}"
CLI_SCRIPT="${PROJECT_ROOT}/web/scripts/koha_sync_cli.php"

log_json() {
    local level="$1"
    local event="$2"
    local message="$3"
    local extra="${4:-}"
    local ts
    ts="$(date -Iseconds)"
    if [[ -n "${extra}" ]]; then
        printf '{"timestamp":"%s","level":"%s","event":"%s","message":"%s",%s}\n' \
            "${ts}" "${level}" "${event}" "${message}" "${extra}"
    else
        printf '{"timestamp":"%s","level":"%s","event":"%s","message":"%s"}\n' \
            "${ts}" "${level}" "${event}" "${message}"
    fi
}

load_env_file() {
    local file="$1"
    if [[ ! -f "${file}" ]]; then
        log_json "ERROR" "env_missing" "Environment file not found" "\"env_file\":\"${file}\""
        exit 1
    fi
    while IFS= read -r line || [[ -n "${line}" ]]; do
        line="${line#"${line%%[![:space:]]*}"}"
        [[ -z "${line}" || "${line}" == \#* ]] && continue
        [[ "${line}" != *=* ]] && continue
        local key="${line%%=*}"
        local val="${line#*=}"
        key="${key// /}"
        if [[ "${val}" == \"*\" && "${val}" == *\" ]]; then
            val="${val:1:${#val}-2}"
        elif [[ "${val}" == \'*\' && "${val}" == *\' ]]; then
            val="${val:1:${#val}-2}"
        fi
        if [[ -z "${!key+x}" ]]; then
            export "${key}=${val}"
        fi
    done < "${file}"
}

# Prevent overlapping Koha sync runs
exec 9>"${LOCK_FILE}"
if ! flock -n 9; then
    log_json "WARN" "koha_sync_skipped" "Another Koha sync job is already running" "\"lock_file\":\"${LOCK_FILE}\""
    exit 0
fi

if [[ ! -f "${CLI_SCRIPT}" ]]; then
    log_json "ERROR" "cli_missing" "Koha sync CLI script not found" "\"cli_script\":\"${CLI_SCRIPT}\""
    exit 1
fi

load_env_file "${ENV_FILE}"

START_MS="$(date +%s%3N 2>/dev/null || echo 0)"
log_json "INFO" "koha_sync_started" "Starting scheduled Koha incremental sync" "\"cli_script\":\"${CLI_SCRIPT}\""

OUTPUT_FILE="$(mktemp)"
trap 'rm -f "${OUTPUT_FILE}"' EXIT

set +e
"${PHP_BIN}" "${CLI_SCRIPT}" "$@" > "${OUTPUT_FILE}" 2>&1
EXIT_CODE=$?
set -e

END_MS="$(date +%s%3N 2>/dev/null || echo 0)"
DURATION_MS=0
if [[ "${START_MS}" =~ ^[0-9]+$ && "${END_MS}" =~ ^[0-9]+$ && "${END_MS}" -ge "${START_MS}" ]]; then
    DURATION_MS=$((END_MS - START_MS))
fi

RESPONSE_BODY="$(tr '\n\r' '  ' < "${OUTPUT_FILE}" | sed 's/"/\\"/g' | cut -c1-1500)"

if [[ "${EXIT_CODE}" -eq 0 ]]; then
    log_json "INFO" "koha_sync_completed" "Scheduled Koha sync finished" \
        "\"exit_code\":${EXIT_CODE},\"duration_ms\":${DURATION_MS},\"output\":\"${RESPONSE_BODY}\""
    exit 0
else
    log_json "ERROR" "koha_sync_failed" "Scheduled Koha sync failed" \
        "\"exit_code\":${EXIT_CODE},\"duration_ms\":${DURATION_MS},\"output\":\"${RESPONSE_BODY}\""
    exit "${EXIT_CODE}"
fi
