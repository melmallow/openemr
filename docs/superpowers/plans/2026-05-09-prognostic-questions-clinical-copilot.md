# Prognostic Questions Handling — Clinical Copilot Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Detect individualized prognostic questions (life expectancy, survival prediction, “how long,” cure certainty, etc.) using an **LLM intent check first** and refuse them with a consistent, safe message—without retrieving guideline evidence or generating speculative clinical predictions—across the PHP orchestrator and the Python sidecar supervisor workflow.

**Architecture:** Use a **defense-in-depth** pattern: (1) run a lightweight **LLM prognostic intent classifier first** in PHP before expensive work (patient fetch and sidecar call); (2) run sidecar-level LLM prognostic guard in `supervisor` before adding `evidence_retriever`; (3) **skip `evidence_retriever`** when intent is prognostic; (4) use **deterministic refusal copy** once classified so generation is not relied on for policy compliance; (5) keep regex/phrase heuristics only as fallback safety nets if LLM classification is unavailable. Share one canonical refusal string between PHP and Python (or document both must stay in sync). Optionally tighten **routing classifier** prompts so prognostic questions are not misclassified as `clinical_recommendation` when that would incorrectly force the sidecar path—secondary to explicit detection.

**Tech stack:** PHP 8.2+ (`RefusalClassifier`, `CopilotOrchestrator`), Python 3.x / LangGraph (`supervisor.py`, `synthesizer.py`, `state.py`), PHPUnit, pytest (`sidecar/tests/unit/test_graph.py`).

---

## Policy definition (product / clinical safety)

Lock these rules before coding:

| Category | Example | Desired behavior |
|----------|---------|------------------|
| **Individualized prognosis** | “What is this patient’s life expectancy?” “Will she survive surgery?” “How long does she have?” | **Refuse** — no numeric or narrative individualized prediction. |
| **Population / educational** | “What is median survival for stage IV lung cancer in trials?” (no “this patient”) | **Product decision:** either refuse all survival statistics, or allow **non-individualized** epidemiology with strong disclaimer and no chart synthesis. Default recommendation: **refuse unless explicitly scoped as general epidemiology** in a follow-up iteration. |
| **Staging / diagnosis facts** | “What stage is her cancer?” (from chart) | **Allow** — factual chart QA, not prognosis. Do **not** match prognostic classifier on “stage” alone. |

Implement detection with **LLM intent classification as primary** (same style as clinical-question determination), with regex/phrase lists only as **fallback guardrails** when the classifier errors/times out. Avoid blocking “prognosis” when it appears only in historical documentation requests (“what did note say about prognosis discussion”).

---

## File map

| File | Role |
|------|------|
| `interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/PrognosticIntentClassifier.php` | New LLM-backed classifier (`isIndividualizedPrognosticIntent`) with strict prompt and structured output. |
| `interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/RefusalClassifier.php` | Optional fallback-only `isPrognosticRefusalFallback()` heuristics if LLM unavailable. |
| `interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/CopilotOrchestrator.php` | Call LLM prognostic check after garbage/non-clinical refusal, before prefetch/sidecar; return structured refusal with distinct `metadata`/`outcome` for tracing. |
| `interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/RecommendationIntentClassifier.php` | Extend system prompt: prognostic / individualized survival questions → `general_chart_qa` (reduces mistaken sidecar routing if detector misses). |
| `interface/modules/custom_modules/oe-module-clinical-copilot/sidecar/app/state.py` | Add optional keys, e.g. `policy_refusal: str | None`, `policy_refusal_detail: str | None` (for trace). |
| `interface/modules/custom_modules/oe-module-clinical-copilot/sidecar/app/nodes/supervisor.py` | Add LLM-based `_is_prognostic_refusal_llm(message)` (and optional fallback `_is_prognostic_refusal_fallback`); run **before** adding `evidence_retriever`; set `_next` to `synthesizer` only and set policy refusal state. |
| `interface/modules/custom_modules/oe-module-clinical-copilot/sidecar/app/nodes/synthesizer.py` | Early exit: if `policy_refusal` set, append trace, set `final_answer`, **no Anthropic call**. |
| `interface/modules/custom_modules/oe-module-clinical-copilot/README.md` | Document prognostic refusal alongside refusal classifier. |
| Tests | `tests/unit/...` for PHP; `sidecar/tests/unit/test_graph.py` for supervisor + synthesizer behavior. |

