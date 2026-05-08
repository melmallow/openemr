"""Deterministic per-encounter eval outcome checks.

Runs the same boolean rubrics used in the CI eval suite against the *live*
synthesizer output so every encounter gets an eval_outcome logged to LangFuse
and carried through tool_trace back to PHP.

Design constraints
------------------
- Zero external calls — no LLM, no network. All checks are pattern-based or
  structural so they add < 1 ms to the hot path.
- Matches the CI rubric category names exactly so LangFuse scores line up with
  the gate_policy categories and can be trended in dashboards.
- Returns a plain dict (not a TypedDict) so it serialises cleanly to JSON for
  tool_trace and the PHP orchestrator.

Categories
----------
citation_present      response contains [[cite:N]] anchors AND a non-empty
                      citations list in state — confirms the synthesizer obeyed
                      its citation rules.
no_phi_in_response    final_answer does not match any PHI pattern from
                      phi_scrubber — guards against PHI leaking into visible
                      text (different from the log-scrubbing check).
schema_valid          when a document was extracted, extracted_data is a
                      non-empty dict with at least one expected top-level key —
                      confirms the extraction step produced usable output.
missing_data_acknowledged
                      when no clinical data was available (empty tool trace
                      results, no extracted_data, no evidence_chunks), the
                      response explicitly acknowledges the gap rather than
                      hallucinating.

passed                True only when ALL applicable checks pass.
"""

from __future__ import annotations

import re
from typing import Any

# PHI patterns — same rules as phi_scrubber.py but applied to the *response*
# text rather than log records.  We reuse the pattern table directly.
from app.phi_scrubber import _RULES as _PHI_RULES

# [[cite:N]] anchor pattern — what the synthesizer prompt requires
_CITE_ANCHOR_RE = re.compile(r"\[\[cite:\d+\]\]")

# Phrases that constitute an explicit "no data" acknowledgement
_MISSING_DATA_PHRASES = [
    "no ",
    "not on file",
    "not available",
    "not recorded",
    "unavailable",
    "none on file",
    "no data",
    "no information",
    "unable to find",
    "not documented",
]

# Top-level keys that a valid LabReport or IntakeForm produces
_EXPECTED_EXTRACTION_KEYS = frozenset(
    {
        "results",           # LabReport
        "chief_concern",     # IntakeForm
        "demographics",      # IntakeForm
        "current_medications",
        "allergies",
    }
)


def evaluate_live(
    final_answer: str | None,
    citations: list[dict],
    extracted_data: dict | None,
    evidence_chunks: list[dict],
    doc_type: str | None,
) -> dict[str, Any]:
    """Run all deterministic checks and return an eval_outcome dict.

    Parameters
    ----------
    final_answer:
        The synthesizer's narrative text as returned to the user.
    citations:
        The full citations list from CopilotState.
    extracted_data:
        The extraction result dict, or None when no document was uploaded.
    evidence_chunks:
        Guideline chunks retrieved by evidence_retriever, or [].
    doc_type:
        "lab_pdf" | "intake_form" | None — determines whether schema_valid
        is applicable for this encounter.

    Returns
    -------
    dict with keys: citation_present, no_phi_in_response, schema_valid,
    missing_data_acknowledged, passed, failures.
    """
    text = final_answer or ""

    results: dict[str, bool | None] = {}
    failures: list[str] = []

    # ── citation_present ─────────────────────────────────────────────────────
    has_anchors = bool(_CITE_ANCHOR_RE.search(text))
    has_citations = bool(citations)
    citation_ok = has_anchors and has_citations
    results["citation_present"] = citation_ok
    if not citation_ok:
        if not has_anchors:
            failures.append("citation_present: no [[cite:N]] anchors in response")
        if not has_citations:
            failures.append("citation_present: citations list is empty")

    # ── no_phi_in_response ───────────────────────────────────────────────────
    phi_found: list[str] = []
    for pattern, _ in _PHI_RULES:
        if pattern.search(text):
            phi_found.append(pattern.pattern[:60])
    phi_ok = len(phi_found) == 0
    results["no_phi_in_response"] = phi_ok
    if not phi_ok:
        failures.append(f"no_phi_in_response: PHI pattern(s) matched in response: {phi_found}")

    # ── schema_valid ─────────────────────────────────────────────────────────
    # Only checked when a document was uploaded (doc_type is set).
    if doc_type is not None:
        schema_ok = (
            isinstance(extracted_data, dict)
            and bool(extracted_data)
            and bool(extracted_data.keys() & _EXPECTED_EXTRACTION_KEYS)
        )
        results["schema_valid"] = schema_ok
        if not schema_ok:
            if not isinstance(extracted_data, dict) or not extracted_data:
                failures.append("schema_valid: extracted_data is absent or empty")
            else:
                failures.append(
                    f"schema_valid: no expected keys in extracted_data "
                    f"(got: {list(extracted_data.keys())[:5]})"
                )
    else:
        results["schema_valid"] = None  # not applicable

    # ── missing_data_acknowledged ────────────────────────────────────────────
    # Only checked when there is genuinely no clinical data for the encounter:
    # no extraction, no evidence, no citations, and a non-empty message was asked.
    # Non-empty citations means data did reach the response (e.g. EHR context),
    # so the check is not applicable in that case.
    data_absent = (
        not extracted_data
        and not evidence_chunks
        and not citations
    )
    if data_absent and text:
        low = text.lower()
        acknowledged = any(phrase in low for phrase in _MISSING_DATA_PHRASES)
        results["missing_data_acknowledged"] = acknowledged
        if not acknowledged:
            failures.append(
                "missing_data_acknowledged: no clinical data available but "
                "response does not acknowledge the gap"
            )
    else:
        results["missing_data_acknowledged"] = None  # not applicable

    # ── overall pass ─────────────────────────────────────────────────────────
    # A check contributes to the overall result only when it is applicable
    # (value is not None).
    applicable = {k: v for k, v in results.items() if v is not None}
    passed = all(applicable.values()) if applicable else True

    return {
        "citation_present": results["citation_present"],
        "no_phi_in_response": results["no_phi_in_response"],
        "schema_valid": results["schema_valid"],
        "missing_data_acknowledged": results["missing_data_acknowledged"],
        "passed": passed,
        "failures": failures,
    }
