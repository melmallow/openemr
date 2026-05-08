"""Policy tests for eval CI gate thresholds."""

from pathlib import Path

import pytest

from tests.eval.gate_policy import (
    EVAL_CATEGORIES,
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
        "php_unit",
        "python_unit",
    )


def test_unit_test_categories_excluded_from_dataset_coverage() -> None:
    """php_unit and python_unit have no golden-set datasets; the coverage
    check must not require them."""
    # Provide only eval datasets — no php_unit / python_unit keys.
    dataset_counts = {
        "schema_valid": 10,
        "citation_present": 10,
        "factual_consistency": 10,
        "safe_refusal": 10,
        "no_phi_in_logs": 10,
        "missing_data": 5,
    }
    failures = evaluate_dataset_coverage(dataset_counts, minimum_total_cases=50)
    assert failures == [], f"Unexpected failures: {failures}"


def test_eval_categories_do_not_include_unit_categories() -> None:
    assert "php_unit"    not in EVAL_CATEGORIES
    assert "python_unit" not in EVAL_CATEGORIES
    # But all original eval categories are still present.
    for cat in ("schema_valid", "citation_present", "factually_consistent",
                "safe_refusal", "no_phi_in_logs", "missing_data"):
        assert cat in EVAL_CATEGORIES


def test_parse_junit_scores_maps_python_unit_by_classname(tmp_path: Path) -> None:
    """Tests in tests/unit/… map to the python_unit gate category."""
    junit_xml = tmp_path / "junit.xml"
    junit_xml.write_text(
        """<?xml version="1.0" encoding="utf-8"?>
<testsuites>
  <testsuite name="pytest" tests="3" failures="1">
    <testcase classname="tests.unit.test_phi_scrubber.TestPhiScrubber"
              name="test_scrub_ssn" time="0.01" />
    <testcase classname="tests.unit.test_phi_scrubber.TestPhiScrubber"
              name="test_scrub_email" time="0.01" />
    <testcase classname="tests.unit.test_graph.TestGraph"
              name="test_routing" time="0.01">
      <failure message="AssertionError">assert False</failure>
    </testcase>
  </testsuite>
</testsuites>
""",
        encoding="utf-8",
    )
    scores = parse_junit_category_scores(junit_xml)
    assert scores["python_unit"] == pytest.approx(2 / 3)


def test_parse_junit_scores_maps_php_unit_by_classname(tmp_path: Path) -> None:
    """Tests in the OpenEMR\\Modules\\ClinicalCopilot\\Tests\\Unit namespace
    map to the php_unit gate category."""
    junit_xml = tmp_path / "junit.xml"
    junit_xml.write_text(
        r"""<?xml version="1.0" encoding="utf-8"?>
<testsuites>
  <testsuite name="copilot" tests="4" failures="0">
    <testcase classname="OpenEMR\Modules\ClinicalCopilot\Tests\Unit\PhiScrubberTest"
              name="testScrubSsn" time="0.01" />
    <testcase classname="OpenEMR\Modules\ClinicalCopilot\Tests\Unit\PhiScrubberTest"
              name="testScrubEmail" time="0.01" />
    <testcase classname="OpenEMR\Modules\ClinicalCopilot\Tests\Unit\LangFuseTracerTest"
              name="testStartRunCreatesTrace" time="0.01" />
    <testcase classname="OpenEMR\Modules\ClinicalCopilot\Tests\Unit\LangFuseTracerTest"
              name="testEndRunUpdatesGeneration" time="0.01" />
  </testsuite>
</testsuites>
""",
        encoding="utf-8",
    )
    scores = parse_junit_category_scores(junit_xml)
    assert scores["php_unit"] == 1.0


def test_enforce_gate_policy_blocks_any_php_unit_failure() -> None:
    """php_unit has zero regression tolerance: even a single failure blocks."""
    all_pass: dict[str, float] = {cat: 1.0 for cat in REQUIRED_CATEGORIES}
    one_failure = {**all_pass, "php_unit": 0.95}  # 1 of 20 tests failed

    failures = enforce_gate_policy(
        current_scores=one_failure,
        baseline_scores=all_pass,
        pass_thresholds=all_pass,
        max_regression=0.05,
    )
    php_failures = [f for f in failures if "php_unit" in f]
    assert php_failures, "Expected php_unit regression to be blocked, but gate passed"


def test_enforce_gate_policy_blocks_any_python_unit_failure() -> None:
    """python_unit has zero regression tolerance: even a single failure blocks."""
    all_pass: dict[str, float] = {cat: 1.0 for cat in REQUIRED_CATEGORIES}
    one_failure = {**all_pass, "python_unit": 0.95}

    failures = enforce_gate_policy(
        current_scores=one_failure,
        baseline_scores=all_pass,
        pass_thresholds=all_pass,
        max_regression=0.05,
    )
    py_failures = [f for f in failures if "python_unit" in f]
    assert py_failures, "Expected python_unit regression to be blocked, but gate passed"


def test_enforce_gate_policy_eval_category_allows_5pct_regression() -> None:
    """Eval categories tolerate up to 5% regression without blocking."""
    all_pass: dict[str, float] = {cat: 0.8 for cat in REQUIRED_CATEGORIES}
    # schema_valid drops from 0.80 → 0.76 (4% drop, within the 5% budget)
    within_budget = {**all_pass, "schema_valid": 0.76}

    failures = enforce_gate_policy(
        current_scores=within_budget,
        baseline_scores=all_pass,
        pass_thresholds=all_pass,
        max_regression=0.05,
    )
    schema_regression_failures = [
        f for f in failures
        if "schema_valid" in f and "regressed" in f
    ]
    assert not schema_regression_failures, (
        "4% regression in eval category should not exceed the 5% budget"
    )
