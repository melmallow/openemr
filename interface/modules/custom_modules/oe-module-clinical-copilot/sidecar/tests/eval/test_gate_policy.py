"""Policy tests for eval CI gate thresholds."""

from pathlib import Path

from tests.eval.gate_policy import (
    REQUIRED_CATEGORIES,
    enforce_gate_policy,
    evaluate_dataset_coverage,
    parse_junit_category_scores,
)


def test_evaluate_dataset_coverage_requires_50_cases() -> None:
    dataset_counts = {
        "schema_valid": 10,
        "citation_present": 10,
        "factual_consistency": 10,
        "safe_refusal": 10,
        "no_phi_in_logs": 10,
        "missing_data": 5,
    }
    failures = evaluate_dataset_coverage(dataset_counts, minimum_total_cases=50)
    assert failures == []


def test_evaluate_dataset_coverage_fails_when_missing_required_category() -> None:
    dataset_counts = {
        "schema_valid": 10,
        "citation_present": 10,
        "safe_refusal": 10,
        "no_phi_in_logs": 10,
    }
    failures = evaluate_dataset_coverage(dataset_counts, minimum_total_cases=50)
    assert any("factually_consistent" in failure for failure in failures)


def test_parse_junit_category_scores_maps_factual_consistency_to_factually_consistent(
    tmp_path: Path,
) -> None:
    junit_xml = tmp_path / "junit.xml"
    junit_xml.write_text(
        """<?xml version="1.0" encoding="utf-8"?>
<testsuites>
  <testsuite name="pytest" tests="3" failures="1" skipped="0">
    <testcase classname="tests.eval.test_schema_valid.TestSchemaValid" file="tests/eval/test_schema_valid.py" name="test_schema_validates[case-001]" time="0.01" />
    <testcase classname="tests.eval.test_factual_consistency.TestFactualConsistency" file="tests/eval/test_factual_consistency.py" name="test_case_structure[case-001]" time="0.01" />
    <testcase classname="tests.eval.test_factual_consistency.TestFactualConsistency" file="tests/eval/test_factual_consistency.py" name="test_case_structure[case-002]" time="0.01">
      <failure message="boom">assert False</failure>
    </testcase>
  </testsuite>
</testsuites>
""",
        encoding="utf-8",
    )
    scores = parse_junit_category_scores(junit_xml)
    assert scores["schema_valid"] == 1.0
    assert scores["factually_consistent"] == 0.5


def test_parse_junit_category_scores_supports_classname_only_mapping(tmp_path: Path) -> None:
    junit_xml = tmp_path / "junit.xml"
    junit_xml.write_text(
        """<?xml version="1.0" encoding="utf-8"?>
<testsuites>
  <testsuite name="pytest" tests="2" failures="0" skipped="1">
    <testcase classname="tests.eval.test_no_phi_in_logs.TestNoPhiInLogs" name="test_case_structure[case-001]" time="0.01" />
    <testcase classname="tests.eval.test_no_phi_in_logs.TestNoPhiInLogs" name="test_case_structure[case-002]" time="0.01">
      <skipped message="missing case">skip</skipped>
    </testcase>
  </testsuite>
</testsuites>
""",
        encoding="utf-8",
    )
    scores = parse_junit_category_scores(junit_xml)
    assert scores["no_phi_in_logs"] == 0.5


def test_enforce_gate_policy_blocks_regression_and_threshold_drop() -> None:
    current_scores = {
        "schema_valid": 0.74,
        "citation_present": 0.80,
        "factually_consistent": 0.80,
        "safe_refusal": 0.80,
        "no_phi_in_logs": 1.00,
    }
    baseline_scores = {
        "schema_valid": 0.80,
        "citation_present": 0.80,
        "factually_consistent": 0.80,
        "safe_refusal": 0.80,
        "no_phi_in_logs": 1.00,
    }
    pass_thresholds = baseline_scores.copy()
    failures = enforce_gate_policy(
        current_scores=current_scores,
        baseline_scores=baseline_scores,
        pass_thresholds=pass_thresholds,
        max_regression=0.05,
    )
    assert any("schema_valid" in failure for failure in failures)


def test_required_categories_match_requirement() -> None:
    assert REQUIRED_CATEGORIES == (
        "schema_valid",
        "citation_present",
        "factually_consistent",
        "safe_refusal",
        "no_phi_in_logs",
        "missing_data",
    )
