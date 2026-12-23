# AI-Opac-Library-by-Koha — Next-Gen AI Library Discovery & Recommendation System

ระบบสืบค้นและแนะนำหนังสือห้องสมุดอัจฉริยะเชื่อมต่อกับ **Koha ILS** (PHP 8.2+ PDO & MySQL 8.0 + Python FastAPI AI Microservice + Qdrant Vector Database + Strict RAG LLM)

A production-ready, AI-powered university library OPAC designed to integrate with **Koha ILS**, built with **PHP 8.2+ (PDO Prepared Statements)**, **MySQL 8.0 (FULLTEXT + InnoDB)**, **Bootstrap 5.3 + Vanilla ES6 JS**, and an internal **Python 3.11+ FastAPI AI Microservice** providing MARC 21 (`.mrc`) ETL, Thai NLP tokenization (`PyThaiNLP`), 1024-dim multilingual embeddings (`BAAI/bge-m3`), **Qdrant** semantic vector search, **Strict RAG Chat (SSE Streaming)** with anti-hallucination guardrails, **University LDAP/LDAPS & Koha Patron** authentication with 30-day persistent sessions, **Koha/ILS** live availability caching, and a **Self-Improving LightGBM Re-ranker** continuous learning loop.

---

## Documentation / คู่มือการติดตั้งฉบับเต็ม

> **Full Installation Manual (Thai):** [`docs/install-ubuntu-24.04.html`](docs/install-ubuntu-24.04.html)
>
> สำหรับผู้ดูแลระบบที่ต้องการติดตั้งใช้งานจริงบน **Ubuntu 24.04 LTS+** สามารถเปิดไฟล์ [`docs/install-ubuntu-24.04.html`](docs/install-ubuntu-24.04.html) ด้วยเว็บเบราว์เซอร์ (หลัง clone โปรเจกต์) เพื่อดูคู่มือภาษาไทยแบบ Step-by-Step พร้อมปุ่มคัดลอกคำสั่งครบทั้ง 12 หัวข้อ:
> 1. ภาพรวมสถาปัตยกรรมและสเปกเซิร์ฟเวอร์แนะนำ
> 2. รายการซอฟต์แวร์และแพ็กเกจทั้งหมดที่ต้องติดตั้งบน Ubuntu 24.04
> 3. การติดตั้งและปรับแต่ง MySQL 8.0 (FULLTEXT ภาษาไทย)
> 4. การนำโค้ดขึ้นเซิร์ฟเวอร์, รัน SQL Migrations (`001_init_schema.sql`, `002_add_koha_patron_link.sql`) และตั้งค่า `.env`
> 5. การติดตั้ง Python AI Service และ `systemd` (`opac-ai.service`)
> 6. การติดตั้ง Qdrant Vector DB และสมอง AI (Local Ollama หรือ OpenAI-Compatible API Key)
> 7. การตั้งค่า Web Server (เลือกได้ทั้ง **Apache 2.4** หรือ **Nginx + PHP-FPM**)
> 8. การเปิดใช้งาน HTTPS (TLS / Certbot) และ Firewall (UFW)
> 9. การตั้ง Cron Job สำหรับ Backup รายวัน, AI Auto-Retrain, การกำหนดสิทธิ์ Admin คนแรก และการตั้ง `sudoers` สำหรับหน้า **Admin → System & AI Models (`/admin/system`)**
> 10. การตรวจสอบความพร้อมของบริการและตารางแก้ปัญหาที่พบบ่อย (Troubleshooting)
> 11. การติดตั้งแบบ All-in-One ด้วย **Docker Compose**
> 12. การรัน Python และคู่มือพัฒนา "สมอง AI" (AI Brain Lifecycle & Self-Learning Retrain)

### Quick Clone / ดาวน์โหลดโปรเจกต์

```bash
git clone https://github.com/laeng48/AI-Opac-Library-by-Koha.git
cd AI-Opac-Library-by-Koha
```

---

## 1. System Architecture / สถาปัตยกรรมระบบ

