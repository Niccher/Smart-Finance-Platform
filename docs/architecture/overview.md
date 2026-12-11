# System Architecture Overview

This document defines the C4 Context and Container boundaries for the **Smart Finance Platform** monorepo.

---

## 1. High-Level Context

The platform automates the ingestion, client-side encryption, server-side persistence, and autonomous AI enrichment of mobile money SMS notifications from Kenyan financial institutions (M-PESA, commercial banks, SACCOs, fintechs).

```mermaid
flowchart TD
  User((End User))

  subgraph Mobile Device
    App[Android App<br/>Smart-Finance-Android]
  end

  subgraph Monorepo Infrastructure: Smart-Finance-Platform
    Caddy[Caddy 2 Reverse Proxy<br/>smart-finance-caddy<br/>Ports 80 / 443]
    WebApp[Web & API Gateway<br/>web/ · smart-finance-web<br/>Internal 80 / Raw 8082]
    ML[ML Intelligence Service<br/>ml/ · smart-finance-ml<br/>Port 8002 / Internal 9050<br/>llama-server 8080 · Huey · ChromaDB]
    Redis[(Redis 7 Cache & Huey Queue<br/>smart-finance-redis<br/>Port 6379)]
    MySQL[(Shared MySQL 8.4<br/>smart-finance-mysql<br/>Port 3306)]
    MinIO[(MinIO S3 Object Store<br/>smart-finance-minio<br/>Ports 9000 / 9001)]
    Dozzle[Dozzle Live Logs<br/>smart-finance-dozzle<br/>Port 8888 /logs]
  end

  User -->|Reads SMS / Views UI / AI Chat| App
  User -->|Browser HTTPS/HTTP| Caddy
  App -->|Encrypted SMS & Chat /api/v1| Caddy
  Caddy -->|Default / & /api/v1/*| WebApp
  Caddy -->|/ml/* Proxy| ML
  Caddy -->|/logs* Stream| Dozzle
  WebApp -->|Store & Fetch SMS, Logs & Chat| MySQL
  WebApp -->|Session & Cache Acceleration| Redis
  WebApp -.->|Dynamic Session Failover| MySQL
  WebApp -->|Store Payloads & Backups SigV4| MinIO
  WebApp -->|Internal Proxy /api/v1/chat| ML
  ML -->|Poll & Single Canonical Write| MySQL
  ML -->|Huey Task Queue DB 1| Redis
  ML -->|Pull & Cache Model Weights| MinIO
  WebApp -->|Trigger Job / Rescan / Models| ML
```

---

## 2. Container Responsibilities & Monorepo Paths

| Container / Component | Monorepo Subdirectory | Runtime & Stack | Ownership & Role |
|---|---|---|---|
| **Android App** | External (`Niccher/Smart-Finance-Android`) | Kotlin 2.0, Android SDK 35, Jetpack Compose, Retrofit 2, Room FTS4, Glance Widget | Captures local SMS, encrypts with dynamic IV AES-128-CBC, streams uploads, provides home screen glance widget, pairs via QR code, and hosts real-time AI conversational finance (`ChatActivity`). |
| **Edge Proxy (`caddy`)** | Root `Caddyfile` | Caddy 2 Alpine | Terminates local TLS (`https://smartfinance.local`), handles HTTP `:80` mobile/emulator fallback, enforces security headers, and routes `/`, `/ml/*`, and `/logs*`. |
| **Web & API Gateway (`web`)** | `web/` | PHP 8.4, Apache, CodeIgniter 4, Shield | Decrypts payloads, persists raw SMS in `tbl_Sms`, stores chat dialogues in `tbl_Chat_Messages`, serves Ace Admin dashboard, handles first-user SuperAdmin onboarding, and proxies mobile AI chat requests. |
| **ML Intelligence (`ml`)** | `ml/` | Python 3.12, FastAPI, llama-server, Huey, ChromaDB | Autonomous background polling & Huey Redis task queue (`smart_finance_tasks`), known-sender dictionary lookup, LLM classification, batch extraction, ChromaDB cosine vector search (`smart_finance_transactions`), and multi-turn financial reasoning. |
| **Redis Cache (`redis`)** | Root `docker-compose.yml` | Redis 7 Alpine | In-memory session persistence, query/LLM cache, and Huey job broker (128 MB maxmemory, `allkeys-lru`, AOF enabled). Dynamic failover to MySQL sessions if Redis is unreachable. |
| **MinIO Object Store (`minio` + `minio-init`)** | Root `docker-compose.yml` | MinIO + MinIO Client (`mc`) | S3-compatible persistent storage for encrypted SMS payloads (`mpesa-payloads`, 90-day ILM), database dumps (`mpesa-backups`), GGUF neural weights (`mpesa-models`), and exports (`mpesa-exports`, 7-day ILM). |
| **Database (`mysql`)** | Root `docker-compose.yml` | MySQL 8.4 (InnoDB) | Central persistence (`db_mpesa_analyzer`) for raw SMS, classification profiles, transactions, chat history, cron telemetry, and audit jobs. |
| **Log Viewer (`dozzle`)** | Root `docker-compose.yml` | Dozzle | Real-time browser log streaming for all Docker containers via `/logs` or port `8888`. |

---

## 3. Trust Boundaries & Authentication

1. **Android Client $\to$ Caddy $\to$ WebApp API**:
   - Authenticated via SHA-256 Access Tokens (`auth_identities` table managed by Shield).
   - Payloads are encrypted client-side using dynamic IV AES-128-CBC; backend decrypts via `openssl_decrypt()`.
   - Conversational AI requests (`POST /api/v1/chat`) route through Caddy port 80/443 to WebApp, eliminating direct exposure of ML microservice port `8002` to mobile firewalls or NAT boundaries.
2. **Browser $\to$ Caddy $\to$ WebApp Dashboard**:
   - Session-cookie authenticated via CodeIgniter Shield.
   - Global CSRF token verification enabled on all mutating POST requests, with explicit CSRF exemption scoped strictly to `/api/*` REST endpoints.
3. **WebApp $\to$ ML Service**:
   - Internal Docker network communication on `http://ml:9050` (or `http://localhost:8002` natively).
   - Admin management protected by WebApp session role filtering (`admin` filter). Optional `X-Internal-Secret` header validation.
4. **ML Service $\to$ MySQL & ChromaDB**:
   - Direct MySQL connection via asynchronous SQLAlchemy engine (`asyncmy`), gated by `tbl_ML_Controls.auto_jobs_enabled`.
   - ChromaDB semantic search persists embeddings in `/models/chroma_db` (`smart_finance_transactions`, cosine HNSW) and scopes every query by `user_id` metadata filter to prevent cross-tenant leakage.
5. **High-Availability Session Resilience**:
   - WebApp checks Redis connectivity on startup. If Redis is down, CodeIgniter seamlessly fails over to MySQL table-backed sessions (`ci_sessions`), maintaining uninterrupted user authentication.
