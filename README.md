# Smart Finance Platform

[![Release](https://img.shields.io/badge/Release-v3.6.0-blue.svg)](https://github.com/Niccher/Smart-Finance-Platform/releases)
[![Status](https://img.shields.io/badge/Status-Work_in_Progress-orange.svg)](CONTRIBUTING.md)
[![License](https://img.shields.io/badge/License-Apache_2.0-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-8.4-777BB4.svg)](https://www.php.net/)
[![Python](https://img.shields.io/badge/Python-3.12-3776AB.svg)](https://www.python.org/)
[![Docker](https://img.shields.io/badge/Docker-8_Containers-2496ED.svg)](docker-compose.yml)
[![Companion App](https://img.shields.io/badge/Companion_App-Smart--Finance--Android-green.svg)](https://github.com/Niccher/Smart-Finance-Android)

Self-hosted financial intelligence platform and mobile API gateway for M-Pesa, Commercial Banking, SACCO, and Digital Credit SMS transactions. It ingests AES-128 encrypted SMS payloads from [Smart-Finance-Android](https://github.com/Niccher/Smart-Finance-Android), persists canonical records, runs local or cloud LLM classification and semantic search, and powers a web dashboard + AI financial chat.

> [!NOTE]
> **Hobby Project Built for 1–20 Users & Engineered to Scale — Work in Progress:** Designed out of the box for personal or family/small-group deployments (~1–20 users on a single 4–8 GB host), yet built with production primitives (Caddy, Redis 7 + Huey, MinIO S3, ChromaDB, MySQL 8.4) so you can scale vertically or horizontally via Docker. **Fellow coders are warmly invited to collaborate** — see [CONTRIBUTING.md](CONTRIBUTING.md)!

**Tech Stack:** Caddy 2 · PHP 8.4 (CodeIgniter 4 + Shield) · Python 3.12 (FastAPI, llama.cpp / Qwen2.5, Huey, ChromaDB) · MySQL 8.4 · Redis 7 · MinIO (S3) · Dozzle · Docker Compose

**If you only need to run the system, this page is enough.** Software engineers: [docs/README.md](docs/README.md).

---

## How the Ecosystem & Containers Interact

This repository is the **central backend platform**; [Smart-Finance-Android](https://github.com/Niccher/Smart-Finance-Android) is the **mobile edge client** (cloned and built locally in Android Studio) that encrypts SMS with dynamic-IV AES-128-CBC and talks exclusively to Caddy (`:80` / `:443`).

| Container | Ports | Role & Interaction |
|---|---|---|
| **`caddy`** | `80`, `443` | Edge reverse proxy (`https://smartfinance.local`). Routes `/` & `/api/v1/*` → `web`, `/ml/*` → `ml`, and `/logs*` → `dozzle`. |
| **`web`** | `8082` (raw) | CodeIgniter 4 dashboard & mobile API gateway. Enforces Shield Bearer auth, decrypts SMS, proxies AI chat to `ml:9050`, caches in `redis`, archives blobs to `minio`, writes to `mysql`. |
| **`ml`** | `8002`, `8080` | FastAPI (`:9050`), local `llama-server` (`:8080`), **Huey** worker (`redis` DB 1), and **ChromaDB** cosine index (`/models/chroma_db`). Pulls GGUF weights from `minio`, writes canonical updates to `mysql`. |
| **`mysql`** | `3306` | Shared MySQL 8.4 database (`db_mpesa_analyzer`) owned by `web` migrations and queried by `web` and `ml`. |
| **`redis`** | `6379` | Redis 7 session store, LLM/query cache, and Huey job broker (auto-failover to MySQL sessions if offline). |
| **`minio` + `minio-init`** | `9000`, `9001` | S3-compatible object store + auto-bucket bootstrap (`mpesa-payloads` 90d ILM, `mpesa-backups`, `mpesa-models`, `mpesa-exports` 7d ILM). |
| **`dozzle`** | `8888` (`/logs`) | Real-time Docker container log viewer proxied under `/logs`. |

---

## Local LLM (GGUF), Quantization & Frontier Models

- **Default Local Model**: `qwen2.5-1.5b-instruct-q4_k_m.gguf` (**1.5B params, `Q4_K_M` 4-bit quantization**, ~1.1 GB disk / ~1.5–2.5 GB RAM, 16k context). `Q4_K_M` is chosen as the CPU sweet spot (~75% smaller than FP16 with strong JSON extraction accuracy and 20–30 tok/s on 2–4 cores).
- **Upgrading Local Models**: Larger GGUF models (3B / 7B / 14B) and less quantization (`Q5_K_M`, `Q6_K`, `Q8_0`) improve complex Sheng/English reasoning and reduce extraction errors at the cost of higher RAM/GPU (`N_GPU_LAYERS`).
- **Frontier Cloud Models**: Set `LLM_ENGINE=external` (or `LLM_FALLBACK_ENABLED=true`) with an API key (OpenAI, Gemini, DeepSeek, Groq, etc.) for high-throughput reasoning. Note: external APIs send transaction context off-premise; keep `LLM_ENGINE=local` for 100% on-premise privacy. See [docs/services/ml.md](docs/services/ml.md).

---

## Setup and Run (`git clone` + Dynamic Keys)

> [!TIP]
> **Install via `git clone`:** Use `git clone` (no manual ZIP download needed; annotated release tags are available for version pinning). `.env.example` contains **non-functional placeholders only** — never commit `.env`.

### Prerequisites
- **Docker (Recommended):** Git, Docker Engine 24+ & Compose v2, 4 GB+ RAM (8 GB recommended for local LLM).
- **Native (Advanced):** PHP 8.4+, Composer 2, Python 3.12+, `llama-server`, MySQL 8.4, Redis 7, MinIO. See [docs/engineering/local-development.md](docs/engineering/local-development.md).

### Option 1 — Automated Pipeline with Dynamic Secret Generation (Recommended)
```bash
git clone https://github.com/Niccher/Smart-Finance-Platform.git
cd Smart-Finance-Platform
bash scripts/deploy.sh
```
On first run, `scripts/deploy.sh` creates a git-ignored `.env` (`chmod 600`) and dynamically generates unique credentials so no default secrets are ever exposed:
- **Service passwords & internal secrets**: `<container>_YYYY_MM_DD_<8-char hex>` (e.g., `mysql_2026_12_12_a1b2c3d4`, `minio_…`, `admin_…`, `ml_…`).
- **AES-128-CBC encryption keys**: exact 16-byte random hex for `MPESA_CRYPT_KEY` and `MPESA_CRYPT_IV` (copy these into `Smart-Finance-Android/local.properties` before building the Android app).
- Re-running `deploy.sh` preserves existing credentials cleanly.

### Option 2 — Manual Docker Compose
```bash
cp .env.example .env   # Replace all GENERATE_ON_DEPLOY placeholders first
docker compose up --build -d
curl -f http://localhost/health && curl -f http://localhost:8002/health
```
Stop cleanly (preserving volumes): `docker compose down`

| Surface | URL | Check |
|---|---|---|
| **Web Dashboard & AI Chat** | `https://smartfinance.local` / `http://localhost` | Login / `/dashboard/chat` |
| **ML Swagger UI** | `http://localhost:8002/docs` (or `/ml/docs`) | OpenAPI 3.0 interactive docs |
| **MinIO Web Console** | `http://localhost:9001` | S3 buckets & lifecycle rules |
| **Live Container Logs** | `http://localhost:8888/logs` (or `/logs`) | Dozzle log stream |

---

## Scaling, Privacy & Data Governance

- **Scaling via Docker**: Runs 1–20 users out of the box. Scale vertically (larger container CPU/RAM, GPU `N_GPU_LAYERS`, higher Redis/MySQL memory, external LLM) or horizontally (multiple `web` & `ml`/Huey replicas behind Caddy, ChromaDB server mode, managed DB/S3). See [docs/architecture/deployment.md](docs/architecture/deployment.md).
- **Multi-Tenant Privacy**: Every API route, SQL query, and ChromaDB semantic search is strictly scoped to the authenticated Shield `user_id`, preventing cross-tenant data mixups. MinIO ILM auto-purges raw encrypted payloads after 90 days and exports after 7 days. See [docs/architecture/threat-model.md](docs/architecture/threat-model.md).

---

## Configuration & Troubleshooting

- **Ports / Env Reference**: `HOST_BIND_IP` (`127.0.0.1`), `HTTP_PORT` (`80`), `HTTPS_PORT` (`443`), `ML_MPESA_ANALYZER_API_PORT` (`8002`), `LLM_ENGINE` (`local`). Full list: [docs/user/configuration.md](docs/user/configuration.md).
- **Common Fixes**: Port conflicts → override in `.env`; unhealthy DB/ML → `docker compose logs <service>`; Web 500 → `chmod -R 775 web/writable`. Details: [docs/user/troubleshooting.md](docs/user/troubleshooting.md).

---

## Repository Files, Branches & Contributing

- **Branch Workflow**: `main` holds stable releases; **`dev`** is the active staging branch. Fork, branch off `dev`, and open a Pull/Merge Request targeting `dev`.
- **Standard Repo Files**: [LICENSE](LICENSE) (Apache 2.0) · [CONTRIBUTING.md](CONTRIBUTING.md) · [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md) · [SECURITY.md](SECURITY.md) · [CHANGELOG.md](CHANGELOG.md)
- **Engineering Docs**: [Overview](docs/architecture/overview.md) · [Communication](docs/architecture/communication.md) · [Data & Storage](docs/architecture/data-and-storage.md) · [API Contract](docs/api/contract.md) · [Making Changes](docs/engineering/making-changes.md)
