# Smart Finance Platform — Agent Ground Truth

## Stack & Layout
- **Role:** Unified backend platform for `Smart-Finance-Android` (CodeIgniter 4 gateway + Python FastAPI ML/ChromaDB microservice).
- **Layout:** `web/` (CodeIgniter 4), `ml/` (FastAPI + Pydantic + SQLAlchemy + Redis + ChromaDB), `Caddyfile`, `scripts/` (`deploy.sh`, `bump-version.sh`, `download-models.sh`, `generate_synthetic_sms.py`, `lint-docs.py`), `docs/` (`mkdocs.yml`).

## System Boundaries (Two-Repo Arrangement)
- **Core Services (`docker-compose.yml`):** `caddy`, `web`, `ml`, `mysql`, `redis`, `minio` (+ `minio-init`), `dozzle` on `smart-finance-network`.
- **Client Isolation:** `Smart-Finance-Android` communicates **exclusively** with WebApp `/api/v1/*` via Caddy — ZERO direct connections to `ml`, `redis`, `mysql`, `minio`, or ChromaDB.

## Verification Commands (Run Before Finishing)
- **Web (CI4):** `composer --working-dir=web validate --no-check-publish` and `cd web && ./vendor/bin/phpunit` (if tests present)
- **ML (Python):** `ruff check ml` and `pytest ml/tests` (if tests present)
- **Infra & Docs:** `docker compose config --quiet`, `python3 scripts/lint-docs.py`, `mkdocs build --strict`

## Repo-Specific Constraints
- Treat financial/SMS data as sensitive; never log raw transaction payloads or commit `.env`.