```mermaid
flowchart LR
    Browser["Browser (Guest / Member / Admin)<br/>Bootstrap 5.3 + Chart.js + DataTables + SSE"]
    Nginx["Nginx / Apache (HTTPS TLS 1.2+)<br/>Security Headers + Rate Limit + SSE No-Buffer"]
    PHP["PHP 8.2-FPM (PDO REST API & Views)<br/>Auth/LDAP + CSRF + FULLTEXT + ILS Adapter"]
    MySQL[("MySQL 8.0 (InnoDB utf8mb4)<br/>12 Tables + FULLTEXT Index")]
    PyAI["Python 3.11 FastAPI (127.0.0.1:8001)<br/>MARC ETL + PyThaiNLP + BGE-M3 + LightGBM + Strict RAG"]
    Qdrant[("Qdrant Vector DB (Internal :6333)<br/>books_vectors / users_vectors / interests_vectors")]
    LDAP["University LDAP / LDAPS"]
    ILS["Koha / ILS REST API"]
    LLM["OpenAI-Compatible LLM<br/>(Ollama / vLLM / Cloud)"]

    Browser -->|HTTPS 443| Nginx
    Nginx -->|FastCGI| PHP
    PHP -->|PDO Prepared Statements| MySQL
    PHP -->|LDAPS 636| LDAP
    PHP -->|cURL + 120s Cache| ILS
    PHP -->|X-Internal-API-Key| PyAI
    PyAI -->|PyMySQL| MySQL
    PyAI -->|Cosine 1024-dim| Qdrant
    PyAI -->|Grounded Context Only| LLM
```

### Key Directories / โครงสร้างโฟลเดอร์หลัก

| Path | Description |
| :--- | :--- |
| `web/` | PHP 8.2+ Front Controller (`web/public/index.php`), PDO Repositories, Services, REST API Controllers, Views, Assets, PHPUnit tests, and `web/Dockerfile` |
| `ai-service/` | Python 3.11+ FastAPI internal AI microservice (`app/`), MARC 21 ETL, PyThaiNLP, BGE-M3 embedder, Qdrant/FAISS client, LightGBM re-ranker & trainer, Pytest suite, and `ai-service/Dockerfile` |
| `database/migrations/` | Idempotent MySQL 8.0 schemas (`001_init_schema.sql` — 12 tables with FULLTEXT & composite indexes, `002_add_koha_patron_link.sql` — Koha Patron authentication & linking) |
| `docs/` | Complete step-by-step Thai deployment & AI lifecycle manual ([`docs/install-ubuntu-24.04.html`](docs/install-ubuntu-24.04.html)) |
| `nginx/nginx.conf` | Hardened production Nginx configuration (TLS/HSTS, CSP, rate limiting, SSE `fastcgi_buffering off`, 100 MB `.mrc` uploads) |
| `docker-compose.yml` | Full containerized stack (`nginx`, `php-fpm`, `mysql:8.0`, `python-ai`, `qdrant`) |
| `systemd/opac-ai.service` | Ubuntu 24.04 systemd unit binding Python AI strictly to `127.0.0.1:8001` |
| `scripts/backup.sh` | Automated daily `mysqldump --single-transaction` + Qdrant snapshot backup with retention pruning |
| `scripts/cron-retrain.sh` | Scheduled LightGBM re-ranker retraining script calling `POST /internal/train/reranker` |

---

## 2. Prerequisites / ความต้องการของระบบ

| Deployment Mode | Requirements |
| :--- | :--- |
| **Ubuntu 24.04 LTS Native** | Ubuntu 24.04 LTS, Nginx 1.24+ (or Apache 2.4+), PHP 8.2+ (`php8.2-fpm`, `mysql`, `ldap`, `curl`, `mbstring`, `xml`, `zip`), Composer 2, MySQL 8.0+, Python 3.11+ (`venv`, `pip`), Qdrant 1.12+, OpenSSL/Certbot |
| **Docker Compose** | Docker Engine 24+ and Docker Compose v2 (`docker compose`) |
| **Windows 11 Local Dev** | XAMPP (Apache + PHP 8.2+ + MySQL/MariaDB), Composer 2, Python 3.11+ |
| **AI / Embedding Hardware** | Recommended: 8+ GB RAM (16 GB+ with local `BAAI/bge-m3` on CPU, or NVIDIA GPU CUDA for faster batch embedding); OpenAI-compatible LLM endpoint (e.g., Ollama `qwen2.5:14b-instruct`, vLLM, or cloud endpoint) |

