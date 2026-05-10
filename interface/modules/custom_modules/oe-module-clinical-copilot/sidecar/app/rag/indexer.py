"""Corpus indexer: chunk guidelines, embed with Cohere, store in ChromaDB + BM25."""

import json
import logging
from pathlib import Path

import chromadb
import cohere
import pdfplumber
from rank_bm25 import BM25Okapi

from app.config import settings

logger = logging.getLogger(__name__)

CHUNK_SIZE = 500  # tokens (approximate: 1 token ≈ 4 chars)
CHUNK_OVERLAP = 100
CHARS_PER_TOKEN = 4
COLLECTION_NAME = "clinical_guidelines"
BM25_INDEX_FILE = "bm25_index.json"


def chunk_text(text: str, chunk_size: int = CHUNK_SIZE, overlap: int = CHUNK_OVERLAP) -> list[str]:
    """Split text into overlapping chunks by approximate token count."""
    char_size = chunk_size * CHARS_PER_TOKEN
    char_overlap = overlap * CHARS_PER_TOKEN

    chunks: list[str] = []
    start = 0
    while start < len(text):
        end = start + char_size
        chunk = text[start:end]
        if chunk.strip():
            chunks.append(chunk.strip())
        start += char_size - char_overlap

    return chunks


def extract_text_from_file(file_path: Path) -> str:
    """Extract text from a PDF or text file."""
    if file_path.suffix.lower() == ".pdf":
        with pdfplumber.open(file_path) as pdf:
            return "\n".join(page.extract_text() or "" for page in pdf.pages)
    return file_path.read_text(encoding="utf-8")


def index_corpus(corpus_dir: str | None = None, persist_dir: str | None = None, collection_name: str = COLLECTION_NAME) -> int:
    """Index all documents in corpus_dir into ChromaDB. Returns chunk count."""
    corpus_path = Path(corpus_dir or settings.corpus_dir)
    chroma_path = persist_dir or settings.chroma_persist_dir

    if not corpus_path.exists():
        logger.warning("Corpus directory does not exist: %s", corpus_path)
        return 0

    # Collect all documents
    files = [
        f
        for f in corpus_path.iterdir()
        if f.is_file() and f.suffix.lower() in (".pdf", ".txt") and f.name.lower() != "readme.md"
    ]

    if not files:
        logger.warning("No documents found in corpus directory")
        return 0

    # Extract and chunk all documents
    all_chunks: list[str] = []
    all_metadatas: list[dict] = []
    all_ids: list[str] = []

    for file_path in files:
        logger.info("Processing: %s", file_path.name)
        text = extract_text_from_file(file_path)
        if not text.strip():
            continue

        chunks = chunk_text(text)
        guideline_name = file_path.stem.replace("_", " ").replace("-", " ")

        for i, chunk in enumerate(chunks):
            chunk_id = f"{file_path.stem}_{i:04d}"
            all_chunks.append(chunk)
            all_metadatas.append(
                {
                    "guideline": guideline_name,
                    "source_file": file_path.name,
                    "chunk_index": i,
                    "total_chunks": len(chunks),
                }
            )
            all_ids.append(chunk_id)

    if not all_chunks:
        return 0

    # Embed with Cohere
    co = cohere.ClientV2(api_key=settings.cohere_api_key)
    logger.info("Embedding %d chunks with Cohere...", len(all_chunks))

    # Cohere has a batch limit of 96 texts
    embeddings: list[list[float]] = []
    batch_size = 96
    for i in range(0, len(all_chunks), batch_size):
        batch = all_chunks[i : i + batch_size]
        response = co.embed(texts=batch, model="embed-english-v3.0", input_type="search_document", embedding_types=["float"])
        embeddings.extend(response.embeddings.float_)

    # Store in ChromaDB
    client = chromadb.PersistentClient(path=chroma_path)

    # Delete existing collection if re-indexing
    try:
        client.delete_collection(collection_name)
    except Exception:
        pass

    collection = client.create_collection(
        name=collection_name,
        metadata={"hnsw:space": "cosine"},
    )

    # ChromaDB has a batch limit of 5461
    for i in range(0, len(all_chunks), 5000):
        end = min(i + 5000, len(all_chunks))
        collection.add(
            ids=all_ids[i:end],
            embeddings=embeddings[i:end],
            documents=all_chunks[i:end],
            metadatas=all_metadatas[i:end],
        )

    # Build and persist BM25 index alongside ChromaDB
    bm25_filename = f"bm25_index_{collection_name}.json" if collection_name != COLLECTION_NAME else BM25_INDEX_FILE
    bm25_path = Path(chroma_path) / bm25_filename
    tokenized_chunks = [_tokenize(chunk) for chunk in all_chunks]
    bm25_data = {
        "documents": all_chunks,
        "metadatas": all_metadatas,
        "ids": all_ids,
        "tokenized": tokenized_chunks,
    }
    bm25_path.write_text(json.dumps(bm25_data), encoding="utf-8")
    logger.info("Persisted BM25 index (%d chunks) to %s", len(all_chunks), bm25_path)

    logger.info("Indexed %d chunks into ChromaDB at %s", len(all_chunks), chroma_path)
    return len(all_chunks)


def _tokenize(text: str) -> list[str]:
    """Lowercase whitespace tokenizer for BM25."""
    return text.lower().split()
