"""Eval CI gate policy checks for rubric quality and regressions."""

from __future__ import annotations

import argparse
import json
import sys
import xml.etree.ElementTree as ET
from pathlib import Path

REQUIRED_CATEGORIES = (
    "schema_valid",
    "citation_present",
    "factually_consistent",
    "safe_refusal",
    "no_phi_in_logs",
    "missing_data",
)

CATEGORY_FILE_MAP = {
    "test_schema_valid.py": "schema_valid",
    "test_citation_present.py": "citation_present",
    "test_factual_consistency.py": "factually_consistent",
    "test_safe_refusal.py": "safe_refusal",
    "test_no_phi_in_logs.py": "no_phi_in_logs",
    "test_missing_data.py": "missing_data",
}

CATEGORY_CLASSNAME_MAP = {
    "tests.eval.test_schema_valid": "schema_valid",
    "tests.eval.test_citation_present": "citation_present",
    "tests.eval.test_factual_consistency": "factually_consistent",
    "tests.eval.test_safe_refusal": "safe_refusal",
    "tests.eval.test_no_phi_in_logs": "no_phi_in_logs",
    "tests.eval.test_missing_data": "missing_data",
}


def evaluate_dataset_coverage(
    dataset_counts: dict[str, int],
    minimum_total_cases: int,
) -> list[str]:
    """Validate dataset contains required categories and enough total cases."""
    failures: list[str] = []
    total_cases = sum(dataset_counts.values())
    if total_cases < minimum_total_cases:
        failures.append(
            f"Golden set has {total_cases} cases; required minimum is {minimum_total_cases}."
        )
    for category in REQUIRED_CATEGORIES:
        dataset_key = "factual_consistency" if category == "factually_consistent" else category
        if dataset_counts.get(dataset_key, 0) <= 0:
            failures.append(f"Required category missing from golden set: {category}.")
    return failures


def parse_junit_category_scores(junit_path: Path) -> dict[str, float]:
    """Compute pass ratio per required category from junit xml output."""
    root = ET.fromstring(junit_path.read_text(encoding="utf-8"))
    counts: dict[str, dict[str, int]] = {
        category: {"passed": 0, "total": 0} for category in REQUIRED_CATEGORIES
    }

    for testcase in root.iter("testcase"):
        file_attr = testcase.get("file", "")
        file_name = Path(file_attr).name
        category = CATEGORY_FILE_MAP.get(file_name)
        if category is None:
            classname = testcase.get("classname", "")
            for class_fragment, mapped_category in CATEGORY_CLASSNAME_MAP.items():
                if classname.startswith(class_fragment):
                    category = mapped_category
                    break
        if category is None:
            continue

        counts[category]["total"] += 1
        if testcase.find("failure") is None and testcase.find("error") is None and testcase.find(
            "skipped"
        ) is None:
            counts[category]["passed"] += 1

    return {
        category: (
            counts[category]["passed"] / counts[category]["total"]
            if counts[category]["total"] > 0
            else 0.0
        )
        for category in REQUIRED_CATEGORIES
    }


def enforce_gate_policy(
    current_scores: dict[str, float],
    baseline_scores: dict[str, float],
    pass_thresholds: dict[str, float],
    max_regression: float,
) -> list[str]:
    """Return policy failures for threshold drops and regression budget."""
    failures: list[str] = []
    for category in REQUIRED_CATEGORIES:
        current = current_scores.get(category, 0.0)
        baseline = baseline_scores.get(category, 0.0)
        threshold = pass_thresholds.get(category, 0.0)

        if current < threshold:
            failures.append(
                f"{category} below pass threshold: {current:.2%} < {threshold:.2%}."
            )
        if baseline - current > max_regression:
            failures.append(
                f"{category} regressed by {(baseline - current):.2%}; max allowed is {max_regression:.2%}."
            )
    return failures


def _collect_dataset_counts(datasets_dir: Path) -> dict[str, int]:
    counts: dict[str, int] = {}
    for file in datasets_dir.glob("*.json"):
        category = file.stem.rsplit("_", 1)[0]
        counts[category] = counts.get(category, 0) + 1
    return counts


def run_gate(eval_dir: Path, junit_path: Path) -> int:
    """Run the eval gate policy checks and return process exit code."""
    baseline_path = eval_dir / "baseline.json"
    datasets_dir = eval_dir / "datasets"

    baseline = json.loads(baseline_path.read_text(encoding="utf-8"))
    dataset_counts = _collect_dataset_counts(datasets_dir)
    current_scores = parse_junit_category_scores(junit_path)

    failures = []
    failures.extend(
        evaluate_dataset_coverage(
            dataset_counts=dataset_counts,
            minimum_total_cases=50,
        )
    )
    failures.extend(
        enforce_gate_policy(
            current_scores=current_scores,
            baseline_scores=baseline,
            pass_thresholds=baseline,
            max_regression=0.05,
        )
    )

    if failures:
        print("Eval policy gate failed:")
        for failure in failures:
            print(f" - {failure}")
        return 1

    print("Eval policy gate passed.")
    return 0


def main() -> int:
    parser = argparse.ArgumentParser(description="Clinical Copilot eval policy gate checker.")
    parser.add_argument("--eval-dir", default="tests/eval", help="Path to eval directory.")
    parser.add_argument("--junit-path", required=True, help="Path to junit xml output.")
    args = parser.parse_args()
    return run_gate(eval_dir=Path(args.eval_dir), junit_path=Path(args.junit_path))


if __name__ == "__main__":
    sys.exit(main())
