# Smart Finance Platform

[![Release](https://img.shields.io/badge/Release-v3.5.0-blue.svg)](https://github.com/Niccher/Smart-Finance-Platform/releases)
[![Status](https://img.shields.io/badge/Status-Work_in_Progress-orange.svg)](CONTRIBUTING.md)
[![License](https://img.shields.io/badge/License-Apache_2.0-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-8.4-777BB4.svg)](https://www.php.net/)
[![Python](https://img.shields.io/badge/Python-3.12-3776AB.svg)](https://www.python.org/)
[![Docker](https://img.shields.io/badge/Docker-8_Containers-2496ED.svg)](docker-compose.yml)
[![Companion App](https://img.shields.io/badge/Companion_App-Smart--Finance--Android-green.svg)](https://github.com/Niccher/Smart-Finance-Android)

Self-hosted financial intelligence platform and mobile API gateway for M-Pesa, Commercial Banking, SACCO, and Digital Credit SMS transactions. It ingests AES-128 encrypted SMS payloads from the [Smart-Finance-Android](https://github.com/Niccher/Smart-Finance-Android) companion app, persists canonical records, runs local or cloud LLM classification and semantic search, and powers a web dashboard + AI financial chat.

> [!NOTE]
> **Hobby Project Built to Scale — Work in Progress:** This started as a personal hobby project, engineered with production-grade primitives (Caddy reverse proxy, Redis 7 + Huey task queues, MinIO S3 object storage, ChromaDB vector search, and MySQL 8.4) so it can scale cleanly to high transaction volumes. It is actively evolving and **fellow coders are warmly invited to collaborate** — see [CONTRIBUTING.md](CONTRIBUTING.md) to jump in!

**Tech Stack:** Caddy 2 · PHP 8.4 (CodeIgniter 4 + Shield) · Python 3.12 (FastAPI, llama.cpp / Qwen2.5, Huey, ChromaDB) · MySQL 8.4 · Redis 7 · MinIO (S3) · Dozzle · Docker Compose

**If you only need to run the system, this page is enough.** Software engineers: [docs/README.md](docs/README.md).

---

## How the Ecosystem & Containers Interact

This repository is the **central backend platform**; [Smart-Finance-Android](https://github.com/Niccher/Smart-Finance-Android) is the **mobile edge client** that captures SMS on-device, encrypts payloads with dynamic-IV AES-128-CBC, and talks exclusively to the Caddy gateway (`HTTP :80` / `HTTPS :443`).

| Container | Ports | Role & Interaction |
|---|---|---|
| **`caddy`** | `80`, `443` | Edge reverse proxy (`https://smartfinance.local`). Routes `/` & `/api/v1/*` → `web`, `/ml/*` → `ml`, and `/logs*` → `dozzle`. |
| **`web`** | `8082` (raw) | CodeIgniter 4 dashboard & mobile API gateway. Decrypts SMS, serves Shield auth, proxies AI chat to `ml:9050`, caches in `redis`, archives blobs to `minio`, writes to `mysql`. |
| **`ml`** | `8002`, `8080` | FastAPI (`:9050`), local `llama-server` (`:8080`), **Huey** worker (`redis` DB 1), and **ChromaDB** semantic index (`/models/chroma_db`). Classifies SMS, pulls GGUF weights from `minio`, writes canonical updates to `mysql`. |
| **`mysql`** | `3306` | Shared MySQL 8.4 database (`db_mpesa_analyzer`) owned by `web` migrations and queried by `web` and `ml`. |
| **`redis`** | `6379` | Redis 7 session store, LLM/query cache, and Huey job broker (auto-failover to MySQL sessions if offline). |
| **`minio` + `minio-init`** | `9000`, `9001` | S3-compatible object store + auto-bucket bootstrap (`mpesa-payloads`, `mpesa-backups`, `mpesa-models`, `mpesa-exports`). |
| **`dozzle`** | `8888` (`/logs`) | Real-time Docker container log viewer proxied under `/logs`. |

---

## Prerequisites

- **Option A — Docker (Recommended):** Git, Docker Engine 24+ & Compose v2, 4 GB+ RAM (8 GB recommended for local CPU LLM inference).
- **Option B — Native (Advanced):** PHP 8.4+, Composer 2, Python 3.12+, `llama-server`, MySQL 8.4, Redis 7, MinIO. See [docs/engineering/local-development.md](docs/engineering/local-development.md).

---

## Setup and Run

### Option 1 — Automated Pipeline (Recommended)
```bash
bash scripts/deploy.sh
```
Detects your host IP, checks RAM/disk, generates `.env`, builds all 8 containers, runs migrations + all 6 seeders, and validates health probes.

### Option 2 — Manual Docker Compose
```bash
cp .env.example .env
docker compose up --build -d
curl -f http://localhost/health
curl -f http://localhost:8002/health
```
Stop cleanly (preserving volumes): `docker compose down`

| Surface | URL | Check |
|---|---|---|
| **Web Dashboard & AI Chat** | `https://smartfinance.local` / `http://localhost` | Login / `/dashboard/chat` |
| **ML Swagger UI** | `http://localhost:8002/docs` (or `/ml/docs`) | OpenAPI 3.0 interactive docs |
| **MinIO Web Console** | `http://localhost:9001` | S3 buckets & lifecycle rules |
| **Live Container Logs** | `http://localhost:8888/logs` (or `/logs`) | Dozzle log stream |

---

## Configuration Users May Change

| Variable | Default | Purpose |
|---|---|---|
| `HOST_BIND_IP` | `127.0.0.1` | Loopback bind for internal services (`mysql`, `redis`, `ml`, `minio`) |
| `HTTP_PORT` / `HTTPS_PORT` | `80` / `443` | Public Caddy gateway ports |
| `WEB_RAW_PORT` / `ML_MPESA_ANALYZER_API_PORT` | `8082` / `8002` | Direct host ports for WebApp and FastAPI |
| `LLM_ENGINE` / `STORAGE_DRIVER` | `local` / `minio` | Inference engine (`local` / `external`) and S3 storage driver |
| `DISABLE_SEED_ADMIN_ON_FIRST_USER` | `false` | Auto-deactivate seeded admin once first human registers |

Full reference: [docs/user/configuration.md](docs/user/configuration.md).

---

## Something Went Wrong?

- **Port conflict (`80`, `443`, `8002`, `3306`)**: Override ports in `.env` and re-run `docker compose up -d`.
- **MySQL or ML unhealthy**: Inspect with `docker compose logs mysql` or `docker compose logs ml` (or `/logs` in Dozzle).
- **Web 500 error**: Ensure `chmod -R 775 web/writable`.
- Detailed remedies: [docs/user/troubleshooting.md](docs/user/troubleshooting.md).

---

## Repository Files, Branches & Contributing

- **Branch Workflow**: `main` holds stable releases; **`dev`** is the active staging branch. Fork, branch off `dev`, and open a Pull/Merge Request targeting `dev`.
- **Standard Repo Files**: [LICENSE](LICENSE) (Apache 2.0) · [CONTRIBUTING.md](CONTRIBUTING.md) · [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md) · [SECURITY.md](SECURITY.md) · [CHANGELOG.md](CHANGELOG.md)
- **Engineering Docs**: [Overview](docs/architecture/overview.md) · [Communication](docs/architecture/communication.md) · [Data & Storage](docs/architecture/data-and-storage.md) · [API Contract](docs/api/contract.md) · [Making Changes](docs/engineering/making-changes.md)
