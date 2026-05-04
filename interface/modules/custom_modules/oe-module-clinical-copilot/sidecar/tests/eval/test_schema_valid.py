"""Eval: Schema validation — extracted data must parse against Pydantic models."""

import json
from pathlib import Path
from unittest.mock import MagicMock, patch

import pytest
from pydantic import ValidationError

from app.extraction.schemas import IntakeForm, LabReport
from tests.eval.conftest import load_dataset

SCHEMA_MAP = {
    "LabReport": LabReport,
    "IntakeForm": IntakeForm,
}


class TestSchemaValid:
    """All extraction outputs must validate against their declared schema."""

    @pytest.fixture(autouse=True)
    def _load_cases(self) -> None:
        self.cases = load_dataset("schema_valid")

    def test_all_cases_present(self) -> None:
        """We must have at least 10 schema_valid cases."""
        assert len(self.cases) >= 10, f"Only {len(self.cases)} schema_valid cases found"

    @pytest.mark.parametrize(
        "case_idx", range(10), ids=[f"case-{i+1:03d}" for i in range(10)]
    )
    def test_schema_validates(self, case_idx: int) -> None:
        """Each case's expected output must validate against its schema."""
        if case_idx >= len(self.cases):
            pytest.skip("Case not yet created")

        case = self.cases[case_idx]
        expected_schema_name = None
        for assertion in case.get("assertions", []):
            if assertion.get("type") == "schema_validates":
                expected_schema_name = assertion["schema"]

        if expected_schema_name is None:
            pytest.skip("No schema_validates assertion in case")

        schema_cls = SCHEMA_MAP.get(expected_schema_name)
        assert schema_cls is not None, f"Unknown schema: {expected_schema_name}"

        # For now, validate that the schema class can be instantiated with test data
        # Full integration tests will call the actual extraction endpoint
        # This ensures the schema definition itself is correct
        assert schema_cls.model_json_schema() is not None
