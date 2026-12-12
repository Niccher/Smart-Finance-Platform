# Machine Learning & Inference Handbook

This document describes the model architecture, prompt engineering strategies, and inference runtime powering financial transaction extraction.

---

## 1. Active & Supported Models

The system runs `llama.cpp` (`llama-server`) with GGUF quantized models. The default model downloaded by `scripts/download-models.sh` is **`qwen2.5-1.5b-instruct-q4_k_m.gguf`**.

### Why `Q4_K_M` Quantization Is the Default
- **Memory efficiency**: `Q4_K_M` (4-bit K-quant, medium) shrinks FP16 weights by ~75% (~1.1 GB on disk, ~1.5–2.5 GB RAM) so the full 8-container stack runs comfortably on a 4–8 GB CPU-only VPS or home server.
- **Preserved precision**: K-quantization keeps attention and output layers at higher bit-width (6-bit) while quantizing feed-forward layers to 4-bit, preserving structured JSON extraction accuracy for Kenyan M-Pesa/bank SMS formats.
- **Fast CPU throughput**: Achieves 20–30 tokens/sec on 2–4 AVX2 CPU cores with `--n-gpu-layers 0` and `--mlock`.

### Upgrading to Larger GGUF Parameters & Less Quantization

| Property | Qwen2.5 1.5B (`Q4_K_M` — Default) | Qwen2.5 3B (`Q4_K_M` / `Q5_K_M`) | Qwen2.5 7B (`Q5_K_M` / `Q6_K`) | Qwen2.5 14B (`Q6_K` / `Q8_0`) |
|----------|-----------------------------------|----------------------------------|--------------------------------|-------------------------------|
| **Parameters** | 1.54 B | 3.09 B | 7.6 B | 14.7 B |
| **File Size** | ~1.1 GB | ~2.0–2.4 GB | ~5.4–6.3 GB | ~12–15.5 GB |
| **RAM / VRAM** | ~1.5–2.5 GB | ~2.5–3.5 GB | ~7–9 GB | ~14–18 GB |
| **Context Window** | 16,384 tokens | 32,768 tokens | 32,768 tokens | 32,768 tokens |
| **Hardware** | 2–4 CPU Cores | 4+ CPU Cores / Entry GPU | 8+ Cores or 8 GB+ GPU (`N_GPU_LAYERS > 0`) | 16 GB+ GPU Recommended |
| **Benefits** | Lowest footprint, fast batch triage | Better Sheng/English chat & fewer JSON retries | High-accuracy multi-bank extraction & nuanced budgeting advice | Near-frontier local reasoning with minimal quantization loss |

**Trade-off summary**: Moving to **more parameters** (3B → 7B → 14B) primarily improves reasoning depth, multi-turn financial advice, and unfamiliar sender classification. Moving to **less quantization** (`Q4_K_M` → `Q5_K_M` → `Q6_K` → `Q8_0`) reduces subtle numerical and JSON-formatting drift at the cost of linearly higher RAM/VRAM and slower CPU token generation.

---

## 2. Frontier Cloud Models (API Key Mode)

For deployments that need frontier-class reasoning or high batch throughput (`EXTERNAL_BATCH_SIZE=100` vs. local `BATCH_SIZE=5`) without provisioning a GPU server, the ML service supports external OpenAI-compatible and native cloud providers via `ml/app/config.py`:

- **Supported providers**: OpenAI (`LLM_OPENAI_API_KEY`), Google Gemini (`LLM_GEMINI_API_KEY`), DeepSeek (`LLM_DEEPSEEK_API_KEY`), Groq (`LLM_GROQ_API_KEY`), Mistral (`LLM_MISTRAL_API_KEY`), OpenRouter (`LLM_OPENROUTER_API_KEY`), Cohere, Kimi, Nemotron, and xAI.
- **Activation**:
  - **Primary external mode**: Set `LLM_ENGINE=external`, `LLM_EXTERNAL_BASE_URL`, `LLM_EXTERNAL_MODEL`, and the provider's `LLM_*_API_KEY` in `.env` (or configure dynamically in **Admin → ML Config**, persisted in `tbl_ML_Controls`).
  - **Hybrid fallback mode**: Keep `LLM_ENGINE=local` for privacy and set `LLM_FALLBACK_ENABLED=true` with `LLM_FALLBACK_API_KEY` so cloud inference is only invoked if local `llama-server` fails.
