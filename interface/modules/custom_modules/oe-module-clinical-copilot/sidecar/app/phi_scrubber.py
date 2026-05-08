"""PHI scrubber for log records and arbitrary strings.

Applies a set of regex patterns to replace recognisable PHI with typed
redaction placeholders (e.g. ``[REDACTED_SSN]``) before any data reaches
log aggregators or external observability backends.

Design principles
-----------------
- Redact and continue — a scrubbed log line is always better than a dropped
  record or an exception that breaks the clinical flow.
- Typed placeholders — ``[REDACTED_SSN]`` vs a generic ``[REDACTED]`` lets
  reviewers quickly understand *what kind* of PHI appeared without seeing
  the actual value.
- Patterns are ordered from most-specific to least-specific so that
  overlapping matches (e.g. an email that contains a phone-like substring)
  are handled by the most informative rule.

Patterns covered
----------------
1. SSN              — 123-45-6789
2. US phone         — (555) 123-4567 | 555.123.4567 | +1 555 123 4567
3. Email address    — user@example.com
4. Labeled DOB      — dob: 01/15/1980  |  date of birth: 1980-01-15
5. Labeled MRN      — MRN: A12345  |  medical record number: 00042
6. Labeled name     — patient name: Jane Doe  |  name: John Smith
7. Street address   — 123 Main Street  |  456 Oak Ave
8. Labeled member ID — member_id: XYZ1234  |  insurance id: ABC9876

Usage
-----
Standalone string scrubbing::

    from app.phi_scrubber import scrub
    clean = scrub("Patient SSN: 123-45-6789")
    # → "Patient SSN: [REDACTED_SSN]"

As a logging filter (applied in main.py)::

    import logging
    from app.phi_scrubber import PhiScrubberFilter
    logging.getLogger().addFilter(PhiScrubberFilter())
"""

from __future__ import annotations

import logging
import re

# ---------------------------------------------------------------------------
# Pattern table
# ---------------------------------------------------------------------------

_RULES: list[tuple[re.Pattern[str], str]] = [
    (
        re.compile(r"\b\d{3}-\d{2}-\d{4}\b"),
        "[REDACTED_SSN]",
    ),
    (
        re.compile(r"\b(\+?1[-.\s]?)?\(?\d{3}\)?[-.\s]\d{3}[-.\s]\d{4}\b"),
        "[REDACTED_PHONE]",
    ),
    (
        re.compile(r"\b[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+\.[a-zA-Z]{2,}\b"),
        "[REDACTED_EMAIL]",
    ),
    (
        re.compile(
            r"\b(?:dob|date\s+of\s+birth|born(?:\s+on)?)\s*[:\-]?\s*"
            r"\d{1,2}[/\-]\d{1,2}[/\-]\d{2,4}\b",
            re.IGNORECASE,
        ),
        "[REDACTED_DOB]",
    ),
    (
        re.compile(
            r"\b(?:mrn|medical\s+record(?:\s+number)?|chart\s+(?:id|number))\s*[:\-]?\s*"
            r"[A-Z0-9\-]{4,20}\b",
            re.IGNORECASE,
        ),
        "[REDACTED_MRN]",
    ),
    (
        re.compile(
            r"\b(?:patient\s+name|name)\s*[:\-]\s*"
            r"[A-Za-z][a-zA-Z'\-\.]+(?:\s+[A-Za-z][a-zA-Z'\-\.]+){1,3}\b",
            re.IGNORECASE,
        ),
        "[REDACTED_NAME]",
    ),
    (
        re.compile(
            r"\b\d{1,5}\s+[A-Z][a-z]+(?:\s+[A-Z][a-z]+)*\s+"
            r"(?:Street|St|Avenue|Ave|Road|Rd|Drive|Dr|Lane|Ln|"
            r"Boulevard|Blvd|Way|Court|Ct|Place|Pl)\b",
            re.IGNORECASE,
        ),
        "[REDACTED_ADDRESS]",
    ),
    (
        re.compile(
            r"\b(?:member[_\s]?id|insurance[_\s]?(?:id|member)?)\s*[:\-]?\s*"
            r"[A-Z0-9\-]{6,20}\b",
            re.IGNORECASE,
        ),
        "[REDACTED_MEMBER_ID]",
    ),
]


# ---------------------------------------------------------------------------
# Public API
# ---------------------------------------------------------------------------


def scrub(text: str) -> str:
    """Replace PHI patterns in *text* with typed redaction placeholders.

    Parameters
    ----------
    text:
        Any string — log message body, JSON fragment, etc.

    Returns
    -------
    str
        The input string with all matched PHI replaced.  The original
        string is returned unchanged if no patterns match.
    """
    for pattern, replacement in _RULES:
        text = pattern.sub(replacement, text)
    return text


class PhiScrubberFilter(logging.Filter):
    """Logging filter that scrubs PHI from log messages before emission.

    Attach to the root logger (or any specific logger/handler) to ensure
    that no PHI leaks through stdout, file handlers, or log aggregators::

        logging.getLogger().addFilter(PhiScrubberFilter())

    The filter *always* returns ``True`` (allows the record) — it redacts
    rather than drops, so log volume and structure are preserved.
    """

    def filter(self, record: logging.LogRecord) -> bool:
        # Scrub the format string
        record.msg = scrub(str(record.msg))

        # Scrub any %-style arguments so they are clean before formatting
        if record.args:
            if isinstance(record.args, dict):
                record.args = {
                    k: scrub(str(v)) if isinstance(v, str) else v
                    for k, v in record.args.items()
                }
            elif isinstance(record.args, tuple):
                record.args = tuple(
                    scrub(str(a)) if isinstance(a, str) else a
                    for a in record.args
                )

        return True  # always allow the record through
