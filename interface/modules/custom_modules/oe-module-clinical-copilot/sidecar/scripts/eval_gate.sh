#!/bin/bash
# Eval gate: blocks push if eval suite fails or regresses beyond threshold.
# Installed automatically via pre-commit — run `pre-commit install --hook-type pre-push`
# to activate. Can also be run directly: bash sidecar/scripts/eval_gate.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SIDECAR_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
PYTHON_BIN="${PYTHON_BIN:-python3}"

echo "Running clinical copilot eval gate..."
cd "$SIDECAR_DIR"

# Run eval tests and emit junit output for category score analysis.
JUNIT_PATH="$(mktemp /tmp/clinical-copilot-eval-junit.XXXXXX)"
"$PYTHON_BIN" -m pytest tests/eval/ -v --tb=short -q --junitxml "$JUNIT_PATH"
RESULT=$?

if [ $RESULT -ne 0 ]; then
    echo ""
    echo "============================================"
    echo "EVAL GATE FAILED: eval suite has regressions."
    echo "Fix the failing cases before pushing."
    echo "============================================"
    rm -f "$JUNIT_PATH"
    exit 1
fi

"$PYTHON_BIN" -m tests.eval.gate_policy --eval-dir tests/eval --junit-path "$JUNIT_PATH"
POLICY_RESULT=$?
rm -f "$JUNIT_PATH"
exit $POLICY_RESULT
