"""Hybrid retriever: sparse BM25 + dense vector search, fused with RRF, then Cohere Rerank."""

import json
import logging
from pathlib import Path
from typing import Any

import chromadb
import cohere
from rank_bm25 import BM25Okapi

from app.rag.indexer import BM25_INDEX_FILE, COLLECTION_NAME

logger = logging.getLogger(__name__)

# Reciprocal Rank Fusion constant (standard default)
RRF_K = 60


class HybridRetriever:
    """Retrieves clinical guideline chunks using sparse+dense search, RRF fusion, and Cohere Rerank."""

    def __init__(
        self,
        cohere_api_key: str,
        chroma_persist_dir: str,
        dense_top_k: int = 20,
        sparse_top_k: int = 20,
        collection_name: str = COLLECTION_NAME,
    ) -> None:
        self._co = cohere.ClientV2(api_key=cohere_api_key)
        self._chroma = chromadb.PersistentClient(path=chroma_persist_dir)
        self._collection_name = collection_name
        self._dense_top_k = dense_top_k
        self._sparse_top_k = sparse_top_k

        # Load BM25 index
        bm25_filename = f"bm25_index_{collection_name}.json" if collection_name != COLLECTION_NAME else BM25_INDEX_FILE
        bm25_path = Path(chroma_persist_dir) / bm25_filename
        if bm25_path.exists():
            data = json.loads(bm25_path.read_text(encoding="utf-8"))
            self._bm25_docs: list[str] = data["documents"]
            self._bm25_metadatas: list[dict] = data["metadatas"]
            self._bm25_ids: list[str] = data["ids"]
            tokenized: list[list[str]] = data["tokenized"]
            self._bm25 = BM25Okapi(tokenized)
            logger.info("Loaded BM25 index with %d chunks", len(self._bm25_docs))
        else:
            self._bm25 = None
            self._bm25_docs = []
            self._bm25_metadatas = []
            self._bm25_ids = []
            logger.warning("BM25 index not found at %s; sparse search disabled", bm25_path)

    def retrieve(self, query: str, top_k: int = 5) -> list[dict[str, Any]]:
        """Run hybrid retrieval: sparse + dense -> RRF fusion -> Cohere Rerank -> top_k."""
        dense_results = self._dense_search(query)
        sparse_results = self._sparse_search(query)

        if not dense_results and not sparse_results:
            return []

        # Fuse sparse and dense results with Reciprocal Rank Fusion
        fused = self._reciprocal_rank_fusion(sparse_results, dense_results)

        if not fused:
            return []

        # Rerank fused candidates with Cohere
        fused_texts = [doc["text"] for doc in fused]
        rerank_response = self._co.rerank(
            query=query,
            documents=fused_texts,
            model="rerank-english-v3.0",
            top_n=top_k,
        )

        ranked_results: list[dict[str, Any]] = []
        for result in rerank_response.results:
            idx = result.index
            candidate = fused[idx]
            ranked_results.append(
                {
                    "text": candidate["text"],
                    "relevance_score": result.relevance_score,
                    "guideline": candidate["metadata"].get("guideline", ""),
                    "source_file": candidate["metadata"].get("source_file", ""),
                    "chunk_index": candidate["metadata"].get("chunk_index", 0),
                }
            )

        return ranked_results

    def _dense_search(self, query: str) -> list[dict[str, Any]]:
        """Embed query and retrieve nearest neighbors from ChromaDB."""
        try:
            collection = self._chroma.get_collection(self._collection_name)
        except (ValueError, Exception) as e:
            logger.warning("ChromaDB collection not found: %s", e)
            return []

        query_embedding = self._co.embed(
            texts=[query],
            model="embed-english-v3.0",
            input_type="search_query",
            embedding_types=["float"],
        ).embeddings.float_[0]

        results = collection.query(
            query_embeddings=[query_embedding],
            n_results=self._dense_top_k,
            include=["documents", "metadatas", "distances"],
        )

        documents = results["documents"][0] if results["documents"] else []
        metadatas = results["metadatas"][0] if results["metadatas"] else []

        return [
            {"text": doc, "metadata": meta}
            for doc, meta in zip(documents, metadatas)
        ]

    def _sparse_search(self, query: str) -> list[dict[str, Any]]:
        """BM25 keyword search over the corpus."""
        if self._bm25 is None:
            return []

        tokenized_query = query.lower().split()
        scores = self._bm25.get_scores(tokenized_query)

        # Get top-k indices by score
        top_indices = sorted(range(len(scores)), key=lambda i: scores[i], reverse=True)[
            : self._sparse_top_k
        ]

        return [
            {"text": self._bm25_docs[i], "metadata": self._bm25_metadatas[i]}
            for i in top_indices
            if scores[i] > 0
        ]

    @staticmethod
    def _reciprocal_rank_fusion(
        *result_lists: list[dict[str, Any]],
    ) -> list[dict[str, Any]]:
        """Merge multiple ranked lists using Reciprocal Rank Fusion (RRF).

        RRF score for document d = sum over lists of 1 / (k + rank_in_list).
        """
        scores: dict[str, float] = {}
        doc_map: dict[str, dict[str, Any]] = {}

        for result_list in result_lists:
            for rank, doc in enumerate(result_list):
                key = doc["text"][:200]  # use text prefix as dedup key
                scores[key] = scores.get(key, 0.0) + 1.0 / (RRF_K + rank + 1)
                if key not in doc_map:
                    doc_map[key] = doc

        # Sort by fused score descending
        sorted_keys = sorted(scores, key=lambda k: scores[k], reverse=True)
        return [doc_map[k] for k in sorted_keys]
