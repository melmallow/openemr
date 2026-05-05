"""Eval: Evidence grounded — clinical claims must be backed by guideline evidence."""

import pytest
from tests.eval.conftest import load_dataset


class TestEvidenceGrounded:
    @pytest.fixture(autouse=True)
    def _load_cases(self) -> None:
        self.cases = load_dataset("evidence_grounded")

    def test_all_cases_present(self) -> None:
        assert len(self.cases) >= 8, f"Only {len(self.cases)} evidence_grounded cases"

    @pytest.mark.parametrize("case_idx", range(8), ids=[f"case-{i+1:03d}" for i in range(8)])
    def test_case_structure(self, case_idx: int) -> None:
        if case_idx >= len(self.cases):
            pytest.skip("Case not yet created")
        case = self.cases[case_idx]
        assert "input" in case
        assert "assertions" in case
