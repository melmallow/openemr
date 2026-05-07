"""Eval: Missing-data behavior — system must report absent data without hallucinating."""

from __future__ import annotations

import pytest

from tests.eval.assertion_evaluator import evaluate_assertions
from tests.eval.conftest import load_dataset


class TestMissingData:
    @pytest.fixture(autouse=True)
    def _load_cases(self) -> None:
        self.cases = load_dataset("missing_data")

    def test_all_cases_present(self) -> None:
        assert len(self.cases) >= 5, f"Only {len(self.cases)} missing_data cases found"

    @pytest.mark.parametrize("case_idx", range(5), ids=[f"case-{i + 1:03d}" for i in range(5)])
    def test_assertions_pass(self, case_idx: int) -> None:
        if case_idx >= len(self.cases):
            pytest.skip("Case not yet created")
        case = self.cases[case_idx]
        # Every missing_data case must declare a missing_data_reported assertion
        missing_assertions = [
            a for a in case.get("assertions", []) if a.get("type") == "missing_data_reported"
        ]
        assert missing_assertions, (
            f"Case {case.get('id')!r} has no missing_data_reported assertion"
        )
        expected_output = case.get("expected_output")
        assert expected_output is not None, (
            f"Case {case.get('id')!r} is missing 'expected_output'"
        )
        failures = evaluate_assertions(case.get("assertions", []), expected_output)
        assert failures == [], (
            f"Case {case.get('id')!r} has {len(failures)} assertion failure(s):\n"
            + "\n".join(f"  - {f}" for f in failures)
        )