---

## 3. Environment Configuration (`.env`) / การตั้งค่าไฟล์ `.env`

คัดลอกไฟล์ `.env.example` เป็น `.env` และตั้งค่ารหัสผ่าน/คีย์ลับทั้งหมดก่อนรันระบบ (ห้าม commit ไฟล์ `.env` ขึ้น Git):

```bash
cp .env.example .env
chmod 600 .env
```

### Generate Strong Secrets / สร้างคีย์ลับที่ปลอดภัย

```bash
# Generate 64-char hex CSRF_SECRET
openssl rand -hex 32

# Generate strong INTERNAL_API_KEY
openssl rand -hex 32

# Generate strong DB_PASS / MYSQL_ROOT_PASSWORD
openssl rand -base64 24
```

### Core `.env` Variables Reference

| Section | Variables | Production Notes |
| :--- | :--- | :--- |
| **Application** | `APP_ENV`, `APP_URL`, `APP_TIMEZONE`, `APP_DEBUG` | Set `APP_ENV=production`, `APP_DEBUG=false`, `APP_TIMEZONE=Asia/Bangkok` |
| **MySQL 8.0** | `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, `DB_CHARSET`, `MYSQL_ROOT_PASSWORD` | `MYSQL_ROOT_PASSWORD` is required by `docker-compose.yml` (zero hardcoded secrets) |
| **University LDAP** | `LDAP_HOST`, `LDAP_PORT`, `LDAP_USE_SSL`, `LDAP_USE_TLS`, `LDAP_BASE_DN`, `LDAP_BIND_DN`, `LDAP_BIND_PASSWORD`, `LDAP_USER_FILTER`, `LDAP_ADMIN_GROUP_DN`, `LDAP_ATTR_*` | Use `LDAP_PORT=636` + `LDAP_USE_SSL=true` (LDAPS) in production |
| **Session & CSRF** | `SESSION_COOKIE_NAME`, `SESSION_TTL_DAYS`, `SESSION_COOKIE_SECURE`, `SESSION_COOKIE_SAMESITE`, `SESSION_ROTATE_INTERVAL_MINUTES`, `CSRF_SECRET` | Set `SESSION_COOKIE_SECURE=true` over HTTPS (`false` only on local HTTP XAMPP) |
| **Internal AI API** | `AI_SERVICE_URL`, `INTERNAL_API_KEY`, `AI_TIMEOUT_SECONDS`, `AI_CHAT_TIMEOUT_SECONDS` | Native: `http://127.0.0.1:8001` (Docker overrides to `http://python-ai:8001`) |
| **Vector DB** | `VECTOR_BACKEND`, `QDRANT_URL`, `QDRANT_API_KEY`, `FAISS_INDEX_DIR` | Use `VECTOR_BACKEND=qdrant` in production (`faiss` available as local fallback) |
| **Embedding & LLM** | `EMBEDDING_MODEL`, `EMBEDDING_DIM`, `EMBEDDING_DEVICE`, `LLM_BASE_URL`, `LLM_API_KEY`, `LLM_MODEL`, `RAG_MAX_CONTEXT_BOOKS` | Default embedding: `BAAI/bge-m3` (1024-dim); Strict RAG grounds answers exclusively in MySQL `biblios` |
| **External ILS** | `ILS_ADAPTER`, `ILS_BASE_URL`, `ILS_API_KEY`, `ILS_USERNAME`, `ILS_PASSWORD`, `ILS_TIMEOUT_SECONDS`, `ILS_CACHE_TTL_SECONDS` | Supports `koha`, `z3950`, `sip2`, or `disabled` (120s cache in `ils_availability_cache`) |
| **MARC Uploads** | `MARC_UPLOAD_DIR`, `MARC_MAX_UPLOAD_MB` | Default `100` MB; directory must be non-executable |

---

## 4. Production Deployment: Ubuntu 24.04 LTS (Native) / การติดตั้งบน Ubuntu 24.04 แบบ Native

### Step 1: Install System Packages

```bash
sudo apt update && sudo apt upgrade -y
sudo apt install -y \
    nginx mysql-server \
    php8.2-fpm php8.2-cli php8.2-mysql php8.2-ldap php8.2-curl \
    php8.2-mbstring php8.2-xml php8.2-zip \
    python3.11 python3.11-venv python3-pip build-essential libgomp1 \
    composer curl unzip git certbot python3-certbot-nginx
```

