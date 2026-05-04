"""Tests for LangGraph graph assembly."""

from unittest.mock import patch, MagicMock

from app.graph import run_extraction, run_retrieval, run_orchestration
from app.state import CopilotState


class TestGraphFunctions:
    def test_run_extraction_calls_graph(self) -> None:
        """run_extraction invokes the extraction subgraph."""
        with patch("app.graph._build_extraction_graph") as mock_build:
            mock_graph = MagicMock()
            mock_graph.invoke.return_value = {
                "extracted_data": {"results": []},
                "citations": [],
                "tool_trace": [{"node": "intake_extractor"}],
            }
            mock_build.return_value = mock_graph

            result = run_extraction(
                file_b64="dGVzdA==",  # base64 of "test"
                doc_type="lab_pdf",
                patient_uuid="patient-1",
                request_id="req-1",
            )

            assert "extracted_data" in result
            assert "tool_trace" in result

    def test_run_retrieval_calls_graph(self) -> None:
        """run_retrieval invokes the retrieval subgraph."""
        with patch("app.graph._build_retrieval_graph") as mock_build:
            mock_graph = MagicMock()
            mock_graph.invoke.return_value = {
                "evidence_chunks": [{"text": "Guideline..."}],
                "citations": [],
                "tool_trace": [{"node": "evidence_retriever"}],
            }
            mock_build.return_value = mock_graph

            result = run_retrieval(query="A1c target?", context={}, request_id="req-1")

            assert "evidence_chunks" in result
            assert len(result["evidence_chunks"]) == 1

    def test_run_orchestration_full_flow(self) -> None:
        """run_orchestration runs supervisor → workers → synthesizer."""
        with patch("app.graph._build_full_graph") as mock_build:
            mock_graph = MagicMock()
            mock_graph.invoke.return_value = {
                "final_answer": "Based on the guidelines...",
                "citations": [{"source_type": "guideline"}],
                "tool_trace": [
                    {"node": "supervisor"},
                    {"node": "evidence_retriever"},
                    {"node": "synthesizer"},
                ],
                "evidence_chunks": [],
                "extracted_data": None,
            }
            mock_build.return_value = mock_graph

            result = run_orchestration(
                message="What should I pay attention to?",
                patient_uuid="patient-1",
                request_id="req-1",
            )

            assert result["final_answer"] == "Based on the guidelines..."
            assert len(result["tool_trace"]) == 3
