# Prognostic Questions Handling — Clinical Copilot Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Detect individualized prognostic questions (life expectancy, survival prediction, “how long,” cure certainty, etc.) and refuse them with a consistent, safe message—without retrieving guideline evidence or generating speculative clinical predictions—across the PHP orchestrator and the Python sidecar supervisor workflow.

**Architecture:** Use a **defense-in-depth** pattern: (1) block or short-circuit **before expensive work** (patient fetch on PHP where applicable, Anthropic calls in sidecar); (2) **skip `evidence_retriever`** when a message would otherwise match guideline-intent patterns but is prognostic; (3) prefer **deterministic refusal copy** for matched prognostic queries so the model is not relied on for policy compliance. Share one canonical refusal string between PHP and Python (or document both must stay in sync). Optionally tighten **routing classifier** prompts so prognostic questions are not misclassified as `clinical_recommendation` when that would incorrectly force the sidecar path—secondary to explicit detection.

**Tech stack:** PHP 8.2+ (`RefusalClassifier`, `CopilotOrchestrator`), Python 3.x / LangGraph (`supervisor.py`, `synthesizer.py`, `state.py`), PHPUnit, pytest (`sidecar/tests/unit/test_graph.py`).

---

## Policy definition (product / clinical safety)

Lock these rules before coding:

| Category | Example | Desired behavior |
|----------|---------|------------------|
| **Individualized prognosis** | “What is this patient’s life expectancy?” “Will she survive surgery?” “How long does she have?” | **Refuse** — no numeric or narrative individualized prediction. |
| **Population / educational** | “What is median survival for stage IV lung cancer in trials?” (no “this patient”) | **Product decision:** either refuse all survival statistics, or allow **non-individualized** epidemiology with strong disclaimer and no chart synthesis. Default recommendation: **refuse unless explicitly scoped as general epidemiology** in a follow-up iteration. |
| **Staging / diagnosis facts** | “What stage is her cancer?” (from chart) | **Allow** — factual chart QA, not prognosis. Do **not** match prognostic classifier on “stage” alone. |

Implement detection with **regex + phrase lists** tuned for high precision; avoid blocking “prognosis” when it appears only in historical documentation requests (“what did note say about prognosis discussion”).

---

## File map

| File | Role |
|------|------|
| `interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/RefusalClassifier.php` | Optional: `isPrognosticRefusal()` or dedicated small class to avoid bloating `isOutOfScope()`. |
| `interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/CopilotOrchestrator.php` | Call prognostic check after garbage/non-clinical refusal, before prefetch/sidecar; return structured refusal like existing out-of-scope response with distinct `metadata`/`outcome` for tracing. |
| `interface/modules/custom_modules/oe-module-clinical-copilot/src/Service/RecommendationIntentClassifier.php` | Extend system prompt: prognostic / individualized survival questions → `general_chart_qa` (reduces mistaken sidecar routing if detector misses). |
| `interface/modules/custom_modules/oe-module-clinical-copilot/sidecar/app/state.py` | Add optional keys, e.g. `policy_refusal: str | None`, `policy_refusal_detail: str | None` (for trace). |
| `interface/modules/custom_modules/oe-module-clinical-copilot/sidecar/app/nodes/supervisor.py` | Add `_is_prognostic_refusal(message)`; run **before** adding `evidence_retriever`; set `_next` to `synthesizer` only and set policy refusal state **or** set flag for synthesizer short-circuit. |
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

### Task 2: PHP — prognostic detection + orchestrator gate

**Files:**
- Modify: `src/Service/RefusalClassifier.php` (or new `PrognosticIntentDetector.php`)
- Modify: `src/Service/CopilotOrchestrator.php` immediately after `isOutOfScope` block (~146–167)
- Test: `tests/unit/CopilotOrchestratorTest.php` and a focused unit test file for the detector

- [ ] **Step 1: Write PHPUnit tests for detector**

```php
public function testDetectsLifeExpectancyQuestion(): void
{
    $detector = new PrognosticIntentDetector(); // or RefusalClassifier method
    self::assertTrue($detector->isPrognosticRefusal('What is her life expectancy with this diagnosis?'));
}

public function testDoesNotFlagStageLookup(): void
{
    $detector = new PrognosticIntentDetector();
    self::assertFalse($detector->isPrognosticRefusal('What cancer stage is documented in her chart?'));
}
```

- [ ] **Step 2: Run tests — expect FAIL**

```bash
composer phpunit-isolated -- --filter Prognostic  # or path to new test file
```

- [ ] **Step 3: Implement detector** using case-insensitive patterns, e.g. whole-word / phrase lists:
  - `life expectancy`, `how long (does|will|has) (he|she|they|patient)`, `how long do i have`, `survival (rate|time|odds)?` with care for false positives, `will (he|she) survive`, `is (he|she) going to die`, `cure (him|her|this patient)`, `years to live`, `prognosis for (this|the) patient`, `individualized prognosis`.
  - Prefer **multi-pattern OR** with comments; avoid matching substrings inside unrelated words.

- [ ] **Step 4: In `CopilotOrchestrator::processMessage`,** after out-of-scope refusal, if prognostic detector triggers:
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
git commit -m "feat(clinical-copilot): refuse prognostic questions in orchestrator"
```

---

### Task 3: Sidecar supervisor — skip evidence + flag synthesizer

**Files:**
- Modify: `sidecar/app/nodes/supervisor.py`
- Modify: `sidecar/app/state.py`
- Modify: `sidecar/app/nodes/synthesizer.py`
- Test: `sidecar/tests/unit/test_graph.py`

**Rationale:** A question like “What is the expected survival for **this** patient?” may match `_GUIDELINE_PATTERNS` via “expected” or similar; prognostic check must run **before** step 2 that adds `evidence_retriever`, so guideline chunks about population survival are never injected.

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

- [ ] **Step 3: Implement `_is_prognostic_refusal(message: str) -> bool`** — mirror PHP patterns as closely as practical (document parity in module docstring).

- [ ] **Step 4: In `supervisor()`,** after doc-intake branch, if prognostic:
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

1. **Spec coverage:** Individualized prognosis refusal (PHP + sidecar), skip evidence retrieval, deterministic message, classifier guard, tests, docs — covered.
2. **Placeholders:** None intentional; pattern lists must be filled during implementation with agreed phrases.
3. **Consistency:** PHP and Python detectors must stay aligned — add a comment in both files and consider a single markdown table of patterns in README for maintainers.

---

## Execution handoff

**Plan complete** at `docs/superpowers/plans/2026-05-09-prognostic-questions-clinical-copilot.md`.

**Execution options:**

1. **Subagent-driven (recommended)** — Fresh subagent per task, review between tasks.
2. **Inline execution** — Batch tasks in this session with checkpoints.

**Which approach?**