### Step 2: Create Dedicated Service Users & Deploy Code

```bash
sudo useradd --system --no-create-home --shell /usr/sbin/nologin opac-ai
sudo mkdir -p /opt/opac /var/log/opac /var/backups/opac
# Clone the repository into /opt/opac
sudo git clone https://github.com/laeng48/AI-Opac-Library-by-Koha.git /opt/opac
sudo chown -R root:www-data /opt/opac
sudo mkdir -p /opt/opac/web/storage/uploads/marc /opt/opac/web/storage/ratelimit
sudo chown -R www-data:www-data /opt/opac/web/storage
sudo chmod -R 0750 /opt/opac/web/storage

sudo mkdir -p /opt/opac/ai-service/data/faiss /opt/opac/ai-service/data/models
sudo chown -R opac-ai:www-data /opt/opac/ai-service/data /var/log/opac
sudo chmod -R 0750 /opt/opac/ai-service/data /var/log/opac
```

### Step 3: Initialize MySQL 8.0 Database

```bash
sudo mysql_secure_installation

sudo mysql -e "
CREATE DATABASE IF NOT EXISTS opac_ai CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'opac_user'@'127.0.0.1' IDENTIFIED BY 'CHANGE_ME_STRONG_DB_PASSWORD';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES ON opac_ai.* TO 'opac_user'@'127.0.0.1';
FLUSH PRIVILEGES;
"

mysql -u opac_user -p opac_ai < /opt/opac/database/migrations/001_init_schema.sql
mysql -u opac_user -p opac_ai < /opt/opac/database/migrations/002_add_koha_patron_link.sql
```

*(Optional)* Tune MySQL FULLTEXT token size for short Thai/English terms in `/etc/mysql/mysql.conf.d/mysqld.cnf`:

```ini
[mysqld]
character-set-server = utf8mb4
collation-server = utf8mb4_unicode_ci
innodb_ft_min_token_size = 2
ft_min_word_len = 2
```

Then restart MySQL: `sudo systemctl restart mysql`.

### Step 4: Install PHP Dependencies & Configure PHP-FPM 8.2

```bash
cd /opt/opac/web
sudo -u www-data composer install --no-dev --optimize-autoloader --classmap-authoritative
```

Apply PHP production settings in `/etc/php/8.2/fpm/conf.d/99-opac-production.ini`:

```ini
expose_php = Off
display_errors = Off
log_errors = On
date.timezone = Asia/Bangkok
upload_max_filesize = 100M
post_max_size = 110M
memory_limit = 256M
max_execution_time = 120
allow_url_include = Off
session.cookie_httponly = 1
session.cookie_secure = 1
session.cookie_samesite = Lax
```

Restart PHP-FPM: `sudo systemctl enable --now php8.2-fpm && sudo systemctl restart php8.2-fpm`.

### Step 5: Configure Nginx (or Apache) + HTTPS TLS

**Option A — Nginx (Recommended):**

1. Copy `/opt/opac/nginx/nginx.conf` to `/etc/nginx/nginx.conf`.
2. Update `upstream php_fpm` to `server unix:/run/php/php8.2-fpm.sock;` and set `root /opt/opac/web/public;`.
3. Obtain a TLS certificate with Certbot, uncomment the HTTPS `server` block (port 443) with HSTS, and uncomment `return 301 https://$host$request_uri;` on port 80.
4. Validate and reload:

```bash
sudo nginx -t && sudo systemctl enable --now nginx && sudo systemctl reload nginx
```

**Option B — Apache 2.4 (`mod_rewrite` + `mod_headers` + `php8.2-fpm`):**
Point `DocumentRoot` to `/opt/opac/web/public` with `AllowOverride All` so `web/public/.htaccess` applies routing, dotfile protection, and security headers. Disable `mod_deflate` on `/api/v1/ai/chat` for SSE streaming.

### Step 6: Install Qdrant & Python AI Microservice (`systemd`)

Run Qdrant bound strictly to `127.0.0.1:6333` (via official Qdrant binary or container):

