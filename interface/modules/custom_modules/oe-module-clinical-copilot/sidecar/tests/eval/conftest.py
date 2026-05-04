"""Shared fixtures for the eval suite."""

import json
from pathlib import Path
from typing import Any

import pytest

DATASETS_DIR = Path(__file__).parent / "datasets"
FIXTURES_DIR = Path(__file__).parent / "fixtures"
BASELINE_PATH = Path(__file__).parent / "baseline.json"


def load_dataset(category: str) -> list[dict[str, Any]]:
    """Load all eval cases for a given category."""
    cases = []
    for f in sorted(DATASETS_DIR.glob(f"{category}_*.json")):
        cases.append(json.loads(f.read_text()))
    return cases


@pytest.fixture
def baseline() -> dict[str, float]:
    """Load the baseline scores."""
    if BASELINE_PATH.exists():
        return json.loads(BASELINE_PATH.read_text())
    return {}
