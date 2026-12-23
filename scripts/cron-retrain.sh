#!/usr/bin/env bash
# ==============================================================================
# Next-Gen AI OPAC — Scheduled LightGBM Re-ranker Retraining Cron Script
# ==============================================================================
# Triggers the internal Python AI microservice endpoint:
#   POST /internal/train/reranker
# with `X-Internal-API-Key` loaded from `.env` and emits structured JSON logs.
#
# Example crontab (nightly at 03:00 Asia/Bangkok):
#   0 3 * * * /opt/opac/scripts/cron-retrain.sh >> /var/log/opac/retrain.log 2>&1
# ==============================================================================

set -Eeuo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(cd "${SCRIPT_DIR}/.." && pwd)"
ENV_FILE="${ENV_FILE:-${PROJECT_ROOT}/.env}"
LOCK_FILE="${LOCK_FILE:-/tmp/opac-cron-retrain.lock}"
RETRAIN_LOOKBACK_DAYS="${RETRAIN_LOOKBACK_DAYS:-90}"
RETRAIN_TIMEOUT_SECONDS="${RETRAIN_TIMEOUT_SECONDS:-600}"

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

# Prevent overlapping retraining runs
exec 9>"${LOCK_FILE}"
if ! flock -n 9; then
    log_json "WARN" "retrain_skipped" "Another retrain job is already running" "\"lock_file\":\"${LOCK_FILE}\""
    exit 0
fi

load_env_file "${ENV_FILE}"

AI_SERVICE_URL="${AI_SERVICE_URL:-http://127.0.0.1:8001}"
INTERNAL_API_KEY="${INTERNAL_API_KEY:-}"

if [[ -z "${INTERNAL_API_KEY}" ]]; then
    log_json "ERROR" "config_invalid" "INTERNAL_API_KEY is not set in .env"
    exit 1
fi

ENDPOINT="${AI_SERVICE_URL%/}/internal/train/reranker"
PAYLOAD="{\"trigger_type\":\"scheduled\",\"lookback_days\":${RETRAIN_LOOKBACK_DAYS}}"

RESPONSE_FILE="$(mktemp)"
trap 'rm -f "${RESPONSE_FILE}"' EXIT

START_MS="$(date +%s%3N 2>/dev/null || echo 0)"
log_json "INFO" "retrain_started" "Triggering scheduled LightGBM re-ranker training" \
    "\"endpoint\":\"${ENDPOINT}\",\"lookback_days\":${RETRAIN_LOOKBACK_DAYS}"

HTTP_STATUS="$(curl -sS \
    --max-time "${RETRAIN_TIMEOUT_SECONDS}" \
    -o "${RESPONSE_FILE}" \
    -w '%{http_code}' \
    -X POST "${ENDPOINT}" \
    -H "Content-Type: application/json" \
    -H "Accept: application/json" \
    -H "X-Internal-API-Key: ${INTERNAL_API_KEY}" \
    -d "${PAYLOAD}" || echo "000")"

END_MS="$(date +%s%3N 2>/dev/null || echo 0)"
DURATION_MS=0
if [[ "${START_MS}" =~ ^[0-9]+$ && "${END_MS}" =~ ^[0-9]+$ && "${END_MS}" -ge "${START_MS}" ]]; then
    DURATION_MS=$((END_MS - START_MS))
fi

RESPONSE_BODY="$(tr '\n\r' '  ' < "${RESPONSE_FILE}" | sed 's/"/\\"/g' | cut -c1-1500)"

if [[ "${HTTP_STATUS}" -ge 200 && "${HTTP_STATUS}" -lt 300 ]]; then
    log_json "INFO" "retrain_completed" "Scheduled re-ranker training succeeded" \
        "\"http_status\":${HTTP_STATUS},\"duration_ms\":${DURATION_MS},\"response\":\"${RESPONSE_BODY}\""
    exit 0
else
    log_json "ERROR" "retrain_failed" "Scheduled re-ranker training failed" \
        "\"http_status\":${HTTP_STATUS},\"duration_ms\":${DURATION_MS},\"response\":\"${RESPONSE_BODY}\""
    exit 1
fi