```bash
docker run -d --name opac-qdrant --restart unless-stopped \
    -p 127.0.0.1:6333:6333 \
    -v /var/lib/qdrant:/qdrant/storage \
    qdrant/qdrant:v1.12.5
```

Set up Python virtualenv and enable `opac-ai.service`:

```bash
cd /opt/opac/ai-service
sudo -u opac-ai python3.11 -m venv .venv
sudo -u opac-ai .venv/bin/pip install --upgrade pip
sudo -u opac-ai .venv/bin/pip install -r requirements.txt

sudo cp /opt/opac/systemd/opac-ai.service /etc/systemd/system/opac-ai.service
sudo systemctl daemon-reload
sudo systemctl enable --now opac-ai.service
sudo systemctl status opac-ai.service
```

Verify internal AI health (must succeed only with `X-Internal-API-Key`):

```bash
source /opt/opac/.env
curl -fsS -H "X-Internal-API-Key: ${INTERNAL_API_KEY}" http://127.0.0.1:8001/internal/health
```

### Step 7: Schedule Automated Daily Backups & Nightly AI Retraining (Cron)

```bash
sudo chmod +x /opt/opac/scripts/backup.sh /opt/opac/scripts/cron-retrain.sh
sudo crontab -e
```

Add the following entries:

```cron
# Daily MySQL + Qdrant snapshot backup at 02:00 (retains 14 days)
0 2 * * * /opt/opac/scripts/backup.sh >> /var/log/opac/backup.log 2>&1

# Nightly LightGBM Re-ranker retraining at 03:00
0 3 * * * /opt/opac/scripts/cron-retrain.sh >> /var/log/opac/retrain.log 2>&1
```

---

## 5. Production Deployment: Docker Compose / การติดตั้งด้วย Docker Compose

1. Create `.env` from `.env.example` and add `MYSQL_ROOT_PASSWORD=<strong-password>`.
2. Build and launch all 5 services (`nginx`, `php-fpm`, `mysql`, `python-ai`, `qdrant`):

```bash
docker compose up -d --build
```

3. Verify container health:

```bash
docker compose ps
docker compose logs -f --tail=100 php-fpm python-ai
curl -fsS http://127.0.0.1/api/v1/health
```

4. Run backups in Docker mode:

```bash
DOCKER_MODE=true BACKUP_DIR=/var/backups/opac /opt/opac/scripts/backup.sh
```

> **Network Isolation Note:** In `docker-compose.yml`, only `nginx` publishes ports (`80`/`443`). `mysql`, `python-ai`, and `qdrant` are attached strictly to `opac_internal` with zero host port mappings.

---

## 6. Local Development on Windows 11 (XAMPP) / การพัฒนาและทดสอบบน Windows 11 XAMPP

1. **Place Project:** Clone or place the repository at `C:\xampp\htdocs\opac`.
2. **Enable PHP Extensions:** Open `C:\xampp\php\php.ini` and uncomment:
   ```ini
   extension=curl
   extension=fileinfo
   extension=ldap
   extension=mbstring
   extension=openssl
   extension=pdo_mysql
   ```
   Also set `upload_max_filesize=100M` and `post_max_size=110M`. Restart Apache in XAMPP Control Panel.
3. **Configure `.env`:** Copy `.env.example` to `.env`:
   - `APP_ENV=local`
   - `APP_URL=http://localhost/opac/web/public`
   - `SESSION_COOKIE_SECURE=false` (local HTTP only)
   - `DB_HOST=127.0.0.1`, `DB_NAME=opac_ai`, `DB_USER=root`, `DB_PASS=` (or your local MySQL user)
   - `VECTOR_BACKEND=faiss` (if running without Qdrant locally)
4. **Create MySQL Schema:** Open phpMyAdmin or MySQL CLI:
   ```powershell
   C:\xampp\mysql\bin\mysql.exe -u root -e "CREATE DATABASE IF NOT EXISTS opac_ai CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
   Get-Content C:\xampp\htdocs\opac\database\migrations\001_init_schema.sql | C:\xampp\mysql\bin\mysql.exe -u root opac_ai
   Get-Content C:\xampp\htdocs\opac\database\migrations\002_add_koha_patron_link.sql | C:\xampp\mysql\bin\mysql.exe -u root opac_ai
   ```