- **Privacy boundary**: Local `llama.cpp` keeps 100% of SMS text and spending summaries on-premise. Enabling external frontier models transmits prompt context to a third-party API provider — only enable it when users consent to external API processing.

---

## 2. Model Presets & Dynamic Activation

Admins can download and activate presets directly from the WebApp:

1. **One-Click Downloads**: Pulls validated GGUF weights from Hugging Face into `models/`.
2. **Pre-Flight Validation**: Checks host disk space and RAM headroom before starting downloads.
3. **Hot Reload**: Calls `/admin/models/activate` which safely reloads `llama-server` with the selected model.

---

## 3. Two-Tier Classification Pipeline

### Tier 1: Known Dictionary (Zero-Latency)
Before contacting the LLM, the sender number or alphanumeric header is compared against:
1. `tbl_Allowed_Senders` (database allowlist).
2. Curated dictionary of 60+ Kenyan financial institutions (`app/utils/prompt_templates.py`):
   - **Mobile Money**: MPESA, Airtel Money, T-Kash
   - **Banks**: KCB, Equity, NCBA, Co-op, Absa, StanChart, I&M, Stanbic, DTB, Family Bank
   - **Fintechs & Loans**: M-Shwari, Tala, Branch, Zenka, Timiza, Hustler Fund
   - **SACCOs**: Stima SACCO, Mwalimu SACCO, Harambee, Police SACCO
   - **Government & Utilities**: KRA, eCitizen, PesaLink

Matches are classified immediately with `0.95` confidence and zero LLM latency.

### Tier 2: LLM Few-Shot Evaluation
Unknown senders are sent to the LLM with up to 10 sample messages to classify whether the sender is a financial entity, identify the category, and provide reasoning.

---

## 4. Prompt Template Versioning

Prompts are managed by `prompt_manager.py`:
- Checks `tbl_LLM_Prompts` for an active override by key (`classify_sender`, `extract_batch`).
- If none is active, falls back to the hardcoded default in `prompt_templates.py`.
- Admin API (`POST /admin/prompts`) saves new versions without overwriting historical templates.

---

## 5. Conversational Financial Intelligence (`/api/v1/chat`)

The `ml/` microservice exposes a contextual assistant endpoint for client applications:

- **Endpoint**: `POST /api/v1/chat`
- **Context Injection**: Automatically calls `fetch_user_financial_aggregation(user_id)` to inject the user's spending totals, income, and transaction counts into the system prompt.
- **Language Support**: Native support for English and Kenyan Sheng financial dialect.
- **Audit & Telemetry**: Every interaction logs latency and token usage into `tbl_LLM_Calls`.

---

## 6. Vector Search (ChromaDB) & Background Queue (Huey)

- **ChromaDB Persistent Store** (`ml/app/services/vector_store.py`):
  - Persist directory: `CHROMA_PERSIST_DIR` (default `/models/chroma_db`).
  - Collection: `smart_finance_transactions` using **cosine** distance (`{"hnsw:space": "cosine"}`).
  - Multi-tenant isolation: every semantic query filters by `where={"user_id": str(user_id)}`.
- **Huey Task Queue** (`ml/app/tasks/huey_app.py`):
  - Backed by Redis DB 1 (`REDIS_URL=redis://redis:6379/1`, queue name `smart_finance_tasks`).
  - Handles asynchronous SMS classification, vector indexing, and retry workflows without blocking FastAPI request workers.
