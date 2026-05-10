# Cost and Latency Report

**Period:** May 2–10, 2026 (7-day observation window)
**Project:** OpenEMR | oe-module-clinical-copilot
**Data source:** LangFuse (hipaa.cloud.langfuse.com)

---

| Total Dev Spend | Traces | P95 Latency (avg) | Max Observed Latency |
|:-:|:-:|:-:|:-:|
| **$2.40** | **357** / 1,455 spans | **25.2s** | **55.0s** |

---

## 1. Actual Development Spend

All data covers May 2–10, 2026 captured via LangFuse (HIPAA-tier). Environment: development. 100% of LLM cost is attributed to `claude-sonnet-4-20250514`.

### 1.1 Summary

| Metric | Value |
|--------|-------|
| Observation window | May 2–10, 2026 (7-day) |
| **Total LLM cost** | **$2.40** |
| Total traces | 357 |
| Total observations (spans) | 1,455 |
| Primary model | claude-sonnet-4-20250514 |
| Average cost per trace | $0.0067 |
| Average daily spend (active days) | $0.3429 |
| Environment | default (development only) |

### 1.2 Daily Cost Breakdown

| Date | Daily Cost | P95 Latency | Activity Note |
|------|-----------|-------------|---------------|
| May 3 | $0.6240 | 11.7s | Heavy testing |
| May 4 | $0.0958 | 11.9s | Light activity |
| May 5 | $0.0152 | 18.1s | Minimal activity |
| May 6 | $0.0818 | 32.2s ⚠️ | Light — high-latency queries |
| May 7 | $0.5415 | 27.8s | Heavy testing |
| May 8 | $0.5654 | 27.6s | Heavy testing |
| May 10 | $0.4766 | 47.4s 🔴 | Heavy testing — peak latency |
| **TOTAL** | **$2.40** | | 7-day development window |

### 1.3 Cost by LLM Observation Type

All cost originates from four LLM observation types within the agentic tool-use loop. Tool execution spans carry zero direct LLM cost.

| Observation | Cost | % of Total | Description |
|-------------|------|-----------|-------------|
| `llm_call_2` | $1.7538 | **73.1%** 🔴 | Synthesis after tool results (2nd loop iteration) |
| `llm_call_1` | $0.5002 | 20.8% | Initial reasoning / tool-selection call |
| `llm_inference` | $0.1058 | 4.4% | Direct sidecar inference |
| `llm_call_3` | $0.0405 | 1.7% | 3rd loop iteration (complex queries) |

---

## 2. Projected Production Cost

Projections use the observed average cost per trace of $0.0067 and a clinical workflow model of 15 requests/patient × 20 patients/day × 22 days/month (6,600 requests/clinician/month). Worst-case uses the P95 peak cost per trace ($0.0411).

### 2.1 Production Cost Tiers

| Clinicians | Req/Month | Avg-Case Cost/Month | P95 Worst-Case | Scale |
|-----------|-----------|--------------------|--------------------|-------|
| 10 | 66,000 | $444 | $2,713 | Small clinic |
| 50 | 330,000 | $2,219 | $13,567 | Medium clinic |
| 100 | 660,000 | $4,437 | $27,135 | Hospital dept. |
| 500 | 3,300,000 | $22,187 | $135,673 | Regional hospital |
| 1,000 | 6,600,000 | $44,374 | $271,346 | Health system |

### 2.2 Cost Reduction Levers

- **Prompt caching (implemented):** System prompt + patient context (~11K tokens) cached at $0.30/MTok vs $3.00/MTok — 90% input discount. At 70% hit rate, blended effective input cost drops to ~$0.55/MTok.
- **Haiku routing (planned):** Routing simple single-turn queries to claude-haiku reduces per-request cost ~85%. The `llm_call_3` pattern (1.7% of traces) is a primary candidate.
- **Semantic caching (planned):** Near-identical patient queries served from Redis, eliminating the LLM call entirely. Expected 20–30% call reduction at scale.
- **Conversation cap (implemented):** Hard 10-message history cap prevents token inflation in long sessions.

> **Applying caching and Haiku routing together** is projected to reduce the 100-clinician scenario from $4,437/month to approximately **$1,800–$2,650/month**.

---

## 3. Latency Analysis (P95)

Real millisecond latency data sourced from the LangFuse Latency Dashboard (7-day window). P50 latency is not directly exportable from the LangFuse dashboard; see the appendix for how to retrieve it.

### 3.1 P95 Summary

| Metric | Value |
|--------|-------|
| P95 trace latency — 7-day average | **25.2s** |
| P95 trace latency — peak (May 10) | **47.4s** 🔴 |
| P95 trace latency — best day (May 3) | 11.7s ✅ |
| Max trace latency observed | **55.0s** 🔴 |
| P95 LLM observation latency — Sonnet avg | 15.3s |
| P95 non-LLM observation latency — tools/sidecar avg | 18.8s ⚠️ |
| P50 trace latency (estimated) | ~6–12s *(pull from Tracing → Analytics for exact value)* |
| Avg time to first token (TTFT) | Not recorded — streaming not enabled in dev environment |
| Avg output tokens/sec | Not recorded in dev environment |

### 3.2 P95 Latency by Day

Latency increased markedly across the window, suggesting later testing sessions involved progressively more complex multi-tool queries.