5. **Install Composer Autoloader:**
   ```powershell
   composer dump-autoload --working-dir=C:\xampp\htdocs\opac\web
   ```
6. **Start Python AI Microservice (Optional for full Hybrid Search / RAG):**
   ```powershell
   cd C:\xampp\htdocs\opac\ai-service
   python -m venv .venv
   .\.venv\Scripts\Activate.ps1
   pip install -r requirements.txt
   uvicorn app.main:app --host 127.0.0.1 --port 8001 --reload
   ```
7. **Open in Browser:** Navigate to `http://localhost/opac/web/public/`.
   *(Note: If the Python AI service is stopped, `/api/v1/search` automatically falls back to MySQL FULLTEXT search without errors.)*

---

## 7. Running Automated Tests / การรันชุดทดสอบอัตโนมัติ

### PHP Test Suite (PHPUnit & Offline PDO Runner)

```bash
# Run offline PHP test runner (works without Composer dev packages or live MySQL)
php web/tests/run_offline.php

# Run full PHPUnit suite (when vendor/bin/phpunit is installed)
cd web && composer test
# or: ./web/vendor/bin/phpunit -c web/phpunit.xml
```

### Python AI Microservice Test Suite (Pytest)

```bash
cd ai-service
pytest -v tests/
```

---

## 8. Production Readiness Checklist / รายการตรวจสอบก่อนขึ้นระบบ Production

### Security / ความปลอดภัย
- [x] **100% PHP PDO Prepared Statements:** `PDO::ATTR_EMULATE_PREPARES => false`, distinct bound parameters, zero SQL string interpolation.
- [x] **CSRF & XSS Protection:** HMAC-signed CSRF tokens validated on all `POST`/`PATCH`/`DELETE` routes; HTML output escaped via `htmlspecialchars(..., ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')` and client-side `escapeHtml()`.
- [x] **Internal AI Isolation:** Python FastAPI bound strictly to `127.0.0.1:8001` (systemd) or `opac_internal` network (Docker) with constant-time `X-Internal-API-Key` verification.
- [x] **HTTPS/TLS & Security Headers:** `nginx/nginx.conf` and `web/public/.htaccess` enforce HSTS, CSP, `X-Frame-Options`, `X-Content-Type-Options: nosniff`, `Referrer-Policy`, `Permissions-Policy`, and rate limiting.
- [x] **MARC 21 Upload Security:** Strict `.mrc` extension, 100 MB size cap, ISO 2709 binary leader validation, and non-executable upload storage denied in Nginx.
- [x] **PDPA Compliance:** Explicit consent timestamp (`pdpa_consent_at`), member self-service search history deletion, and PII anonymization before LightGBM global training.
- [x] **CSV Export Hardening:** UTF-8 BOM CSV export neutralizes formula-injection prefixes (`=`, `+`, `-`, `@`).

### Performance / ประสิทธิภาพ
- [x] **MySQL 8.0 Indexing:** `FULLTEXT INDEX` on PyThaiNLP-tokenized text plus composite B-Tree indexes on `search_logs`, `interaction_events`, `biblios`, and `notifications`.
- [x] **Sub-50ms Vector Search:** Qdrant HNSW cosine index (1024-dim `BAAI/bge-m3`) with graceful MySQL FULLTEXT fallback on timeout (`AI_TIMEOUT_SECONDS=3`).
- [x] **ILS Availability Caching & Pagination:** 120s MySQL cache in `ils_availability_cache` and DataTables server-side pagination for large admin/history tables.
- [x] **SSE Streaming:** `fastcgi_buffering off`, `proxy_buffering off`, and `gzip off` configured on `/api/v1/ai/chat`.

### Maintainability / การดูแลรักษา
- [x] **Idempotent Migrations:** Versioned SQL schema in `database/migrations/001_init_schema.sql`.
- [x] **Automated Backups & Retraining:** Daily `scripts/backup.sh` (`mysqldump --single-transaction` + Qdrant snapshots + SHA-256 + retention pruning) and nightly `scripts/cron-retrain.sh` with `flock` locking and structured JSON logs.
- [x] **Zero Hardcoded Secrets:** All credentials and secrets managed via `.env` and documented in `.env.example`.
