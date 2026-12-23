#!/usr/bin/env bash
# ==============================================================================
# Next-Gen AI OPAC — Automated Daily MySQL + Qdrant/FAISS Backup Script
# ==============================================================================
# Features:
#   - Consistent online MySQL backup via `mysqldump --single-transaction`
#   - Credentials passed via temporary chmod 0600 defaults file (never in ps args)
#   - Qdrant collection snapshots (books_vectors, users_vectors, interests_vectors)
#     or FAISS index archive when VECTOR_BACKEND=faiss
#   - Supports both Ubuntu 24.04 Native and Docker Compose (`DOCKER_MODE=true`)
#   - SHA-256 integrity checksums and configurable retention pruning
#
# Example crontab (daily at 02:00 Asia/Bangkok):
#   0 2 * * * /opt/opac/scripts/backup.sh >> /var/log/opac/backup.log 2>&1
# ==============================================================================

set -Eeuo pipefail
umask 077

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(cd "${SCRIPT_DIR}/.." && pwd)"
ENV_FILE="${ENV_FILE:-${PROJECT_ROOT}/.env}"

BACKUP_DIR="${BACKUP_DIR:-/var/backups/opac}"
RETENTION_DAYS="${RETENTION_DAYS:-14}"
DOCKER_MODE="${DOCKER_MODE:-false}"
MYSQL_CONTAINER="${MYSQL_CONTAINER:-opac-mysql}"
QDRANT_COLLECTIONS="${QDRANT_COLLECTIONS:-books_vectors users_vectors interests_vectors}"
TIMESTAMP="$(date +"%Y%m%d_%H%M%S")"

MYSQL_DEFAULTS_FILE=""

log() {
    local level="$1"
    shift
    printf '[%s] [%s] %s\n' "$(date -Iseconds)" "${level}" "$*"
}

cleanup() {
    local exit_code=$?
    if [[ -n "${MYSQL_DEFAULTS_FILE}" && -f "${MYSQL_DEFAULTS_FILE}" ]]; then
        rm -f "${MYSQL_DEFAULTS_FILE}"
    fi
    if [[ ${exit_code} -ne 0 ]]; then
        log "ERROR" "Backup failed with exit code ${exit_code}"
    fi
    exit "${exit_code}"
}
trap cleanup EXIT