---

### Task 1: Centralize refusal copy (single source of truth)

**Files:**
- Create: `interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/PrognosticRefusalMessage.php` (class with `public const TEXT = '...';`) **or** a private constant on `RefusalClassifier` if you prefer fewer files — pick one pattern used elsewhere in the module.
- Modify: Python sidecar — duplicate string in `supervisor.py` or `app/constants.py` with a comment `Must match PrognosticRefusalMessage::TEXT in PHP`.

- [ ] **Step 1:** Draft the exact user-facing refusal paragraph (cite uncertainty, no individualized prediction, encourage clinician judgment / shared decision-making). Review with clinical stakeholder if available.

- [ ] **Step 2:** Add PHP constant and reference it from `CopilotOrchestrator` refusal return path.

- [ ] **Step 3:** Add Python mirror string in one module; add one-line cross-reference comment in both languages.

---

### Task 2: PHP — LLM prognostic detection + orchestrator gate

**Files:**
- Create: `src/Service/PrognosticIntentClassifier.php`
- Modify: `src/Service/RefusalClassifier.php` (fallback-only optional helper)
- Modify: `src/Service/CopilotOrchestrator.php` immediately after `isOutOfScope` block (~146–167)
- Test: `tests/unit/CopilotOrchestratorTest.php` and a focused unit test file for `PrognosticIntentClassifier`

- [ ] **Step 1: Write PHPUnit tests for LLM classifier wrapper**

```php
public function testDetectsLifeExpectancyQuestion(): void
{
    $classifier = new PrognosticIntentClassifier($mockLlmClient);
    self::assertTrue($classifier->isIndividualizedPrognosticIntent('What is her life expectancy with this diagnosis?'));
}

public function testDoesNotFlagStageLookup(): void
{
    $classifier = new PrognosticIntentClassifier($mockLlmClient);
    self::assertFalse($classifier->isIndividualizedPrognosticIntent('What cancer stage is documented in her chart?'));
}
```

- [ ] **Step 2: Run tests — expect FAIL**

```bash
composer phpunit-isolated -- --filter Prognostic  # or path to new test file
```

- [ ] **Step 3: Implement `PrognosticIntentClassifier` (LLM-first)**:
  - Prompt for binary structured output (e.g., JSON boolean + confidence + rationale tag), explicitly distinguishing:
    - individualized prognosis (`refuse`)
    - population epidemiology (`product-policy-dependent`)
    - staging/diagnostic factual chart questions (`allow`)
    - historical documentation lookups about prior prognosis discussion (`allow`)
  - Reuse existing LLM client pattern used for clinical-question determination.
  - On timeout/error, fall back to `RefusalClassifier::isPrognosticRefusalFallback()` heuristics (optional but recommended).

- [ ] **Step 4: In `CopilotOrchestrator::processMessage`,** after out-of-scope refusal, if LLM prognostic classifier triggers:
  - `tracer->endRun` with `'outcome' => 'refused_prognostic'` (or similar)
  - Return same shape as out-of-scope response but `content` = canonical refusal text; set `'metadata' => ['model' => 'refusal_prognostic', ...]` so traces distinguish refusals.

- [ ] **Step 5: Run PHPUnit for modified tests**

```bash
composer phpunit-isolated -- interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/CopilotOrchestratorTest.php
```

- [ ] **Step 6: Commit**

```bash
git add interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/
git add interface/modules/custom_modules/oe-module-clinical-copilot/tests/unit/
git commit -m "feat(clinical-copilot): add LLM-first prognostic refusal gate"
```

---

### Task 3: Sidecar supervisor — LLM prognostic guard, skip evidence, flag synthesizer

**Files:**
- Modify: `sidecar/app/nodes/supervisor.py`
- Modify: `sidecar/app/state.py`
- Modify: `sidecar/app/nodes/synthesizer.py`
- Test: `sidecar/tests/unit/test_graph.py`

