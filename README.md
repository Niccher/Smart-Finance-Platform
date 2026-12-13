# Smart Finance Platform

[![Release](https://img.shields.io/badge/Release-v3.6.0-blue.svg)](https://github.com/Niccher/Smart-Finance-Platform/releases)
[![Status](https://img.shields.io/badge/Status-Work_in_Progress-orange.svg)](CONTRIBUTING.md)
[![License](https://img.shields.io/badge/License-Apache_2.0-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-8.3_%2F_8.4_CI4-777BB4.svg)](web)
[![Python](https://img.shields.io/badge/Python-3.12_FastAPI-3776AB.svg)](ml)
[![Docker](https://img.shields.io/badge/Docker-8_Containers-2496ED.svg)](docker-compose.yml)
[![Companion App](https://img.shields.io/badge/Companion_App-Smart--Finance--Android-3DDC84.svg)](https://github.com/Niccher/Smart-Finance-Android)

Self-hosted financial intelligence platform and mobile API gateway for **M-Pesa, Commercial Banking, SACCO, and Digital Credit** SMS transactions. It ingests dynamic-IV AES-128-CBC encrypted SMS payloads from [Smart-Finance-Android](https://github.com/Niccher/Smart-Finance-Android), persists canonical records, runs local or cloud LLM classification and ChromaDB semantic search, and powers a web dashboard + AI financial chat.

> [!NOTE]
> **Hobby Project Built for 1–20 Users & Engineered to Scale — Work in Progress:** Designed out of the box for personal or family/small-group deployments (~1–20 users on a single 4–8 GB host), yet built with production primitives (Caddy, Redis 7 + Huey, MinIO S3, ChromaDB, MySQL 8.4) so you can scale vertically or horizontally via Docker. **Fellow coders are warmly invited to collaborate** — see [CONTRIBUTING.md](CONTRIBUTING.md)!

**If you only need to deploy and run the system, this page is enough.**  
Software engineers & contributors: see [docs/README.md](docs/README.md) and [AGENTS.md](AGENTS.md).

---

## Key Capabilities & Feature Matrix

| Capability | Details | Status |
| :--- | :--- | :---: |
| **Encrypted SMS Ingestion** | Decrypts dynamic-IV AES-128-CBC payloads from `Smart-Finance-Android`, archives encrypted blobs to MinIO S3 (90-day ILM), and stores canonical rows in MySQL 8.4 | Implemented |
| **Local LLM & Semantic Search** | `llama-server` (`qwen2.5-1.5b-instruct-q4_k_m.gguf`, 16k ctx) + ChromaDB cosine search + Huey background workers classify transactions & power financial chat | Implemented |
| **Strict Multi-Tenant Privacy** | Shield Bearer auth scopes every API route, SQL query, and ChromaDB retrieval strictly to the authenticated `user_id` | Implemented |
| **Opt-In Frontier Cloud Fallback** | Supports switching `LLM_ENGINE=external` (OpenAI, Gemini, DeepSeek, Groq) or `LLM_FALLBACK_ENABLED=true` while defaulting to 100% on-premise `local` | Implemented |
| **Automated Secret & Key Bootstrap** | `scripts/deploy.sh` generates unique service passwords plus exact 16-byte `MPESA_CRYPT_KEY` / `MPESA_CRYPT_IV` into git-ignored `.env` (`chmod 600`) | Implemented |
| **Interactive Web Dashboard & Chat** | Cashflow analytics, Safe-to-Spend tracking, budget insights, and conversational finance in English & Sheng | Implemented |

---

## High-Level Two-Repo Architecture

```mermaid
flowchart LR
    Clients["Web Browser &\nSmart-Finance-Android (AES-128-CBC)"] --> Caddy["caddy (:80 / :443)\nhttps://smartfinance.local\nEdge Reverse Proxy"]

    subgraph Platform["Private Docker Network (smart-finance-network)"]
        Caddy -- "/ & /api/v1/*" --> Web["web (CodeIgniter 4 + Shield)\nDecrypt · Tenant Isolation · Dashboard"]
        Caddy -- "/ml/*" --> ML["ml (:9050 FastAPI / :8080 llama-server)\nHuey Worker · ChromaDB (non-root appuser)"]
        Web <--> MySQL[("mysql (:3306)\nMySQL 8.4 · db_mpesa_analyzer")]
        Web <--> Redis[("redis (:6379)\nSessions, Cache & Huey Broker")]
        Web <--> MinIO[("minio (:9000/:9001)\n90d Payload ILM · 7d Export ILM · Models")]
        Web -- "AI Chat Proxy (:9050)" --> ML
        ML <--> MySQL
        ML <--> Redis
        ML <--> MinIO
    end
```

> **Strict Boundary:** [Smart-Finance-Android](https://github.com/Niccher/Smart-Finance-Android) talks **exclusively** to Caddy (`/api/v1/*`) with Shield Bearer tokens — zero direct connections to `ml`, `mysql`, `redis`, `minio`, or ChromaDB.

---

## Tech Stack Summary

| Layer | Technology | Role |
| :--- | :--- | :--- |
| **Edge Proxy** | Caddy 2 (`caddy:2-alpine`) | Local HTTPS (`https://smartfinance.local`), routes `/` & `/api/v1/*` → `web`, `/ml/*` → `ml`, `/logs*` → `dozzle` |
| **Web & API Gateway** | PHP + CodeIgniter 4 + Shield (`web/`) | Dashboard UI, mobile API gateway, SMS decryption, multi-tenant enforcement |
| **AI / ML & Workers** | Python 3.12, FastAPI, `llama-server`, Huey, ChromaDB (`ml/`) | Local GGUF inference (`Q4_K_M`), semantic transaction search, async classification |
| **Relational DB & Cache** | MySQL 8.4 (`db_mpesa_analyzer`), Redis 7 | Canonical transaction storage, sessions (MySQL failover), LLM cache & Huey queue |
| **Object Storage** | MinIO S3 + `minio-init` | Auto-provisioned buckets (`mpesa-payloads` 90d ILM, `mpesa-backups`, `mpesa-models`, `mpesa-exports` 7d ILM) |
| **Container Logs** | Dozzle (`v8.12.2`, `:8888` / `/logs`) | Live container log stream |

---

## Local LLM (GGUF), Quantization & Frontier Models

- **Default Local Model:** `qwen2.5-1.5b-instruct-q4_k_m.gguf` (**1.5B params, `Q4_K_M` 4-bit**, ~1.1 GB disk / ~1.5–2.5 GB RAM, 16k context) — fast CPU sweet spot (~20–30 tok/s on 2–4 cores) with zero off-premise data egress.
- **Upgrading Local Models:** Swap in 3B/7B/14B GGUF models or higher precision (`Q5_K_M`, `Q6_K`, `Q8_0`) with GPU offload (`N_GPU_LAYERS`).
- **Frontier Cloud Models (Opt-In):** Set `LLM_ENGINE=external` (or `LLM_FALLBACK_ENABLED=true`) with an API key; note this sends transaction context off-premise, so keep `LLM_ENGINE=local` for 100% on-premise privacy. See [docs/services/ml.md](docs/services/ml.md).

---

## Prerequisites & Quick Start

- **Docker (Recommended):** Git, Docker Engine 24+ & Compose v2, 4 GB+ RAM (8 GB recommended for local LLM)
- **Native (Advanced):** PHP 8.4+, Composer 2, Python 3.12+, `llama-server`, MySQL 8.4, Redis 7, MinIO — see [docs/engineering/local-development.md](docs/engineering/local-development.md)

### Option 1 — Automated Pipeline with Dynamic Secret Generation (Recommended)

```bash
git clone https://github.com/Niccher/Smart-Finance-Platform.git
cd Smart-Finance-Platform
bash scripts/deploy.sh
```

On first run, `scripts/deploy.sh` writes a git-ignored `.env` (`chmod 600`) and dynamically generates:
- Unique service passwords (`<container>_YYYY_MM_DD_<8hex>` for MySQL, MinIO, Admin, ML).
- Exact 16-byte random hex keys for `MPESA_CRYPT_KEY` and `MPESA_CRYPT_IV` — copy these two values into `Smart-Finance-Android/local.properties` before compiling the Android companion app.

### Option 2 — Manual Docker Compose

```bash
cp .env.example .env   # Replace all GENERATE_ON_DEPLOY placeholders first
docker compose up --build -d
curl -f http://localhost/health && curl -f http://localhost:8002/health
docker compose down    # Stop cleanly (preserves volumes)
```

---

## Configuration & Ports Reference

| Core Surface | URL / Port | Verification |
| :--- | :--- | :--- |
| **Web Dashboard & AI Chat** | `https://smartfinance.local` / `http://localhost` (`:80`/`:443`) | Login / `/dashboard/chat` |
| **ML Swagger UI** | `http://localhost:8002/docs` (or `/ml/docs`) | OpenAPI 3.0 interactive docs |
| **MinIO Web Console** | `http://localhost:9001` (S3 API `:9000`) | Buckets & 90d/7d ILM lifecycle rules |
| **Live Container Logs** | `http://localhost:8888/logs` (or `/logs`) | Dozzle `v8.12.2` log stream |

Key environment knobs: `HOST_BIND_IP` (`127.0.0.1`), `HTTP_PORT` (`80`), `HTTPS_PORT` (`443`), `ML_MPESA_ANALYZER_API_PORT` (`8002`), `LLM_ENGINE` (`local`). Full list: [docs/user/configuration.md](docs/user/configuration.md).

---

## Verification & Testing Commands

Run these checks locally before committing or opening a pull request:

```bash
# Web (CodeIgniter 4) validation & PHPUnit
composer --working-dir=web validate --no-check-publish
cd web && ./vendor/bin/phpunit && cd ..

# ML (FastAPI / Python) lint & pytest
ruff check ml
pytest ml/tests

# Infra & documentation verification
docker compose config --quiet
python3 scripts/lint-docs.py
mkdocs build --strict
```

---

## Project Layout & Documentation Map

```text
Smart-Finance-Platform/
├── web/                  # CodeIgniter 4 dashboard, Shield auth, SMS decryption, PHPUnit
├── ml/                   # FastAPI + llama-server + Huey + ChromaDB (non-root appuser)
├── scripts/              # deploy.sh, download-models.sh, generate_synthetic_sms.py, lint-docs.py
├── docs/                 # Architecture, threat model, API contract, ADRs, user guides
├── Caddyfile             # Edge proxy routing (/, /api/v1/*, /ml/*, /logs*)
├── docker-compose.yml    # 8-container orchestration on smart-finance-network
└── AGENTS.md             # Ground-truth boundaries & commands for AI coding agents
```

| Audience | Document |
| :--- | :--- |
| **Engineers (Start Here)** | [docs/README.md](docs/README.md) · [AGENTS.md](AGENTS.md) |
| **Architecture & Scaling** | [docs/architecture/overview.md](docs/architecture/overview.md) · [docs/architecture/deployment.md](docs/architecture/deployment.md) |
| **Data, API & Threat Model** | [docs/architecture/data-and-storage.md](docs/architecture/data-and-storage.md) · [docs/api/contract.md](docs/api/contract.md) · [docs/architecture/threat-model.md](docs/architecture/threat-model.md) |
| **Paired Android Client** | [Smart-Finance-Android](https://github.com/Niccher/Smart-Finance-Android) |
| **Governance & Releases** | [CONTRIBUTING.md](CONTRIBUTING.md) · [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md) · [SECURITY.md](SECURITY.md) · [CHANGELOG.md](CHANGELOG.md) |

---

## Roadmap, Contributing & License

- **Branch Workflow:** `main` holds stable releases; **`dev`** is the active staging branch for Pull Requests.
- **License:** Released under the [Apache License 2.0](LICENSE).
