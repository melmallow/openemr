#!/bin/bash
# Eval gate: blocks push if eval suite fails or regresses beyond threshold.
# Install: cp sidecar/scripts/eval_gate.sh .git/hooks/pre-push && chmod +x .git/hooks/pre-push

set -e

SIDECAR_DIR="interface/modules/custom_modules/oe-module-clinical-copilot/sidecar"

echo "Running Week 2 eval suite..."
cd "$SIDECAR_DIR"

# Run eval tests, capture results
python -m pytest tests/eval/ -v --tb=short -q 2>&1
RESULT=$?

if [ $RESULT -ne 0 ]; then
    echo ""
    echo "============================================"
    echo "EVAL GATE FAILED: Week 2 eval suite has regressions."
    echo "Fix the failing cases before pushing."
    echo "============================================"
    exit 1
fi

echo "Eval gate passed."
exit 0
