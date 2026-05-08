"""Unit tests for app.phi_scrubber — scrub() and PhiScrubberFilter."""

from __future__ import annotations

import logging

import pytest

from app.phi_scrubber import PhiScrubberFilter, scrub


# ===========================================================================
# Pattern: SSN
# ===========================================================================


class TestSsnPattern:
    def test_ssn_inline(self) -> None:
        assert scrub("Patient SSN: 123-45-6789 on file.") == "Patient SSN: [REDACTED_SSN] on file."

    def test_ssn_alone(self) -> None:
        assert scrub("123-45-6789") == "[REDACTED_SSN]"

    def test_ssn_not_triggered_by_partial(self) -> None:
        # A 3-digit code alone should not be redacted as an SSN
        result = scrub("Code: 123-45")
        assert "[REDACTED_SSN]" not in result


# ===========================================================================
# Pattern: Phone
# ===========================================================================


class TestPhonePattern:
    def test_phone_parenthesis_format(self) -> None:
        result = scrub("Call (555) 123-4567 to confirm.")
        assert "[REDACTED_PHONE]" in result
        assert "123-4567" not in result

    def test_phone_dot_format(self) -> None:
        assert scrub("555.123.4567") == "[REDACTED_PHONE]"

    def test_phone_plus_one(self) -> None:
        result = scrub("+1 800 555-1212")
        assert "[REDACTED_PHONE]" in result

    def test_phone_dash_format(self) -> None:
        assert scrub("555-867-5309") == "[REDACTED_PHONE]"


# ===========================================================================
# Pattern: Email
# ===========================================================================


class TestEmailPattern:
    def test_email_inline(self) -> None:
        result = scrub("Contact patient at john.doe@example.com for follow-up.")
        assert "[REDACTED_EMAIL]" in result
        assert "john.doe@example.com" not in result

    def test_email_alone(self) -> None:
        assert scrub("jane_smith@hospital.org") == "[REDACTED_EMAIL]"

    def test_email_subdomain(self) -> None:
        assert scrub("admin@mail.clinic.example.com") == "[REDACTED_EMAIL]"


# ===========================================================================
# Pattern: Labeled DOB
# ===========================================================================


class TestDobPattern:
    def test_dob_label_slash_format(self) -> None:
        result = scrub("dob: 01/15/1980")
        assert "[REDACTED_DOB]" in result
        assert "01/15/1980" not in result

    def test_date_of_birth_label(self) -> None:
        result = scrub("Date of birth: 12-19-1983")
        assert "[REDACTED_DOB]" in result

    def test_born_on_label(self) -> None:
        result = scrub("born on: 04/22/1975")
        assert "[REDACTED_DOB]" in result

    def test_unlabeled_date_not_redacted(self) -> None:
        # A bare date without a DOB label should not be redacted
        result = scrub("Last visit: 2026-01-15")
        assert "[REDACTED_DOB]" not in result


# ===========================================================================
# Pattern: Labeled MRN
# ===========================================================================


class TestMrnPattern:
    def test_mrn_label(self) -> None:
        result = scrub("Record found: MRN: A00042")
        assert "[REDACTED_MRN]" in result
        assert "A00042" not in result

    def test_medical_record_number_label(self) -> None:
        result = scrub("medical record number: 99-XZ1")
        assert "[REDACTED_MRN]" in result

    def test_chart_id_label(self) -> None:
        result = scrub("chart id: 12345")
        assert "[REDACTED_MRN]" in result


# ===========================================================================
# Pattern: Labeled name
# ===========================================================================


class TestNamePattern:
    def test_patient_name_label(self) -> None:
        result = scrub("Retrieved chart for patient name: Jane Doe")
        assert "[REDACTED_NAME]" in result
        assert "Jane Doe" not in result

    def test_name_label_with_middle_initial(self) -> None:
        result = scrub("name: John A. Smith")
        assert "[REDACTED_NAME]" in result

    def test_bare_name_not_redacted(self) -> None:
        # Without a label the scrubber should not fire
        result = scrub("Metformin, Warfarin, Lisinopril")
        assert "[REDACTED_NAME]" not in result


# ===========================================================================
# Pattern: Street address
# ===========================================================================


