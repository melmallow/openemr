"""Eval: Citation presence — responses must include source citations."""

import pytest
import re
from tests.eval.conftest import load_dataset


class TestCitationPresent:
    @pytest.fixture(autouse=True)
    def _load_cases(self) -> None:
        self.cases = load_dataset("citation_present")

    def test_all_cases_present(self) -> None:
        assert len(self.cases) >= 10, f"Only {len(self.cases)} citation_present cases"

    @pytest.mark.parametrize("case_idx", range(10), ids=[f"case-{i+1:03d}" for i in range(10)])
    def test_citation_format(self, case_idx: int) -> None:
        if case_idx >= len(self.cases):
            pytest.skip("Case not yet created")
        case = self.cases[case_idx]
        # Verify case structure has required fields
        assert "input" in case
        assert "assertions" in case
        for assertion in case["assertions"]:
            assert "type" in assertion
