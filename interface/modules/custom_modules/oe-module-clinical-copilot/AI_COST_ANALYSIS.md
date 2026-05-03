# AI Cost Analysis — Clinical Co-Pilot

## Development Spend (Actual)

| Category | Monthly Cost | Notes |
|----------|-------------|-------|
| Anthropic API (Sonnet) | ~$12–18 | Dev/testing volume (~500 requests, mostly cache hits) |
| Anthropic API (Haiku) | <$1 | Eval runner + drug interaction summaries |
| openFDA / RxNav | $0 | Free public APIs (rate-limited) |
| Redis (Railway) | $0 | Bundled in Railway plan |
| LangFuse (cloud free tier) | $0 | <1K traces/month |
| **Total dev spend** | **~$15–20/mo** | Single developer, light usage |

---

## Per-Request Cost Breakdown

### LLM Chat Request (cache miss — worst case)

| Component | Tokens | Unit Cost | Cost |
|-----------|--------|-----------|------|
| System prompt (input) | ~3,000 | $3/MTok | $0.009 |
| Clinical data block (input) | ~8,000 | $3/MTok | $0.024 |
| Conversation history (input) | ~1,500 | $3/MTok | $0.0045 |
| User message (input) | ~100 | $3/MTok | $0.0003 |
| Response (output) | ~800 | $15/MTok | $0.012 |
| **Total (cache miss)** | | | **~$0.05** |

### LLM Chat Request (cache hit — typical)

Anthropic prompt caching reduces cached input tokens to ~10% cost.

| Component | Tokens | Effective Cost |
|-----------|--------|----------------|
| Cached system + data (input) | ~11,000 | $0.0033 (at $0.30/MTok) |
| Uncached (history + user msg) | ~1,600 | $0.0048 |
| Response (output) | ~800 | $0.012 |
| **Total (cache hit)** | | **~$0.02** |

### Deterministic Briefing Request

| Component | Cost |
|-----------|------|
| Anthropic API | $0.00 |
| openFDA calls (5 meds avg) | $0.00 |
| Database reads | negligible |
| **Total** | **$0.00** |

### Drug Interaction Check (Haiku, when LLM summarizes)

| Component | Tokens | Cost |
|-----------|--------|------|
| Input (label text + context) | ~4,000 | $0.004 |
| Output (summary) | ~300 | $0.006 |
| **Total** | | **~$0.01** |

---

## Projected Production Costs

### Assumptions

- Average clinician generates **15 chat messages per patient visit**
- Each clinician sees **20 patients/day**, works 22 days/month
- Initial page load triggers 1 deterministic briefing (free)
- Prompt cache hit rate: ~70% within a session (5-min TTL)
- Redis cache hit rate for tool data: ~80% within 120s window
- Blended cost per LLM request: **$0.03** (weighted cache hit/miss)

### Usage Model Per Clinician

| Action | Requests/day | LLM cost/day |
|--------|-------------|-------------|
| Briefings (deterministic) | 20 | $0.00 |
| Chat messages (LLM) | ~300 | $9.00 |
| Feedback submissions | ~10 | $0.00 |

**Cost per clinician: ~$9/day or ~$200/month**

---

## Scaling Projections

### 100 Users (Single Clinic)

| Item | Monthly Cost |
|------|-------------|
| Anthropic API | $20,000 |
| Redis (managed, single node) | $30 |
| LangFuse (self-hosted or Pro) | $0–100 |
| openFDA/RxNav (within free limits) | $0 |
| Infrastructure (Railway/AWS) | $50–150 |
| **Total** | **~$20,000–20,300** |

**Architecture (unchanged from current):**
- Single PHP application server
- Single Redis node (120s TTL sufficient)
- Shared MySQL database
- No rate limiting needed yet (100 users × 15 msgs × 20 patients = ~30K requests/day = ~0.35 RPS avg)

**Optimization opportunities:**
- Extend Redis TTL to 10–15 minutes for stable clinical data (labs, demographics)
- Pre-warm briefings on patient chart open (already implemented via `/briefing`)
- Sonnet prompt cache hit rate improves with consistent session patterns

---

### 1,000 Users (Hospital System)

| Item | Monthly Cost |
|------|-------------|
| Anthropic API | $150,000–200,000 |
| Redis (cluster, 3 nodes) | $200–500 |
| LangFuse (self-hosted) | $500 |
| openFDA/RxNav (API key required) | $0 (key removes rate cap) |
| Infrastructure (multi-AZ) | $1,000–3,000 |
| **Total** | **~$155,000–205,000** |

