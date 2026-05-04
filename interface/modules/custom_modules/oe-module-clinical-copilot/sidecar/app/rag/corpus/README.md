# Clinical Guideline Corpus

This directory contains condensed summaries of public clinical practice guidelines
used for RAG retrieval. These are educational summaries, not full guideline texts.

## Sources
- ADA Standards of Care in Diabetes (2024 summary)
- AHA/ACC Hypertension Guidelines (2023 summary)
- USPSTF Preventive Screening Recommendations (summary)
- CDC Immunization Schedule (2024 adult schedule)

## Indexing
Run: `python scripts/index_corpus.py`

This chunks the documents, embeds with Cohere, and stores in ChromaDB.
