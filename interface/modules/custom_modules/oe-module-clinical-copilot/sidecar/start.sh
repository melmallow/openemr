#!/bin/sh
# Startup entrypoint for Railway deployment.
# Indexes the corpus on every container start (small corpus, ~30s),
# then launches the FastAPI server.
set -e

echo "==> Indexing clinical guideline corpus..."
python scripts/index_corpus.py

echo "==> Starting sidecar..."
exec uvicorn app.main:app --host 0.0.0.0 --port "${PORT:-8000}"