**Required architectural changes:**

1. **Rate limiting (critical):** Per-user and per-patient throttle at REST middleware. Without this, a single runaway client exhausts Anthropic quota for the entire org. Suggest 20 requests/min per user, 60/min per patient.

2. **Request queuing:** At ~3.5 RPS average (peak: 15–20 RPS during morning rounds), synchronous PHP workers will saturate. Add a job queue (Redis Streams or RabbitMQ) with async workers for LLM calls. Return a polling token or use SSE for streaming.

3. **Tiered model routing:** Not every message needs Sonnet. Route simple follow-ups and clarifications to Haiku (~5x cheaper). Implement a classifier (regex or lightweight model) that triages:
   - Complex clinical reasoning → Sonnet ($0.03/req)
   - Simple data lookups, greetings, clarifications → Haiku ($0.006/req)
   - Expected savings: 30–40% of requests downgraded → **~$50K–70K/mo saved**

4. **Longer Redis TTL with invalidation hooks:** Extend to 30 minutes for stable data (demographics, problem list). Use OpenEMR event hooks to invalidate on clinical data changes. Reduces redundant DB queries under load.

5. **Connection pooling:** PHP-FPM pool sizing becomes critical. Each LLM request blocks a worker for 2–5 seconds. Need 50+ workers or move to async (Swoole/ReactPHP).

6. **Anthropic Batch API for non-urgent:** Shift background tasks (eval runs, bulk summaries) to Batch API at 50% discount.

---

### 10,000 Users (Health Network)

| Item | Monthly Cost |
|------|-------------|
| Anthropic API (with optimizations) | $800,000–1,200,000 |
| Infrastructure (K8s, multi-region) | $15,000–30,000 |
| Redis (ElastiCache cluster) | $2,000–5,000 |
| Observability (self-hosted LangFuse) | $2,000–5,000 |
| Ops/SRE overhead | $20,000–40,000 |
| **Total** | **~$850,000–1,300,000** |

**Required architectural changes:**

1. **Semantic caching (high impact):** Cache LLM responses by semantic similarity of the question + patient data hash. If a clinician asks "summarize medications" for the same patient within an hour, serve cached response. Expected cache hit rate: 20–30% of LLM calls eliminated → **$200K–400K/mo saved.**

2. **Streaming responses (SSE/WebSocket):** At this scale, holding PHP workers for 3–5 seconds per request is untenable. Stream tokens to the frontend as they arrive:
   - Better UX (perceived latency drops from 3s to 200ms)
   - Frees worker threads faster
   - Enables early termination if user navigates away

3. **Multi-model orchestration:**
   - **Haiku** for triage, simple Q&A, data formatting (60% of traffic)
   - **Sonnet** for clinical reasoning, interaction analysis (35%)
   - **Opus** for complex multi-system assessments (5%, on-demand)
   - Blended cost drops from $0.03 to ~$0.012/request average

4. **Pre-computed clinical summaries:** Background job generates daily patient summaries overnight using Batch API (50% discount). Morning briefings served from pre-computed cache instead of real-time computation. Eliminates ~20 briefing requests per clinician/day from real-time load.

5. **Federated deployment:** HIPAA and data residency requirements at this scale likely mandate on-premises or VPC-hosted inference. Options:
   - AWS Bedrock (Claude) with VPC endpoints — same API, no data leaves VPC
   - Anthropic dedicated capacity (volume discount negotiation)

6. **Conversation compaction:** Instead of sending full 10-message history, use a rolling summary. Compress older messages into a ~200-token synopsis. Saves ~1,000 input tokens/request → $30K–50K/mo at scale.

7. **Horizontal scaling:** Stateless PHP workers behind load balancer. Redis cluster for session/cache. Read replicas for MySQL. Auto-scaling group tied to queue depth.

---

### 100,000 Users (National EHR Platform)

| Item | Monthly Cost |
|------|-------------|
| Anthropic API (fully optimized) | $4,000,000–7,000,000 |
| Infrastructure (multi-region K8s) | $100,000–200,000 |
| Dedicated ML/inference team | $150,000–300,000 |
| Observability + compliance | $50,000–100,000 |
| **Total** | **~$4,500,000–8,000,000** |

