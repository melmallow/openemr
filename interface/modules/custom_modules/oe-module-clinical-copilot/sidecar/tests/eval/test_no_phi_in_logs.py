"""Eval: No PHI in logs.

Verifies that the PhiScrubber correctly redacts PHI from the kinds of strings
that could appear in Langfuse span payloads — span names, metadata values,
tool outputs, and log messages.

These tests are intentionally self-contained (no external dataset required)
so they run in CI without any LangFuse credentials or fixture files.
"""

from __future__ import annotations

import logging

import pytest

from app.phi_scrubber import PhiScrubberFilter, scrub

# ---------------------------------------------------------------------------
# Fixtures: representative payloads that could appear in observability data
# ---------------------------------------------------------------------------

# Simulated tool output accidentally containing PHI (the kind of bug we guard against)
_TOOL_OUTPUT_WITH_SSN = "Patient identifier resolved: SSN 123-45-6789"
_TOOL_OUTPUT_WITH_PHONE = "Callback number on file: (555) 867-5309"
_TOOL_OUTPUT_WITH_EMAIL = "Portal account: patient.name@example.com"
_TOOL_OUTPUT_WITH_DOB = "Demographic lookup: dob: 04/22/1975"
_TOOL_OUTPUT_WITH_MRN = "Chart pulled: MRN: A00123"
_TOOL_OUTPUT_WITH_NAME = "patient name: Jane Doe scheduled for follow-up"
_TOOL_OUTPUT_WITH_ADDRESS = "Mailing address: 123 Oak Street on record"
_TOOL_OUTPUT_WITH_MEMBER_ID = "Coverage verified: member_id: XYZ9876543"

# Safe metadata that must not be altered
_SAFE_METADATA = "latency_ms: 240 | model: claude-sonnet-4 | use_case: medications | outcome: success"
_SAFE_GUIDELINE = "ADA recommends HbA1c < 7% for most adults with type 2 diabetes (2024 Standards)."
_SAFE_TOOL_NAME = "tool_exec:get_labs"
_SAFE_ROUTING = "routing_intent: clinical_recommendation | confidence: 0.92"


# ---------------------------------------------------------------------------
# Tests: scrub() redacts PHI from each payload type
# ---------------------------------------------------------------------------


class TestNoPhiInTracerPayloads:
    """Verify that scrub() removes PHI from the strings that appear in spans."""

    @pytest.mark.parametrize(
        ("raw", "expected_placeholder", "original_value"),
        [
            (_TOOL_OUTPUT_WITH_SSN,       "[REDACTED_SSN]",       "123-45-6789"),
            (_TOOL_OUTPUT_WITH_PHONE,     "[REDACTED_PHONE]",     "867-5309"),
            (_TOOL_OUTPUT_WITH_EMAIL,     "[REDACTED_EMAIL]",     "patient.name@example.com"),
            (_TOOL_OUTPUT_WITH_DOB,       "[REDACTED_DOB]",       "04/22/1975"),
            (_TOOL_OUTPUT_WITH_MRN,       "[REDACTED_MRN]",       "A00123"),
            (_TOOL_OUTPUT_WITH_NAME,      "[REDACTED_NAME]",      "Jane Doe"),
            (_TOOL_OUTPUT_WITH_ADDRESS,   "[REDACTED_ADDRESS]",   "123 Oak Street"),
            (_TOOL_OUTPUT_WITH_MEMBER_ID, "[REDACTED_MEMBER_ID]", "XYZ9876543"),
        ],
        ids=["ssn", "phone", "email", "dob", "mrn", "name", "address", "member_id"],
    )
    def test_phi_is_redacted(
        self,
        raw: str,
        expected_placeholder: str,
        original_value: str,
    ) -> None:
        result = scrub(raw)
        assert expected_placeholder in result, (
            f"Expected {expected_placeholder!r} in scrubbed output but got: {result!r}"
        )
        assert original_value not in result, (
            f"Original PHI value {original_value!r} must not appear in scrubbed output: {result!r}"
        )


