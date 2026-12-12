# Container Lifecycle & Deployment Architecture — Smart Finance Platform

This document details the multi-process orchestration, container entrypoint sequence, automated deployment pipeline, and hardware parameters for the **Smart Finance Platform** infrastructure.

---

## 1. Multi-Container Infrastructure Topology

The system deploys via a unified root `docker-compose.yml` on the `smart-finance-network` bridge comprising **8 services**:

| Service Name | Container Name | Base Image / Runtime | Exposed Ports | Role & Volume Mounts |
|---|---|---|---|---|
| `caddy` | `smart-finance-caddy` | Caddy 2 Alpine | `80:80`, `443:443` | Reverse proxy (`Caddyfile`), local TLS (`smartfinance.local`), routes `/` → `web`, `/ml/*` → `ml`, `/logs*` → `dozzle`. |
| `web` | `smart-finance-web` | PHP 8.4 Apache Debian | `127.0.0.1:8082:80` | WebApp UI, REST gateway, cron daemon. Mounts `./web/app`, `./web/public`, and volume `smart-finance-web-writable`. |
| `ml` | `smart-finance-ml` | Python 3.12 slim | `127.0.0.1:8002:9050`, `127.0.0.1:8080:8080` | FastAPI microservice, Huey worker, ChromaDB vector store, and co-located `llama-server`. Mounts `./ml/app` and `./ml/models`. |
| `mysql` | `smart-finance-mysql` | MySQL 8.4 LTS | `127.0.0.1:3306:3306` | Relational database (`db_mpesa_analyzer`). Mounts persistent named volume `smart-finance-mysql-data:/var/lib/mysql`. |
| `redis` | `smart-finance-redis` | Redis 7 Alpine | `127.0.0.1:6379:6379` | In-memory session store, query cache, and Huey queue (128 MB `allkeys-lru`, AOF). Volume `smart-finance-redis-data`. |
| `minio` | `smart-finance-minio` | MinIO S3 | `127.0.0.1:9000:9000`, `9001:9001` | S3-compatible object storage & web console. Volume `smart-finance-minio-data:/data`. |
| `minio-init` | `smart-finance-minio-init` | MinIO Client (`mc`) | *(one-shot)* | Provisions S3 buckets (`mpesa-payloads`, `mpesa-backups`, `mpesa-models`, `mpesa-exports`) and ILM expiry rules (90d / 7d). |
| `dozzle` | `smart-finance-dozzle` | Dozzle | `127.0.0.1:8888:8080` | Real-time container log viewer (`DOZZLE_BASE=/logs`), read-only `/var/run/docker.sock` mount. |

---

## 2. Automated 13-Step Deployment Pipeline (`scripts/deploy.sh`)

The automated pipeline executes unattended installation, configuration, health verification, and reporting:

```mermaid
flowchart TD
  S1[1. Root Directory Verification] --> S2[2. System Hardware Check RAM & Disk]
  S2 --> S3[3. Docker & Compose Detection]
  S3 --> S4[4. Host Dynamic IP Discovery]
  S4 --> S5[5. .env Generation from Template]
  S5 --> S6[6. Container Build & Up -d]
  S6 --> S7[7. MySQL Health Polling]
  S7 --> S8[8. CodeIgniter 4 Spark Migrations]
  S8 --> S9[9. Admin Seeder Execution]
  S9 --> S10[10. WebApp HTTP Probe]
  S10 --> S11[11. ML Microservice Health Check]
  S11 --> S12[12. Redis Ping & Telemetry Validation]
  S12 --> S13[13. Status Summary & Android Setup Banner]
```

---

## 3. Web & Cron Container Lifecycle

### Debian PAM & Cron Daemon Execution
In containerized environments, Debian's default PAM configuration (`pam_loginuid.so`) causes scheduled cron jobs to fail silently. The web container resolves this on startup:
1. Reconfigures PAM via `sed -i '/session required pam_loginuid.so/c\session optional pam_loginuid.so' /etc/pam.d/cron`.
2. Dumps live container environment variables to `/etc/cron_env.sh` on container boot so cron jobs have access to database and Redis credentials.
3. Streams cron execution output directly to `/var/log/mpesa-cron.log`, accessible in real-time via the WebApp admin modal (`GET /admin/crons/daemon-log`).

---

## 4. ML Microservice Startup Sequence (`entrypoint.sh`)

```mermaid
sequenceDiagram
  autonumber
  participant Entry as entrypoint.sh
  participant Llama as llama-server (:8080)
  participant Fast as uvicorn (:9050)

  Entry->>Llama: Start in background with --model, --mlock, --n-gpu-layers 0
  loop Health Poll (up to 60 iterations, 2s sleep)
    Entry->>Llama: GET http://localhost:8080/health
    Llama-->>Entry: 200 OK (Model ready in RAM)
  end
  Entry->>Fast: exec uvicorn app.main:app --host 0.0.0.0 --port 9050
  Note over Fast: Replaces shell process with PID 1
```

### Hardware & Inference Optimization
- **CPU Pinning (`--mlock`)**: Locks model weight buffers in physical RAM, preventing paging to swap files.
- **CPU Offloading (`--n-gpu-layers 0`)**: Pure CPU inference enabled by default using OpenMP thread allocation (`libgomp1`), guaranteeing compatibility on standard VPS and local CPU servers.
- **Large Context (`--ctx-size 16384`)**: Provides token capacity for multi-turn conversational financial queries and batch transaction classification.

---

## 5. Target Capacity & Docker Scaling Strategy

Smart Finance Platform is intentionally sized for **1–20 users** (e.g., personal, family members, or a small household/group) on a single 4–8 GB RAM host, while its decoupled 8-container architecture supports clean vertical and horizontal scaling via Docker:

| Tier | User Count | Deployment Topology | Key Docker & Config Changes |
|---|---|---|---|
| **Tier 1: Household (Default)** | 1–20 users | Single host, default `docker-compose.yml` (4–8 GB RAM, 2–4 vCPU) | Default `qwen2.5-1.5b-instruct-q4_k_m.gguf` on CPU, Redis 128 MB, local ChromaDB in `/models/chroma_db`. |
| **Tier 2: Vertical Scale** | 20–100 users | Larger single host or GPU instance (16–32 GB RAM, 8+ vCPU or GPU) | Raise container CPU/RAM limits (`deploy.resources.limits`), enable GPU offloading (`N_GPU_LAYERS=35`) or switch to `LLM_ENGINE=external` (`EXTERNAL_BATCH_SIZE=100`), raise Redis `--maxmemory 512mb`, tune MySQL `innodb_buffer_pool_size`, increase Huey worker threads. |
| **Tier 3: Horizontal Scale** | 100+ users | Multi-container / cluster (Docker Swarm or Kubernetes) | Run multiple stateless `web` and `ml`/Huey worker replicas behind Caddy load balancing (`reverse_proxy web-1:80 web-2:80`), switch ChromaDB from local file mode to **ChromaDB client/server mode**, and externalize stateful tiers to managed MySQL (with read replicas), Redis Cluster, and distributed MinIO or AWS S3. |