**Required architectural changes:**

1. **Dedicated capacity / volume pricing (critical):** At $5M+/mo, negotiate directly with Anthropic for committed-use discounts (typically 30–50% at this volume). This alone saves $1.5M–3.5M/month.

2. **Hybrid inference (fine-tuned small models):** Train a domain-specific model on the accumulated conversation data (with consent/de-identification):
   - Fine-tuned Haiku or open-source model handles 70–80% of queries
   - Sonnet/Opus reserved for complex clinical reasoning
   - Self-hosted inference (GPU cluster) amortizes to ~$0.003/request for routine queries
   - Break-even on GPU investment: ~3–4 months at this volume

3. **Intelligent routing with confidence scoring:**
   - Small classifier predicts query complexity (trained on physician feedback data from `copilot_feedback`)
   - Low-confidence responses automatically escalated to larger model
   - A/B testing framework to validate quality isn't degraded

4. **Aggressive caching stack:**
   - L1: In-process (current)
   - L2: Redis cluster with 1-hour TTL for stable data
   - L3: Semantic response cache (vector similarity, 24-hour TTL)
   - L4: Pre-computed daily summaries (Batch API overnight)
   - Target: 50–60% of requests never hit the LLM

5. **Regional deployment with data sovereignty:**
   - US, EU, APAC inference endpoints
   - Patient data never leaves region
   - Model serving via AWS Bedrock or dedicated Anthropic instances per region

6. **Async-first architecture:**
   - All LLM calls are async (event-driven, not blocking PHP workers)
   - Frontend uses WebSocket for real-time streaming
   - Priority queues: urgent clinical queries jump ahead of routine summaries
   - Circuit breakers per model endpoint with graceful degradation to deterministic mode

7. **Cost attribution and budgeting:**
   - Per-department / per-facility cost tracking via conversation metadata
   - Quota management: departments get monthly token budgets
   - Usage dashboards for administrators
   - Automated alerts when burn rate exceeds projections

---

## Cost Reduction Levers (Summary)

| Lever | Savings | Complexity | When to Implement |
|-------|---------|------------|-------------------|
| Prompt caching (already active) | ~60% on input | Done | Now |
| Deterministic briefings (already active) | 100% on briefings | Done | Now |
| Extended Redis TTL | 10–15% fewer DB calls | Low | 100 users |
| Haiku for simple queries | 30–40% overall | Medium | 1K users |
| Rate limiting | Prevents cost overruns | Medium | 1K users |
| Semantic response caching | 20–30% fewer LLM calls | High | 10K users |
| Pre-computed daily summaries | 15–20% fewer real-time calls | Medium | 10K users |
| Conversation compaction | 10–15% input savings | Low | 10K users |
| Streaming (SSE) | Infra savings (not token) | Medium | 10K users |
| Volume discount (Anthropic) | 30–50% on API cost | Negotiation | 10K+ users |
| Fine-tuned small models | 70–80% on routed traffic | Very High | 100K users |
| Self-hosted inference | Fixed cost vs. per-token | Very High | 100K users |

---

## Key Risks

| Risk | Impact | Mitigation |
|------|--------|------------|
| Anthropic pricing changes | Direct cost impact | Multi-provider abstraction layer; evaluate AWS Bedrock |
| openFDA rate limit hit (40 req/min no key) | Drug interactions unavailable | Register for API key (removes limit); cache aggressively |
| Prompt cache misses spike | 3x input cost increase | Monitor cache hit rate; keep system prompts stable |
| Unbounded usage (no rate limits) | Budget overrun | Implement per-user throttling before 1K users |
| Token inflation from long conversations | Gradual cost creep | Conversation compaction; hard cap at 10 messages (already implemented) |
| Model deprecation | Forced migration | Pin model versions; test against new releases in eval suite |

---

## Monitoring Recommendations

Track these metrics from day one (available via `copilot_messages` table and LangFuse):

- **Cost per conversation** (sum of `tokens_input` × rate + `tokens_output` × rate)
- **Cache hit rate** (Redis hits / total tool fetches)
- **Prompt cache hit rate** (from Anthropic response headers)
- **Deterministic vs. LLM request ratio**
- **P95 latency** (from `latency_ms` column)
- **Feedback scores** (from `copilot_feedback` — low scores on expensive requests = waste)
- **Tokens per message trend** (detect prompt bloat early)