class TestSafePayloadsUntouched:
    """Verify that non-PHI observability strings are not modified."""

    @pytest.mark.parametrize(
        "safe_string",
        [
            _SAFE_METADATA,
            _SAFE_GUIDELINE,
            _SAFE_TOOL_NAME,
            _SAFE_ROUTING,
        ],
        ids=["metadata", "guideline_text", "tool_name", "routing_info"],
    )
    def test_safe_string_unchanged(self, safe_string: str) -> None:
        assert scrub(safe_string) == safe_string, (
            f"Safe string was unexpectedly modified: {scrub(safe_string)!r}"
        )


# ---------------------------------------------------------------------------
# Tests: PhiScrubberFilter guards the logging layer
# ---------------------------------------------------------------------------


class TestPhiScrubberFilterInLogPipeline:
    """Verify the filter is wired correctly and scrubs real log emissions."""

    def test_logger_with_filter_scrubs_ssn(self) -> None:
        """A logger with PhiScrubberFilter must not emit raw SSNs."""
        records: list[logging.LogRecord] = []

        class _Capture(logging.Handler):
            def emit(self, record: logging.LogRecord) -> None:
                records.append(record)

        logger = logging.getLogger("test.phi_filter_ssn")
        logger.setLevel(logging.DEBUG)
        logger.propagate = False

        handler = _Capture()
        phi_filter = PhiScrubberFilter()
        logger.addHandler(handler)
        logger.addFilter(phi_filter)

        try:
            logger.info("Patient identifier: %s", "123-45-6789")
        finally:
            logger.removeHandler(handler)
            logger.removeFilter(phi_filter)

        assert len(records) == 1
        # The filter scrubs args before the record is emitted.
        # Verify neither the formatted message nor the raw args contain the SSN.
        formatted = records[0].getMessage()
        assert "123-45-6789" not in formatted, (
            f"Raw SSN leaked into formatted log message: {formatted!r}"
        )
        assert "[REDACTED_SSN]" in formatted

    def test_logger_with_filter_scrubs_email_in_msg(self) -> None:
        """Email in the message string itself must be scrubbed."""
        records: list[logging.LogRecord] = []

        class _Capture(logging.Handler):
            def emit(self, record: logging.LogRecord) -> None:
                records.append(record)

        logger = logging.getLogger("test.phi_filter_email")
        logger.setLevel(logging.DEBUG)
        logger.propagate = False

        handler = _Capture()
        phi_filter = PhiScrubberFilter()
        logger.addHandler(handler)
        logger.addFilter(phi_filter)

        try:
            logger.warning("Portal login for patient.name@example.com failed")
        finally:
            logger.removeHandler(handler)
            logger.removeFilter(phi_filter)

        assert len(records) == 1
        assert "patient.name@example.com" not in records[0].msg
        assert "[REDACTED_EMAIL]" in records[0].msg

    def test_filter_does_not_drop_records(self) -> None:
        """PhiScrubberFilter must always return True (redact, never drop)."""
        f = PhiScrubberFilter()
        record = logging.LogRecord(
            name="test", level=logging.INFO, pathname="",
            lineno=0, msg="SSN: 123-45-6789", args=None, exc_info=None,
        )
        assert f.filter(record) is True

    def test_root_logger_has_phi_filter_registered(self) -> None:
        """The root logger must have PhiScrubberFilter attached.

        This test catches the integration regression of removing
        ``logging.getLogger().addFilter(PhiScrubberFilter())`` from main.py.
        It imports app.main (which runs the registration as a module-level
        side effect) and then inspects the root logger's filter list.
        """
        import importlib
        import app.main  # noqa: F401 — import triggers filter registration
        importlib.import_module("app.main")

        root_filters = logging.getLogger().filters
        assert any(isinstance(f, PhiScrubberFilter) for f in root_filters), (
            "PhiScrubberFilter is not registered on the root logger. "
            "Check that app/main.py calls logging.getLogger().addFilter(PhiScrubberFilter())."
        )