load_env_file() {
    local file="$1"
    if [[ ! -f "${file}" ]]; then
        log "ERROR" "Environment file not found: ${file}"
        exit 1
    fi
    while IFS= read -r line || [[ -n "${line}" ]]; do
        line="${line#"${line%%[![:space:]]*}"}"
        [[ -z "${line}" || "${line}" == \#* ]] && continue
        [[ "${line}" != *=* ]] && continue
        local key="${line%%=*}"
        local val="${line#*=}"
        key="${key// /}"
        # Strip surrounding single or double quotes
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

load_env_file "${ENV_FILE}"

DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-3306}"
DB_NAME="${DB_NAME:?DB_NAME is required in .env}"
DB_USER="${DB_USER:?DB_USER is required in .env}"
DB_PASS="${DB_PASS:?DB_PASS is required in .env}"
VECTOR_BACKEND="${VECTOR_BACKEND:-qdrant}"
QDRANT_URL="${QDRANT_URL:-http://127.0.0.1:6333}"
QDRANT_API_KEY="${QDRANT_API_KEY:-}"
FAISS_INDEX_DIR="${FAISS_INDEX_DIR:-${PROJECT_ROOT}/ai-service/data/faiss}"

RUN_DIR="${BACKUP_DIR}/${TIMESTAMP}"
mkdir -p "${RUN_DIR}/mysql" "${RUN_DIR}/vectors"

log "INFO" "Starting AI OPAC backup into ${RUN_DIR} (retention=${RETENTION_DAYS}d, docker_mode=${DOCKER_MODE})"

# ------------------------------------------------------------------------------
# 1. MySQL 8.0 Consistent Backup (mysqldump --single-transaction)
# ------------------------------------------------------------------------------
MYSQL_DUMP_FILE="${RUN_DIR}/mysql/${DB_NAME}_${TIMESTAMP}.sql.gz"

if [[ "${DOCKER_MODE}" == "true" ]]; then
    log "INFO" "Dumping MySQL database '${DB_NAME}' from container '${MYSQL_CONTAINER}'..."
    docker exec -e MYSQL_PWD="${DB_PASS}" "${MYSQL_CONTAINER}" \
        mysqldump \
            -u "${DB_USER}" \
            --single-transaction \
            --quick \
            --routines \
            --triggers \
            --events \
            --hex-blob \
            --default-character-set=utf8mb4 \
            --set-gtid-purged=OFF \
            "${DB_NAME}" | gzip -9 > "${MYSQL_DUMP_FILE}"
else
    command -v mysqldump >/dev/null 2>&1 || { log "ERROR" "mysqldump binary not found"; exit 1; }
    MYSQL_DEFAULTS_FILE="$(mktemp)"
    chmod 600 "${MYSQL_DEFAULTS_FILE}"
    cat > "${MYSQL_DEFAULTS_FILE}" <<EOF
[client]
host=${DB_HOST}
port=${DB_PORT}
user=${DB_USER}
password=${DB_PASS}
EOF
    log "INFO" "Dumping MySQL database '${DB_NAME}' from ${DB_HOST}:${DB_PORT}..."
    mysqldump \
        --defaults-extra-file="${MYSQL_DEFAULTS_FILE}" \
        --single-transaction \
        --quick \
        --routines \
        --triggers \
        --events \
        --hex-blob \
        --default-character-set=utf8mb4 \
        --set-gtid-purged=OFF \
        "${DB_NAME}" | gzip -9 > "${MYSQL_DUMP_FILE}"
fi

if [[ ! -s "${MYSQL_DUMP_FILE}" ]]; then
    log "ERROR" "MySQL dump file is empty: ${MYSQL_DUMP_FILE}"
    exit 1
fi
sha256sum "${MYSQL_DUMP_FILE}" > "${MYSQL_DUMP_FILE}.sha256"
log "INFO" "MySQL backup complete: ${MYSQL_DUMP_FILE} ($(du -h "${MYSQL_DUMP_FILE}" | cut -f1))"

# ------------------------------------------------------------------------------
# 2. Vector Database Backup (Qdrant Snapshots or FAISS Archive)
# ------------------------------------------------------------------------------
if [[ "${VECTOR_BACKEND}" == "qdrant" ]]; then
    command -v curl >/dev/null 2>&1 || { log "ERROR" "curl binary not found"; exit 1; }

    CURL_AUTH_ARGS=()
    if [[ -n "${QDRANT_API_KEY}" ]]; then
        CURL_AUTH_ARGS=(-H "api-key: ${QDRANT_API_KEY}")
    fi

    QDRANT_BASE="${QDRANT_URL%/}"
    for collection in ${QDRANT_COLLECTIONS}; do
        log "INFO" "Creating Qdrant snapshot for collection '${collection}'..."
        http_code="$(curl -sS -o /tmp/opac_qdrant_snap.json -w '%{http_code}' \
            -X POST "${CURL_AUTH_ARGS[@]}" \
            "${QDRANT_BASE}/collections/${collection}/snapshots")"

        if [[ "${http_code}" == "404" ]]; then
            log "WARN" "Qdrant collection '${collection}' does not exist yet (HTTP 404); skipping."
            continue
        fi
        if [[ "${http_code}" -lt 200 || "${http_code}" -ge 300 ]]; then
            log "ERROR" "Qdrant snapshot creation failed for '${collection}' (HTTP ${http_code}): $(cat /tmp/opac_qdrant_snap.json)"
            rm -f /tmp/opac_qdrant_snap.json
            exit 1
        fi

        snapshot_name="$(sed -n 's/.*"name"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' /tmp/opac_qdrant_snap.json | head -n 1)"
        rm -f /tmp/opac_qdrant_snap.json

        if [[ -z "${snapshot_name}" ]]; then
            log "ERROR" "Could not parse snapshot name for Qdrant collection '${collection}'"
            exit 1
        fi

        snap_dest="${RUN_DIR}/vectors/${collection}_${snapshot_name}"
        curl -fsS "${CURL_AUTH_ARGS[@]}" \
            -o "${snap_dest}" \
            "${QDRANT_BASE}/collections/${collection}/snapshots/${snapshot_name}"

        sha256sum "${snap_dest}" > "${snap_dest}.sha256"
        log "INFO" "Saved Qdrant snapshot: ${snap_dest} ($(du -h "${snap_dest}" | cut -f1))"

        # Clean up temporary snapshot on Qdrant server to save disk space
        curl -fsS -X DELETE "${CURL_AUTH_ARGS[@]}" \
            "${QDRANT_BASE}/collections/${collection}/snapshots/${snapshot_name}" >/dev/null || \
            log "WARN" "Failed to delete remote Qdrant snapshot '${snapshot_name}'"
    done
else
    if [[ -d "${FAISS_INDEX_DIR}" ]]; then
        FAISS_ARCHIVE="${RUN_DIR}/vectors/faiss_${TIMESTAMP}.tar.gz"
        tar -czf "${FAISS_ARCHIVE}" -C "${FAISS_INDEX_DIR}" .
        sha256sum "${FAISS_ARCHIVE}" > "${FAISS_ARCHIVE}.sha256"
        log "INFO" "FAISS index archive complete: ${FAISS_ARCHIVE}"
    else
        log "WARN" "FAISS_INDEX_DIR does not exist (${FAISS_INDEX_DIR}); skipping vector backup."
    fi
fi

# ------------------------------------------------------------------------------
# 3. Retention Pruning
# ------------------------------------------------------------------------------
if [[ "${RETENTION_DAYS}" =~ ^[0-9]+$ && "${RETENTION_DAYS}" -gt 0 ]]; then
    log "INFO" "Pruning backup directories older than ${RETENTION_DAYS} days in ${BACKUP_DIR}..."
    find "${BACKUP_DIR}" -mindepth 1 -maxdepth 1 -type d -mtime "+${RETENTION_DAYS}" -exec rm -rf {} +
fi

log "INFO" "AI OPAC backup finished successfully."
