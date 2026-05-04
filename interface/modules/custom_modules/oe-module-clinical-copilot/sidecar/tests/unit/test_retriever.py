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
