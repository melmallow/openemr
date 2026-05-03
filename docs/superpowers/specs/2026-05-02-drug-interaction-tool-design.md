# Drug Interaction Tool Design

## Summary

Add a `check_drug_interactions` tool to the Clinical Copilot that checks pairwise drug-drug interactions for all of a patient's active medications using the NIH RxNav Interaction API. The tool follows the existing `ClinicalToolInterface` pattern and integrates into the new agentic tool-use loop architecture.

## Context

The copilot currently refuses drug interaction queries because no interaction data exists in the patient context. The ACL (`CopilotToolAcl`) and verification rule (`MedicationInteractionRule`) scaffolding already exist for a `check_drug_interactions` tool, but the tool itself was never implemented.

The copilot architecture is moving from "pre-fetch all, single LLM call" to an agentic tool-use loop where the LLM decides which tools to call. Each tool exposes a `getSchema()` method returning an Anthropic-compatible tool definition.

## Data Source

**NIH RxNav Interaction API** (free, no API key required):

1. **CUI resolution:** `GET https://rxnav.nlm.nih.gov/REST/rxcui.json?name={drugName}&search=2` — resolves a drug name to an RxNorm CUI when the medication record lacks an `rxnorm_drugcode`.
2. **Interaction lookup:** `GET https://rxnav.nlm.nih.gov/REST/interaction/list.json?rxcuis={cui1}+{cui2}+...` — returns pairwise interactions with severity, description, and source.

## Architecture

```
DrugInteractionTool (implements ClinicalToolInterface)
  ├── getName() → 'check_drug_interactions'
  ├── getSchema() → Anthropic tool schema (no input params)
  └── execute(patientUuid)
        ├── ClinicalDataService::getActiveMedications(patientUuid)
        │     → list of meds with optional rxnorm codes
        └── RxNavInteractionService::checkInteractions(medications)
              ├── resolveRxCui(drugName)  // for meds missing rxnorm codes
              └── fetchInteractionList(rxcuis)  // pairwise interaction check
                    → structured interaction results
```

## New Files

### `src/Tool/DrugInteractionTool.php`

Implements `ClinicalToolInterface`. Thin orchestrator:

- `getName()` returns `'check_drug_interactions'`
- `getSchema()` returns Anthropic tool schema with no input properties (patientUuid is injected server-side)
- `execute(patientUuid)`:
  1. Fetches active medications via `ClinicalDataService::getActiveMedications()`
  2. Extracts RxNorm CUIs from medication records; for meds missing codes, delegates to `RxNavInteractionService::resolveRxCui()` for name-based lookup
  3. If fewer than 2 CUIs resolved, returns early with empty interactions and full `medications_skipped` list
  4. Calls `RxNavInteractionService::fetchInteractionList()` with all resolved CUIs
  5. Returns structured result

### `src/Service/RxNavInteractionService.php`

Handles all RxNav API communication:

- **`resolveRxCui(string $drugName): ?string`**
  - `GET /REST/rxcui.json?name={name}&search=2`
  - Returns first `idGroup.rxnormId` match or null
  - Results cached via `CacheService` keyed by `rxnav:rxcui:{normalizedName}` (drug name to CUI mappings are stable)

- **`checkInteractions(list<array{drug: string, rxcui: string}> $medications): array`**
  - Calls `resolveRxCui()` for any medication missing an RxCUI
  - Calls `fetchInteractionList()` with all resolved CUIs
  - Returns structured result with interactions and skipped medications

- **`fetchInteractionList(list<string> $rxcuis): list<array>`** (private)
  - `GET /REST/interaction/list.json?rxcuis={cui1}+{cui2}+...`
  - Parses `fullInteractionTypeGroup` → `interactionPair` entries
  - Maps each to `{severity, drug_a, drug_b, description, source}`

**HTTP:** Uses `file_get_contents` with stream context (consistent with `AnthropicClient` pattern). Timeout: 10 seconds.

## Output Shape

```json
{
  "queried_drug": null,
  "medications_checked": ["Loratadine", "Norgestimate-ethinyl estradiol"],
  "medications_skipped": [],
  "interactions": [
    {
      "severity": "minor",
      "drug_a": "Loratadine",
      "drug_b": "Norgestimate-ethinyl estradiol",
      "description": "Concurrent use may increase plasma concentrations...",
      "source": "DrugBank"
    }
  ]
}
```

This shape aligns with what `MedicationInteractionRule` already expects (`severity`, `queried_drug`, `current_drug` fields — `current_drug` maps to `drug_b`).

## Modified Files

### `src/Service/ToolExecutor.php`

Register `DrugInteractionTool` in the constructor alongside the existing 9 tools.

### `src/Service/PatientDataPrefetcher.php`

Add `'check_drug_interactions'` to the `ALL_TOOLS` constant so pre-fetch warms the cache.

### `src/Service/PatientDataFormatter.php`

Add `'check_drug_interactions' => 'drug_interactions'` to `SECTION_MAP`.

## Already Complete (No Changes Needed)

- **`CopilotToolAcl.php`** — already maps `check_drug_interactions` to `['patients', 'rx']`
- **`MedicationInteractionRule.php`** — already checks for major-severity interactions in tool results

## Error Handling

- **RxNav timeout/failure:** Return `{"interactions": [], "error": "rxnav_unavailable", "medications_checked": [], "medications_skipped": [...]}`. Non-fatal — the LLM tells the user the check couldn't be completed.
- **No RxNorm CUIs resolved:** Return empty interactions with full `medications_skipped` list.
- **Fewer than 2 resolvable meds:** Skip interaction API call (need at least 2 for pairwise check). Return empty interactions.

## Caching

- **Tool result:** Cached by `PatientDataPrefetcher` like all other tools, keyed by `copilot:{patientUuid}:check_drug_interactions`.
- **RxCUI name lookups:** Cached by `RxNavInteractionService` via `CacheService`, keyed by `rxnav:rxcui:{normalizedName}`. Drug name to CUI mappings are stable and benefit from caching across patients sharing medications.

## Tests

- **`RxNavInteractionServiceTest`** — unit test with mocked HTTP responses for CUI resolution and interaction lookup. Covers: successful resolution, missing drug name, timeout, malformed API response.
- **`DrugInteractionToolTest`** — unit test with mocked `ClinicalDataService` and `RxNavInteractionService`. Covers: happy path, no meds, all meds skipped, service error.
- **`MedicationInteractionRule`** — verify existing test coverage handles the real output shape from this tool.
