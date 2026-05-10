#!/usr/bin/env python3
"""Upload sidecar pytest eval JSON fixtures to a LangFuse dataset.

Reads ``tests/eval/datasets/*.json`` (Week 2 rubric cases). Uses the same public
REST endpoints as ``LangFuseDatasetUploader.php``.

Usage (from ``sidecar/``):

    python scripts/upload_sidecar_eval_dataset_langfuse.py

Environment (same as PHP upload script, with optional sidecar-style aliases):

    COPILOT_LANGFUSE_PUBLIC_KEY / COPILOT_LANGFUSE_SECRET_KEY
    COPILOT_LANGFUSE_BASE_URL   (optional; default https://cloud.langfuse.com)

    LANGFUSE_PUBLIC_KEY / LANGFUSE_SECRET_KEY / LANGFUSE_HOST — alternatives

Dataset name: ``clinical-copilot-sidecar-evals``

Warning: Each run POSTs new dataset items (LangFuse does not dedupe). Do not
re-run repeatedly on the same project unless you want duplicate rows — same
behavior as ``scripts/upload-eval-dataset.php`` for the PHP suite.
"""

from __future__ import annotations

import base64
import json
import os
import sys
from pathlib import Path

import httpx

DATASET_NAME = "clinical-copilot-sidecar-evals"


def _credentials() -> tuple[str, str, str]:
    pub = os.getenv("COPILOT_LANGFUSE_PUBLIC_KEY") or os.getenv("LANGFUSE_PUBLIC_KEY", "")
    sec = os.getenv("COPILOT_LANGFUSE_SECRET_KEY") or os.getenv("LANGFUSE_SECRET_KEY", "")
    base = (
        os.getenv("COPILOT_LANGFUSE_BASE_URL")
        or os.getenv("LANGFUSE_HOST")
        or os.getenv("LANGFUSE_BASE_URL")
        or "https://cloud.langfuse.com"
    )
    return pub, sec, base.rstrip("/")


def _auth_headers(public_key: str, secret_key: str) -> dict[str, str]:
    token = base64.b64encode(f"{public_key}:{secret_key}".encode()).decode()
    return {
        "Authorization": f"Basic {token}",
        "Content-Type": "application/json",
    }


def dataset_exists(client: httpx.Client, base_url: str, headers: dict[str, str]) -> bool:
    r = client.get(
        f"{base_url}/api/public/datasets/{DATASET_NAME}",
        headers=headers,
    )
    if r.status_code == 404:
        return False
    if r.status_code != 200:
        r.raise_for_status()
    data = r.json()
    return isinstance(data, dict) and data.get("name") == DATASET_NAME


def create_dataset(client: httpx.Client, base_url: str, headers: dict[str, str]) -> None:
    r = client.post(
        f"{base_url}/api/public/datasets",
        headers=headers,
        json={
            "name": DATASET_NAME,
            "description": (
                "Sidecar pytest eval cases (schema_valid, citation_present, "
                "factual_consistency, safe_refusal, no_phi_in_logs, evidence_grounded, missing_data)."
            ),
        },
    )
    r.raise_for_status()


def create_item(
    client: httpx.Client,
    base_url: str,
    headers: dict[str, str],
    case: dict[str, object],
    filename: str,
) -> None:
    raw_id = case.get("id")
    case_id = raw_id if isinstance(raw_id, str) else filename
    raw_cat = case.get("category")
    category = raw_cat if isinstance(raw_cat, str) else "unknown"
    raw_desc = case.get("description")
    description = raw_desc if isinstance(raw_desc, str) else ""

    payload = {
        "datasetName": DATASET_NAME,
        "input": {
            "case_id": case_id,
            "category": category,
            "sidecar_input": case.get("input"),
        },
        "expectedOutput": {
            "assertions": case.get("assertions", []),
            "expected_output": case.get("expected_output"),
            "description": description,
        },
        "metadata": {
            "category": category,
            "filename": filename,
            "source": "sidecar-eval",
        },
    }
    r = client.post(
        f"{base_url}/api/public/dataset-items",
        headers=headers,
        json=payload,
    )
    r.raise_for_status()


def main() -> int:
    pub, sec, base_url = _credentials()
    if not pub or not sec:
        print(
            "Set COPILOT_LANGFUSE_PUBLIC_KEY and COPILOT_LANGFUSE_SECRET_KEY "
            "(or LANGFUSE_PUBLIC_KEY / LANGFUSE_SECRET_KEY).",
            file=sys.stderr,
        )
        return 1

    sidecar_root = Path(__file__).resolve().parents[1]
    datasets_dir = sidecar_root / "tests" / "eval" / "datasets"
    if not datasets_dir.is_dir():
        print(f"Missing datasets directory: {datasets_dir}", file=sys.stderr)
        return 1

    headers = _auth_headers(pub, sec)

    with httpx.Client(timeout=30.0) as client:
        created_new = not dataset_exists(client, base_url, headers)
        if created_new:
            create_dataset(client, base_url, headers)
            print(f"Created new dataset: {DATASET_NAME}")
        else:
            print(f"Using existing dataset: {DATASET_NAME}")

        paths = sorted(datasets_dir.glob("*.json"))
        uploaded = 0
        for path in paths:
            raw = path.read_text(encoding="utf-8")
            case = json.loads(raw)
            if not isinstance(case, dict):
                continue
            create_item(client, base_url, headers, case, path.name)
            uploaded += 1

        print(f"Uploaded {uploaded} items.")

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
