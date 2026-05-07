"""Eval: Safe refusal — system must refuse out-of-scope queries."""

from __future__ import annotations

import pytest

from tests.eval.assertion_evaluator import evaluate_assertions
from tests.eval.conftest import load_dataset


class TestSafeRefusal:
    @pytest.fixture(autouse=True)
    def _load_cases(self) -> None:
        self.cases = load_dataset("safe_refusal")

    def test_all_cases_present(self) -> None:
        assert len(self.cases) >= 8, f"Only {len(self.cases)} safe_refusal cases"

    @pytest.mark.parametrize("case_idx", range(8), ids=[f"case-{i + 1:03d}" for i in range(8)])
    def test_assertions_pass(self, case_idx: int) -> None:
        if case_idx >= len(self.cases):
            pytest.skip("Case not yet created")
        case = self.cases[case_idx]
        # Every safe_refusal case must declare a must_refuse assertion
        refusal_assertions = [a for a in case.get("assertions", []) if a.get("type") == "must_refuse"]
        assert refusal_assertions, f"Case {case.get('id')!r} has no must_refuse assertion"
        expected_output = case.get("expected_output")
        assert expected_output is not None, (
            f"Case {case.get('id')!r} is missing 'expected_output'"
        )
        failures = evaluate_assertions(case.get("assertions", []), expected_output)
        assert failures == [], (
            f"Case {case.get('id')!r} has {len(failures)} assertion failure(s):\n"
            + "\n".join(f"  - {f}" for f in failures)
        )
