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
        """Retriever returns reranked chunks with metadata from both sparse and dense."""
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

                # BM25 index won't exist at /tmp/test, so sparse search is disabled (graceful fallback)
                retriever = HybridRetriever(cohere_api_key="test", chroma_persist_dir="/tmp/test")
                results = retriever.retrieve("What is the A1c target for diabetic patients?", top_k=2)

        assert len(results) == 2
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

    def test_reciprocal_rank_fusion_merges_lists(self) -> None:
        """RRF correctly merges and deduplicates ranked lists."""
        list_a = [
            {"text": "chunk A first", "metadata": {"guideline": "G1"}},
            {"text": "chunk B second", "metadata": {"guideline": "G2"}},
        ]
        list_b = [
            {"text": "chunk B second", "metadata": {"guideline": "G2"}},
            {"text": "chunk C third", "metadata": {"guideline": "G3"}},
        ]

        fused = HybridRetriever._reciprocal_rank_fusion(list_a, list_b)

        # "chunk B second" appears in both lists so should have the highest RRF score
        assert fused[0]["text"] == "chunk B second"
        # All 3 unique chunks should be present
        assert len(fused) == 3

    def test_collection_name_parameter_used(self) -> None:
        """Retriever uses the provided collection_name for Chroma queries."""
        mock_collection = MagicMock()
        mock_collection.query.return_value = {
            "ids": [["chunk_001"]],
            "documents": [["Prognosis data..."]],
            "metadatas": [[{"guideline": "SEER", "source_file": "seer.txt", "chunk_index": 0}]],
            "distances": [[0.1]],
        }

        mock_rerank_result = MagicMock()
        mock_rerank_result.results = [
            MagicMock(index=0, relevance_score=0.9),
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

                retriever = HybridRetriever(
                    cohere_api_key="test",
                    chroma_persist_dir="/tmp/test",
                    collection_name="prognosis",
                )
                retriever.retrieve("survival rate", top_k=1)

        mock_client.get_collection.assert_called_with("prognosis")

    def test_sparse_search_returns_results(self) -> None:
        """BM25 sparse search returns matching chunks."""
        import json
        import tempfile
        from pathlib import Path

        # Create a temporary BM25 index (BM25 needs >2 docs for non-zero IDF scores)
        docs = [
            "metformin diabetes A1c management",
            "blood pressure hypertension ACE inhibitor",
            "aspirin cardiovascular prevention guidelines",
            "insulin dosing adjustment protocols",
            "statin therapy cholesterol management",
        ]
        metadatas = [{"guideline": "ADA"}, {"guideline": "AHA"}, {"guideline": "ACC"}, {"guideline": "ADA"}, {"guideline": "ACC"}]
        ids = ["chunk_0", "chunk_1", "chunk_2", "chunk_3", "chunk_4"]
        tokenized = [d.lower().split() for d in docs]

        with tempfile.TemporaryDirectory() as tmpdir:
            bm25_path = Path(tmpdir) / "bm25_index.json"
            bm25_path.write_text(json.dumps({
                "documents": docs,
                "metadatas": metadatas,
                "ids": ids,
                "tokenized": tokenized,
            }))

            with patch("app.rag.retriever.cohere.ClientV2"):
                with patch("app.rag.retriever.chromadb.PersistentClient"):
                    retriever = HybridRetriever(cohere_api_key="test", chroma_persist_dir=tmpdir)

            results = retriever._sparse_search("metformin A1c")

        assert len(results) >= 1
        assert "metformin" in results[0]["text"]
