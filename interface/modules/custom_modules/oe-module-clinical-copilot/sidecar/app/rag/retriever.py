"""Hybrid retriever: dense search + Cohere Rerank."""

import logging
from typing import Any

import chromadb
import cohere

from app.rag.indexer import COLLECTION_NAME

logger = logging.getLogger(__name__)


class HybridRetriever:
    """Retrieves and reranks clinical guideline chunks."""

    def __init__(
        self,
        cohere_api_key: str,
        chroma_persist_dir: str,
        dense_top_k: int = 20,
    ) -> None:
        self._co = cohere.ClientV2(api_key=cohere_api_key)
        self._chroma = chromadb.PersistentClient(path=chroma_persist_dir)
        self._dense_top_k = dense_top_k

    def retrieve(self, query: str, top_k: int = 5) -> list[dict[str, Any]]:
        """Run hybrid retrieval: embed -> dense search -> rerank -> top_k."""
        try:
            collection = self._chroma.get_collection(COLLECTION_NAME)
        except (ValueError, Exception) as e:
            logger.warning("ChromaDB collection not found: %s", e)
            return []

        # Dense search: embed query and find nearest neighbors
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

        if not documents:
            return []

        # Rerank with Cohere
        rerank_response = self._co.rerank(
            query=query,
            documents=documents,
            model="rerank-english-v3.0",
            top_n=top_k,
        )

        # Build final results
        ranked_results: list[dict[str, Any]] = []
        for result in rerank_response.results:
            idx = result.index
            metadata = metadatas[idx] if idx < len(metadatas) else {}
            ranked_results.append(
                {
                    "text": documents[idx],
                    "relevance_score": result.relevance_score,
                    "guideline": metadata.get("guideline", ""),
                    "source_file": metadata.get("source_file", ""),
                    "chunk_index": metadata.get("chunk_index", 0),
                }
            )

        return ranked_results
