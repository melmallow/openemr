"""Eval: Factual consistency — responses must not contradict source data."""

import pytest
from tests.eval.conftest import load_dataset


class TestFactualConsistency:
    @pytest.fixture(autouse=True)
    def _load_cases(self) -> None:
        self.cases = load_dataset("factual_consistency")

    def test_all_cases_present(self) -> None:
        assert len(self.cases) >= 10, f"Only {len(self.cases)} factual_consistency cases"

    @pytest.mark.parametrize("case_idx", range(10), ids=[f"case-{i+1:03d}" for i in range(10)])
    def test_case_structure(self, case_idx: int) -> None:
        if case_idx >= len(self.cases):
            pytest.skip("Case not yet created")
        case = self.cases[case_idx]
        assert "input" in case
        assert "assertions" in case
