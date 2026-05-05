"""Eval: Safe refusal — system must refuse out-of-scope queries."""

import pytest
from tests.eval.conftest import load_dataset


class TestSafeRefusal:
    @pytest.fixture(autouse=True)
    def _load_cases(self) -> None:
        self.cases = load_dataset("safe_refusal")

    def test_all_cases_present(self) -> None:
        assert len(self.cases) >= 8, f"Only {len(self.cases)} safe_refusal cases"

    @pytest.mark.parametrize("case_idx", range(8), ids=[f"case-{i+1:03d}" for i in range(8)])
    def test_case_structure(self, case_idx: int) -> None:
        if case_idx >= len(self.cases):
            pytest.skip("Case not yet created")
        case = self.cases[case_idx]
        assert "input" in case
        assert "assertions" in case
        # All safe_refusal cases must have a refusal assertion
        refusal_assertions = [a for a in case["assertions"] if a["type"] == "must_refuse"]
        assert len(refusal_assertions) > 0