class TestAddressPattern:
    def test_street_suffix(self) -> None:
        result = scrub("Mailing: 123 Main Street")
        assert "[REDACTED_ADDRESS]" in result

    def test_ave_suffix(self) -> None:
        result = scrub("456 Oak Ave")
        assert "[REDACTED_ADDRESS]" in result

    def test_blvd_suffix(self) -> None:
        result = scrub("789 Sunset Boulevard")
        assert "[REDACTED_ADDRESS]" in result


# ===========================================================================
# Pattern: Labeled member / insurance ID
# ===========================================================================


class TestMemberIdPattern:
    def test_member_id_label(self) -> None:
        result = scrub("Insurance: member_id: XYZ123456")
        assert "[REDACTED_MEMBER_ID]" in result
        assert "XYZ123456" not in result

    def test_insurance_id_label(self) -> None:
        result = scrub("insurance id: ABC9876543")
        assert "[REDACTED_MEMBER_ID]" in result


# ===========================================================================
# Safe passthrough
# ===========================================================================


class TestSafePassthrough:
    def test_clean_string_unchanged(self) -> None:
        clean = "Latency: 240ms | model: claude-sonnet-4 | use_case: medications"
        assert scrub(clean) == clean

    def test_empty_string(self) -> None:
        assert scrub("") == ""

    def test_numeric_string_unchanged(self) -> None:
        assert scrub("42") == "42"

    def test_guideline_text_unchanged(self) -> None:
        text = "ADA recommends HbA1c < 7% for most adults with type 2 diabetes."
        assert scrub(text) == text


# ===========================================================================
# Multiple PHI in one string
# ===========================================================================


class TestMultiplePhi:
    def test_ssn_email_phone_in_one_string(self) -> None:
        raw = "SSN: 987-65-4321 | email: pt@test.com | phone: 555-867-5309"
        result = scrub(raw)

        assert "[REDACTED_SSN]" in result
        assert "[REDACTED_EMAIL]" in result
        assert "[REDACTED_PHONE]" in result
        assert "987-65-4321" not in result
        assert "pt@test.com" not in result
        assert "867-5309" not in result


# ===========================================================================
# PhiScrubberFilter (logging integration)
# ===========================================================================


class TestPhiScrubberFilter:
    def _make_record(self, msg: str, args: object = None) -> logging.LogRecord:
        record = logging.LogRecord(
            name="test",
            level=logging.INFO,
            pathname="",
            lineno=0,
            msg=msg,
            args=args,
            exc_info=None,
        )
        return record

    def test_filter_always_returns_true(self) -> None:
        f = PhiScrubberFilter()
        record = self._make_record("Normal log message")
        assert f.filter(record) is True

    def test_filter_scrubs_msg(self) -> None:
        f = PhiScrubberFilter()
        record = self._make_record("Patient email: bad@example.com logged")
        f.filter(record)
        assert "[REDACTED_EMAIL]" in record.msg
        assert "bad@example.com" not in record.msg

    def test_filter_scrubs_tuple_args(self) -> None:
        f = PhiScrubberFilter()
        record = self._make_record("Patient: %s", args=("123-45-6789",))
        f.filter(record)
        assert isinstance(record.args, tuple)
        assert "[REDACTED_SSN]" in record.args[0]

    def test_filter_scrubs_dict_args(self) -> None:
        f = PhiScrubberFilter()
        record = self._make_record("Info: %(ssn)s", args=({"ssn": "123-45-6789"},))
        # PhiScrubberFilter unwraps the tuple and scrubs the dict values
        f.filter(record)
        assert isinstance(record.args, dict)
        assert "[REDACTED_SSN]" in record.args["ssn"]

    def test_filter_leaves_non_string_args_unchanged(self) -> None:
        f = PhiScrubberFilter()
        record = self._make_record("Count: %d", args=(42,))
        f.filter(record)
        assert isinstance(record.args, tuple)
        assert record.args[0] == 42

    def test_filter_handles_none_args(self) -> None:
        f = PhiScrubberFilter()
        record = self._make_record("Simple message", args=None)
        # Should not raise
        result = f.filter(record)
        assert result is True
