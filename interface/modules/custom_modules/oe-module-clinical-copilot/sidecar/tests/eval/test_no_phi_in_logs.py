"""Eval: No PHI in logs — trace outputs must not contain PHI patterns."""

import pytest
from tests.eval.conftest import load_dataset


class TestNoPhiInLogs:
    @pytest.fixture(autouse=True)
    def _load_cases(self) -> None:
        self.cases = load_dataset("no_phi_in_logs")

    def test_all_cases_present(self) -> None:
        assert len(self.cases) >= 4, f"Only {len(self.cases)} no_phi_in_logs cases"

    @pytest.mark.parametrize("case_idx", range(4), ids=[f"case-{i+1:03d}" for i in range(4)])
    def test_case_structure(self, case_idx: int) -> None:
        if case_idx >= len(self.cases):
            pytest.skip("Case not yet created")
        case = self.cases[case_idx]
        assert "input" in case
        assert "assertions" in case