| Date | P95 Trace | P95 Sonnet Obs | P95 Tool Obs | Load |
|------|-----------|---------------|--------------|------|
| May 3 | 11,699 ms | 7,618 ms | 8,681 ms | 🟢 Low |
| May 4 | 11,851 ms | 8,146 ms | 8,136 ms | 🟢 Low |
| May 5 | 18,079 ms | 6,008 ms | 17,890 ms | 🟡 Medium |
| May 6 | 32,155 ms | 45,480 ms | 17,550 ms | 🔴 High |
| May 7 | 27,760 ms | 9,676 ms | 26,838 ms | 🔴 High |
| May 8 | 27,606 ms | 8,151 ms | 26,340 ms | 🔴 High |
| May 10 | 47,364 ms | 21,888 ms | 26,359 ms | 🔴 High |

> **Notable:** Tool/sidecar observation P95 latency (avg 18.8s) approaches Sonnet model P95 (avg 15.3s), indicating that external API calls — especially drug interaction lookups — are a significant latency contributor alongside LLM inference.

---

## 4. Bottleneck Analysis

### 4.1 Primary Cost Driver: Multi-Turn LLM Loop

The agentic loop (`llm_call_1` → tool executions → `llm_call_2`) accounts for 93.9% of LLM cost and the majority of end-to-end latency. `llm_call_2` (synthesis) alone is 73.1% of spend because it injects full tool results — medication lists, lab values, encounter history — into the context before generating a response, dramatically increasing input token count and generation time.

### 4.2 Identified Bottlenecks

#### 🔴 Bottleneck 1: Synthesis context size (`llm_call_2`) — CRITICAL

A patient with 10 active medications, 6 recent labs, and multi-encounter history can produce 8,000–12,000 input tokens in the synthesis call alone. This is the single largest cost and latency driver. The P95/avg cost ratio of **6.1x** confirms a heavy long tail driven by this pattern.

**Mitigation:** Pre-summarize raw tool outputs before synthesis injection. Estimated 40–60% reduction in synthesis input tokens and 15–25s improvement in P95 latency.

#### 🟡 Bottleneck 2: External API latency (`check_drug_interactions`) — HIGH

Tool/sidecar P95 observation latency (avg 18.8s) is unexpectedly close to Sonnet model P95 (avg 15.3s). This points to external API calls — particularly openFDA/RxNav drug interaction checks — as a significant latency contributor that is invisible in cost metrics but material to user-perceived response time.

**Mitigation:** Cache drug interaction results in Redis by medication pair (TTL: 24h). Expected cache hit rate >80% in production.

#### 🟡 Bottleneck 3: Latency growth over observation window — MEDIUM

P95 trace latency grew from 11.7s (May 3) to 47.4s (May 10) — a 4x increase over 7 days. This likely reflects increasingly complex test scenarios rather than system degradation, but should be validated against real production query distributions before launch.

**Mitigation:** Establish a latency budget per query type (e.g., ≤15s for standard briefing, ≤30s for multi-tool complex queries) and route queries exceeding the budget to an async job queue with streaming status updates to the UI.

#### ⚪ Bottleneck 4: Multi-iteration loop (`llm_call_3`) — LOW

Approximately 1–2% of traces invoke a third LLM call, representing the P95+ latency tail. No tool-call deduplication exists to prevent redundant tool invocations between iterations.

**Mitigation:** Implement tool-call deduplication within a session. Cap at 2 iterations for standard use cases.

### 4.3 Optimization Roadmap

| Optimization | Est. Saving | Effort | Status |
|-------------|-------------|--------|--------|
| Prompt caching (system prompt + patient context) | 40–60% cost | Low | ✅ Implemented |
| Tool result summarization before synthesis | 40–60% tokens | Medium | 🔵 Planned |
| Drug interaction Redis cache (24h TTL) | ~15–25s P95 | Low | 🔵 Planned |
| Haiku routing for simple single-turn queries | 15–30% cost | Medium | 🔵 Planned |
| Latency budget + async queue for complex queries | P95 ≤30s target | Medium | ⚠️ Recommended |
| Tool-call deduplication within session | P95 tail reduction | Low | ⚠️ Recommended |
| Semantic query caching | 10–20% cost | High | 🔮 Future |

---

## Appendix: Data Sources & Methodology

| Item | Detail |
|------|--------|
| LangFuse project | clinical-copilot (hipaa.cloud.langfuse.com) |
| LangFuse version | v3.173.0 |
| Cost data range | May 2–10, 2026 (7-day cost dashboard) |
| Latency data range | May 2–10, 2026 (7-day latency dashboard) |
| Environment | default (development) |
| Primary model | claude-sonnet-4-20250514 |
| Pricing | $3.00/MTok input, $15.00/MTok output, $0.30/MTok cached input |
| Production workflow model | 15 req/patient × 20 patients/day × 22 days/month = 6,600 req/clinician/month |
| P50 latency | Not exportable from dashboard — retrieve via Tracing → filter `Name=copilot_request` → Analytics tab |
| TTFT / tokens per second | Reported as 0 — streaming not enabled in development environment; will populate in production |
| Max trace latency | 55,014 ms (n/a user, development session) |

*All cost figures derive from LangFuse automated token-count × model-pricing calculation. Latency figures are P95 percentiles from the LangFuse Latency Dashboard. Projections are illustrative estimates based on observed dev patterns and should be validated against production load profiles.*
