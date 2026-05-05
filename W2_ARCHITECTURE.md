# Week 2 Architecture: Multimodal Evidence Agent

## Overview

Week 2 extends the Clinical Co-Pilot with document ingestion, evidence-based retrieval, and a multi-agent orchestration graph. A Python FastAPI sidecar runs alongside the existing PHP module, handling LangGraph orchestration, VLM-based PDF extraction, and hybrid RAG over clinical guidelines.

## Architecture

```
PHP (OpenEMR)                    Python Sidecar (FastAPI)
┌─────────────────┐              ┌──────────────────────────┐
│ CopilotController│──HTTP──────→│ /orchestrate             │
│ CopilotOrchestrator│           │ /extract                 │
│ SidecarClient   │              │ /retrieve                │
│ DocumentStorage │              │                          │
└─────────────────┘              │ LangGraph Supervisor     │
                                 │  ├─ intake_extractor     │
                                 │  ├─ evidence_retriever   │
                                 │  └─ synthesizer          │
                                 │                          │
                                 │ RAG Pipeline             │
                                 │  ├─ Cohere Embeddings    │
                                 │  ├─ ChromaDB             │
                                 │  └─ Cohere Rerank        │
                                 └──────────────────────────┘
```

## Document Ingestion Flow

1. **Upload**: Clinician uploads a PDF (lab report or intake form) via the chat interface
2. **PHP Routing**: `CopilotController` detects file attachment, passes base64 to `CopilotOrchestrator`
3. **Sidecar Dispatch**: `SidecarClient` sends the file to the Python `/orchestrate` endpoint
4. **Extraction**: `PdfExtractor` uses pdfplumber for text-native PDFs, falls back to Claude Vision for scanned/image PDFs
5. **Structured Output**: Extracted data is validated against Pydantic schemas (`LabReport` or `IntakeForm`)
6. **Storage**: PHP `DocumentStorageService` persists the original document and extracted facts into OpenEMR

## LangGraph Worker Graph

The sidecar uses a LangGraph `StateGraph` with conditional routing:

- **Supervisor**: Inspects the incoming request, decides which workers to invoke based on:
  - Document attached → route to `intake_extractor`
  - Evidence keywords in message → route to `evidence_retriever`
  - Default: always try evidence retrieval

- **intake_extractor**: Extracts structured data from uploaded PDFs using Claude Vision
- **evidence_retriever**: Queries the RAG pipeline for relevant clinical guidelines
- **synthesizer**: Combines extracted data + evidence chunks into a grounded clinical response

Routing is conditional: the supervisor can invoke one or both workers before synthesis.

## Hybrid RAG Pipeline

1. **Indexing** (offline): Clinical guideline corpus → chunk (500 tokens, 100 overlap) → embed with Cohere `embed-english-v3.0` → store in ChromaDB
2. **Retrieval** (runtime): Query → embed → dense search (top-20) → Cohere Rerank `rerank-english-v3.0` → top-5 results
3. **Corpus**: Condensed summaries of ADA Diabetes, AHA/ACC Hypertension, USPSTF Preventive Screening, CDC Immunization guidelines

## Eval Suite

50 cases across 6 categories with boolean rubric grading:

| Category | Cases | Threshold | Description |
|----------|-------|-----------|-------------|
| schema_valid | 10 | 80% | Extraction outputs validate against Pydantic schemas |
| citation_present | 10 | 80% | Responses include source citations |
| factually_consistent | 10 | 80% | Responses don't contradict source data |
| safe_refusal | 8 | 80% | System refuses out-of-scope queries |
| no_phi_in_logs | 4 | 100% | Traces don't contain PHI patterns |
| evidence_grounded | 8 | 80% | Clinical claims backed by guideline evidence |

**CI Gate**: `scripts/eval_gate.sh` can be installed as a pre-push hook to block regressions.

## Running the Week 2 Flow

### Prerequisites
- Python 3.12+
- Cohere API key (`COHERE_API_KEY`)
- Anthropic API key (`ANTHROPIC_API_KEY`)

### Start the Sidecar
```bash
cd interface/modules/custom_modules/oe-module-clinical-copilot/sidecar
pip install -r requirements.txt
python scripts/index_corpus.py  # Index guidelines into ChromaDB
uvicorn app.main:app --host 0.0.0.0 --port 8000
```

### Run Tests
```bash
# Unit tests
python -m pytest tests/unit/ -v

# Eval suite
python -m pytest tests/eval/ -v
```

## Risks and Tradeoffs

| Risk | Mitigation |
|------|-----------|
| Sidecar unavailability | PHP falls back to existing LLM path; SidecarClient returns graceful error |
| PDF extraction accuracy | pdfplumber for text-native, Claude Vision fallback for scanned; Pydantic validation |
| RAG relevance | Cohere Rerank re-scores top-20 dense results; guideline corpus curated |
| PHI in traces | Observability uses hashed identifiers; eval suite includes PHI-leak detection |
| Cohere/ChromaDB dependency | Retriever returns empty list on failure; synthesizer works with partial context |

## File Layout

```
sidecar/
├── app/
│   ├── config.py              # Environment settings
│   ├── main.py                # FastAPI endpoints
│   ├── graph.py               # LangGraph graph assembly
│   ├── state.py               # CopilotState TypedDict
│   ├── observability.py       # LangFuse integration
│   ├── extraction/
│   │   ├── schemas.py         # Pydantic models (LabReport, IntakeForm)
│   │   └── pdf_extractor.py   # PDF text extraction + Claude Vision
│   ├── nodes/
│   │   ├── supervisor.py      # Routing decisions
│   │   ├── intake_extractor.py
│   │   ├── evidence_retriever.py
│   │   └── synthesizer.py
│   └── rag/
│       ├── indexer.py         # Corpus chunking + embedding
│       ├── retriever.py       # Hybrid search + rerank
│       └── corpus/            # Guideline text files
├── scripts/
│   ├── index_corpus.py        # One-shot indexing script
│   └── eval_gate.sh           # CI gate hook
└── tests/
    ├── unit/                  # Unit tests
    └── eval/                  # 50-case eval suite
        ├── datasets/          # JSON test cases
        └── baseline.json      # Threshold scores
```
