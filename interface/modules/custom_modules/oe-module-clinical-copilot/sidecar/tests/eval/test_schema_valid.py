"""Eval: Schema validation — extracted data must pass all schema_valid assertions."""

from __future__ import annotations

import pytest

from tests.eval.assertion_evaluator import evaluate_assertions
from tests.eval.conftest import load_dataset


class TestSchemaValid:
    """Extraction outputs must validate against their declared schema."""

    @pytest.fixture(autouse=True)
    def _load_cases(self) -> None:
        self.cases = load_dataset("schema_valid")

    def test_all_cases_present(self) -> None:
        assert len(self.cases) >= 10, f"Only {len(self.cases)} schema_valid cases found"

    @pytest.mark.parametrize(
        "case_idx", range(10), ids=[f"case-{i + 1:03d}" for i in range(10)]
    )
    def test_assertions_pass(self, case_idx: int) -> None:
        if case_idx >= len(self.cases):
            pytest.skip("Case not yet created")
        case = self.cases[case_idx]
        expected_output = case.get("expected_output")
        assert expected_output is not None, (
            f"Case {case.get('id')!r} is missing 'expected_output' — "
            "run gen_expected_outputs.py to populate it"
        )
        failures = evaluate_assertions(case.get("assertions", []), expected_output)
        assert failures == [], (
            f"Case {case.get('id')!r} has {len(failures)} assertion failure(s):\n"
            + "\n".join(f"  - {f}" for f in failures)
        )
