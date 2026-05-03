# Single-Call "Fat Context" Architecture

**Date:** 2026-05-02
**Module:** oe-module-clinical-copilot
**Goal:** Reduce end-to-end latency from ~12s to ~3-5s while keeping LLM-driven tool selection.

## Problem

The current agentic loop requires 2 sequential LLM round-trips per query:

1. LLM call #1 (~4-6s): User message + tool specs → LLM returns `tool_use` blocks
2. Tool execution (~50-200ms): Fetch patient data from DB
3. LLM call #2 (~4-6s): Tool results → LLM generates final response
4. Verification (~50ms): Source attribution + domain rules

Total: ~8-12s, exceeding the <8s requirement (ideal: 2-3s).

## Solution

Replace the 2-call agentic loop with a single LLM call. Pre-fetch all clinical
data, inject it as structured context, and let the LLM decide which sections to
reference in its response.

## Request Flow

```
User message arrives
  → Refusal classifier (existing, blocks out-of-scope queries)
  → Pre-fetch all 9 tools in parallel (Redis cache or DB, ~5-200ms)
  → Build prompt: system + patient data block + conversation history + user message
  → Single LLM call (~2-4s)
  → Parse citation tags from response
  → Simplified verification (data-presence check + domain rules)
  → Return response

Expected total: ~3-5s
```

## Data Pre-Fetch Layer

The orchestrator calls all 9 tools in parallel on every request. Results are
cached in Redis.

- **Cache key:** `copilot:{patientUuid}:{toolName}`
- **TTL:** 120 seconds
- **First message:** ~100-200ms (parallel DB queries)
- **Follow-up messages:** ~5-10ms (Redis hits)
- **Redis unavailable:** Falls through to DB (no failure mode)

### Data Block Format

Injected into the prompt as labeled sections:

```
[PATIENT_DATA:demographics]
Name: John Smith, DOB: 1958-03-15, ...

[PATIENT_DATA:medications]
1. Metformin 1000mg BID — active since 2023-01-10
2. Lisinopril 20mg daily — active since 2022-06-01
...

[PATIENT_DATA:labs]
2024-12-01: HbA1c 7.2% (ref 4.0-5.6), Creatinine 1.1 mg/dL (ref 0.7-1.3)
...

[PATIENT_DATA:vitals]
...

[PATIENT_DATA:allergies]
...

[PATIENT_DATA:problems]
...

[PATIENT_DATA:encounters]
...

[PATIENT_DATA:immunizations]
...

[PATIENT_DATA:preventive_care_gaps]
...
```

## System Prompt

```
You are Clinical Co-Pilot inside OpenEMR. The patient's clinical data is provided
below in labeled sections. Use ONLY data from these sections to answer the user's question.

INSTRUCTIONS:
- Reference only sections relevant to the query. Ignore irrelevant sections.
- Never invent, guess, or extrapolate clinical facts beyond what is provided.
- Do not diagnose, prescribe, or make treatment decisions.
- If the data does not contain enough information to answer, say so.
- Keep answers concise and well-organised.

CITATION RULES:
- When you reference data from a section, cite it inline using the section tag.
  Example: "Metformin 1000mg BID [medications]" or "HbA1c 7.2% [labs]"
- You may cite multiple sections in one response.
- Only cite sections you actually used.

DATA PRESENTATION RULES:
- Present lab values, vitals, and findings factually with reference ranges.
- Do NOT add urgency language such as "requires immediate attention", "critically
  elevated", "dangerously low", or similar phrases.
- Do NOT use diagnostic or judgement adjectives such as "concerning", "worrying",
  "alarming", "significant", "serious", or "remarkable". State objective facts only.
- Do NOT characterise findings as normal or abnormal beyond stating whether a value
  falls inside or outside the reference range.
- Do NOT include a "Clinical Note" or "Assessment" section. The clinician interprets.
- State direction and magnitude of trends only (e.g. "Creatinine: 1.9 → 2.1 → 2.3
  mg/dL over six months"), not what the trend might mean.
```

## Citation Parsing

The LLM cites sources using inline bracket tags: `[medications]`, `[labs]`,
`[vitals]`, etc. The orchestrator parses these from the response to build
`tool_calls` and `citations` metadata (same structure the frontend expects).

Parsing logic:
- Regex: `/\[(demographics|medications|labs|vitals|allergies|problems|encounters|immunizations|preventive_care_gaps)\]/`
- Deduplicate matches → list of referenced tools
- Map to `tool_calls` array with source: `'llm_citation'`

## Simplified Verification

Since all source data is pre-fetched and in-memory, verification becomes a
data-presence check.

**What it checks:**
- Parse factual claims from the LLM response (values, dates, medication names)
- Confirm each claim exists in the corresponding pre-fetched tool data
- Run domain rules (vital sign ranges, lab ranges, date consistency) — unchanged

**Simplified logic:**
- Citation tags tell you which section to check against
- If a claim isn't in the pre-fetched data → hallucination → `failed`
- Domain rule violation → `failed`
- Otherwise → `passed`

**Status is binary:** `passed` or `failed` (no more `partial`).

## Deterministic Fallback

When LLM credentials are unavailable:

1. Pre-fetch all tool data (same path)
2. Format using `ResponseFormatter` (structured text output of all data)
3. Skip citation parsing and verification
4. Return with `model: "deterministic"` in metadata

No keyword-based tool selection — dumps all available data, formatted.

## Conversation History

- **Current turn:** Fresh pre-fetched data block always included
- **Prior turns:** Plain user/assistant text only (no data blocks repeated)
- **Cap:** Last 10 turns (existing limit)

Message structure:
```
system: [system prompt]
[patient data block — fresh, current turn only]
messages:
  - user: "What medications are they on?"
  - assistant: "The patient is taking Metformin 1000mg BID [medications]..."
  - user: "Any recent labs?"   ← current message
```

If data changes mid-conversation (e.g., clinician adds a med), the next
response reflects it via refreshed cache.

## Drug Interactions

Folded into the single LLM call. The `[medications]` section provides the full
active medication list. For queries like "Can they take ibuprofen?", the LLM
uses its training knowledge to identify relevant interaction pairs.

The `DrugInteractionService` (separate LLM call) is removed.

## What Gets Removed

- Agentic tool-use loop (`tool_use` / `tool_result` multi-turn message passing)
- `pickTools()` keyword matcher
- `DrugInteractionService` class
- `isFocusedQuery()` model routing
- `partial` verification status

## What Stays

- `ToolExecutor` — still fetches data, just all tools at once
- `ToolSpecRegistry` — repurposed to enumerate which tools to pre-fetch
- `CacheService` (Redis)
- `DomainRulesEngine`
- `SourceAttributionChecker` — simplified to data-presence checks
- Tracing/observability (LangFuse/LangSmith)
- `RefusalClassifier` (runs before any data fetch)
- Prompt caching (`cache_control` on system block)

## Latency Budget

| Phase | Time |
|-------|------|
| Refusal classifier | <10ms |
| Data pre-fetch (Redis hit) | ~5-10ms |
| Data pre-fetch (DB, first msg) | ~100-200ms |
| LLM call (single) | ~2-4s |
| Citation parsing | <5ms |
| Verification | ~20-50ms |
| **Total (cached)** | **~2.5-4.5s** |
| **Total (cold)** | **~3-5s** |