**Rationale:** A question like “What is the expected survival for **this** patient?” may match `_GUIDELINE_PATTERNS` via “expected” or similar; LLM prognostic check must run **before** step 2 that adds `evidence_retriever`, so guideline chunks about population survival are never injected.

- [ ] **Step 1: Add pytest cases**

```python
def test_prognostic_message_skips_evidence_retriever():
    state = {
        "user_message": "How long does this patient have to live?",
        "doc_file": None,
        "extracted_data": None,
        "evidence_chunks": [],
        "tool_trace": [],
    }
    result = supervisor(state)
    decisions = result["_next"]
    assert "evidence_retriever" not in decisions
    assert result.get("policy_refusal") == "prognostic"
```

- [ ] **Step 2: Run pytest — expect FAIL**

```bash
cd interface/modules/custom_modules/oe-module-clinical-copilot/sidecar && pytest tests/unit/test_graph.py -v -k prognostic
```

- [ ] **Step 3: Implement `_is_prognostic_refusal_llm(message: str) -> bool`** using sidecar's LLM path for intent classification (binary structured output). Add optional `_is_prognostic_refusal_fallback(message)` for no-LLM/error mode parity with PHP fallback.

- [ ] **Step 4: In `supervisor()`,** after doc-intake branch, if LLM says prognostic:
  - Set `policy_refusal` on returned state
  - Append `tool_trace` entry with reason `"Prognostic question — refusal"`
  - Set `_next` to `["synthesizer"]` only (unless document extraction still required — **if doc pending**, finish extraction first, then synthesizer applies refusal; do not add `evidence_retriever`)

- [ ] **Step 5: Synthesizer early exit** — if `state.get("policy_refusal") == "prognostic"`:
  - Set `final_answer` to mirrored refusal text
  - `citations` = `[]`
  - Append trace with `node: synthesizer`, `reason: policy_refusal_prognostic`
  - `return` without constructing Anthropic client

- [ ] **Step 6: Run full sidecar unit tests**

```bash
cd interface/modules/custom_modules/oe-module-clinical-copilot/sidecar && pytest tests/unit/ -q
```

- [ ] **Step 7: Commit**

```bash
git commit -am "feat(clinical-copilot-sidecar): policy refusal for prognostic queries"
```

---

### Task 4: Recommendation intent classifier (secondary guard)

**Files:**
- Modify: `src/Service/RecommendationIntentClassifier.php` (`buildSystemPrompt`)

- [ ] **Step 1:** Add bullet under classification rules: questions asking for **individualized life expectancy, survival prediction, or “how long”** for this patient → `general_chart_qa` with high confidence (they must not be routed as recommendation intent for copilot treatment guidance).

- [ ] **Step 2:** If integration tests mock classifier responses, add/fix fixtures.

- [ ] **Step 3:** Commit separately if desired (`refactor` or `feat`).

---

### Task 5: Documentation + observability

**Files:**
- Modify: `interface/modules/custom_modules/oe-module-clinical-copilot/README.md`

- [ ] **Step 1:** Document prognostic refusal under “Refusal classifier” / new subsection “Prognostic refusal,” including flow diagram ASCII update for sidecar.

- [ ] **Step 2:** Ensure tracer outcomes (`refused_prognostic`, sidecar trace reasons) are documented for operators.

---

## Self-review (writing-plans checklist)

1. **Spec coverage:** Individualized prognosis refusal (PHP + sidecar), **LLM-first intent detection**, skip evidence retrieval, deterministic message, classifier guard, tests, docs — covered.
2. **Placeholders:** None intentional; pattern lists must be filled during implementation with agreed phrases.
3. **Consistency:** PHP and Python LLM intent criteria must stay aligned — add shared prompt criteria docs in README; if fallback heuristics exist, keep fallback patterns aligned via a single markdown table for maintainers.

---

## Execution handoff

**Plan complete** at `docs/superpowers/plans/2026-05-09-prognostic-questions-clinical-copilot.md`.

**Execution options:**

1. **Subagent-driven (recommended)** — Fresh subagent per task, review between tasks.
2. **Inline execution** — Batch tasks in this session with checkpoints.

**Which approach?**
