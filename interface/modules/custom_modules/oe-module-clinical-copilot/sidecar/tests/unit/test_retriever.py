"""Tests for RAG indexer and retriever."""

from app.rag.indexer import chunk_text


class TestChunking:
    def test_chunk_text_splits_correctly(self) -> None:
        text = "A" * 8000  # 8000 chars ≈ 2000 tokens → should split into ~5 chunks at 500 tok
        chunks = chunk_text(text, chunk_size=500, overlap=100)
        assert len(chunks) >= 4
        # Each chunk should be approximately CHUNK_SIZE * 4 chars
        assert len(chunks[0]) == 2000  # 500 * 4

    def test_chunk_text_handles_short_text(self) -> None:
        text = "Short text."
        chunks = chunk_text(text)
        assert len(chunks) == 1
        assert chunks[0] == "Short text."

    def test_chunk_text_empty_returns_empty(self) -> None:
        chunks = chunk_text("")
        assert chunks == []


from unittest.mock import MagicMock, patch

from app.rag.retriever import HybridRetriever


class TestHybridRetriever:
    def test_retrieve_returns_ranked_chunks(self) -> None:
        """Retriever returns reranked chunks with metadata."""
        mock_collection = MagicMock()
        mock_collection.query.return_value = {
            "ids": [["chunk_001", "chunk_002", "chunk_003"]],
            "documents": [["Diabetes management...", "Blood pressure targets...", "Statin therapy..."]],
            "metadatas": [[
                {"guideline": "ADA 2024", "source_file": "ada_2024.pdf", "chunk_index": 5},
                {"guideline": "AHA HTN", "source_file": "aha_htn.pdf", "chunk_index": 12},
                {"guideline": "ADA 2024", "source_file": "ada_2024.pdf", "chunk_index": 8},
            ]],
            "distances": [[0.1, 0.3, 0.5]],
        }

        mock_rerank_result = MagicMock()
        mock_rerank_result.results = [
            MagicMock(index=0, relevance_score=0.95),
            MagicMock(index=1, relevance_score=0.82),
        ]

        with patch("app.rag.retriever.cohere.ClientV2") as mock_cohere_cls:
            mock_co = MagicMock()
            mock_embed_response = MagicMock()
            mock_embed_response.embeddings.float_ = [[0.1] * 1024]
            mock_co.embed.return_value = mock_embed_response
            mock_co.rerank.return_value = mock_rerank_result
            mock_cohere_cls.return_value = mock_co

            with patch("app.rag.retriever.chromadb.PersistentClient") as mock_chroma_cls:
                mock_client = MagicMock()
                mock_client.get_collection.return_value = mock_collection
                mock_chroma_cls.return_value = mock_client

                retriever = HybridRetriever(cohere_api_key="test", chroma_persist_dir="/tmp/test")
                results = retriever.retrieve("What is the A1c target for diabetic patients?", top_k=2)

        assert len(results) == 2
        assert results[0]["text"] == "Diabetes management..."
        assert results[0]["relevance_score"] == 0.95
        assert results[0]["guideline"] == "ADA 2024"

    def test_retrieve_returns_empty_on_no_collection(self) -> None:
        """Retriever handles missing collection gracefully."""
        with patch("app.rag.retriever.cohere.ClientV2"):
            with patch("app.rag.retriever.chromadb.PersistentClient") as mock_chroma_cls:
                mock_client = MagicMock()
                mock_client.get_collection.side_effect = ValueError("Collection not found")
                mock_chroma_cls.return_value = mock_client

                retriever = HybridRetriever(cohere_api_key="test", chroma_persist_dir="/tmp/test")
                results = retriever.retrieve("test query")

        assert results == []
