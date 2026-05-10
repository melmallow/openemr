"""Tests for LangGraph graph assembly and supervisor routing."""

from contextlib import contextmanager
from unittest.mock import patch, MagicMock

from app.graph import run_extraction, run_retrieval, run_orchestration
from app.nodes.supervisor import _needs_guideline_evidence, _needs_prognostic_evidence, supervisor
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

    def test_run_orchestration_data_lookup_skips_evidence_retriever(self) -> None:
        """Data-lookup messages should route supervisor → synthesizer directly."""
        with patch("app.graph._build_full_graph") as mock_build:
            mock_graph = MagicMock()
            mock_graph.invoke.return_value = {
                "final_answer": "She is on Metformin, Warfarin, Lisinopril.",
                "citations": [],
                "tool_trace": [
                    {"node": "supervisor"},
                    {"node": "synthesizer"},
                ],
                "evidence_chunks": [],
                "extracted_data": None,
            }
            mock_build.return_value = mock_graph

            result = run_orchestration(
                message="What medications is she on?",
                patient_uuid="patient-1",
                request_id="req-2",
            )

            assert result["final_answer"] == "She is on Metformin, Warfarin, Lisinopril."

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


class TestGuidelineIntentClassifier:
    """Unit tests for _needs_guideline_evidence()."""

    # --- questions that SHOULD trigger the evidence retriever ---

    def test_should_triggers(self) -> None:
        assert _needs_guideline_evidence("Should we adjust her Metformin dose?")

    def test_recommend_triggers(self) -> None:
        assert _needs_guideline_evidence("What do the guidelines recommend for CKD patients?")

    def test_guideline_triggers(self) -> None:
        assert _needs_guideline_evidence("What does the guideline say about Warfarin in Afib?")

    def test_appropriate_triggers(self) -> None:
        assert _needs_guideline_evidence("Is her Lisinopril dose appropriate given CKD stage 3?")

    def test_contraindicated_triggers(self) -> None:
        assert _needs_guideline_evidence("Is Metformin contraindicated at this eGFR?")

    def test_target_triggers(self) -> None:
        assert _needs_guideline_evidence("What is the blood pressure target for a diabetic CKD patient?")

    def test_goal_triggers(self) -> None:
        assert _needs_guideline_evidence("What A1c goal should we aim for?")

    def test_safe_to_triggers(self) -> None:
        assert _needs_guideline_evidence("Is it safe to continue Warfarin with her new medications?")

    def test_first_line_triggers(self) -> None:
        assert _needs_guideline_evidence("What is the first-line treatment for Afib rate control?")

    def test_standard_of_care_triggers(self) -> None:
        assert _needs_guideline_evidence("What is the standard of care for CKD stage 3 and hypertension?")

    def test_case_insensitive(self) -> None:
        assert _needs_guideline_evidence("SHOULD we switch her anticoagulant?")

    # --- questions that should NOT trigger the evidence retriever ---

    def test_medication_list_does_not_trigger(self) -> None:
        assert not _needs_guideline_evidence("What medications is she on?")

    def test_allergy_list_does_not_trigger(self) -> None:
        assert not _needs_guideline_evidence("Show me her allergies.")

    def test_brief_does_not_trigger(self) -> None:
        assert not _needs_guideline_evidence("Brief me on this patient.")

    def test_last_visit_does_not_trigger(self) -> None:
        assert not _needs_guideline_evidence("When was her last visit?")

    def test_lab_lookup_does_not_trigger(self) -> None:
        assert not _needs_guideline_evidence("What were her last lab results?")

    def test_demographics_does_not_trigger(self) -> None:
        assert not _needs_guideline_evidence("What is her date of birth?")

    def test_empty_message_does_not_trigger(self) -> None:
        assert not _needs_guideline_evidence("")


class TestPrognosticIntentClassifier:
    """Unit tests for _needs_prognostic_evidence()."""

    def test_prognosis_triggers(self) -> None:
        assert _needs_prognostic_evidence("What is the prognosis for stage 2 breast cancer?")

    def test_prognostic_triggers(self) -> None:
        assert _needs_prognostic_evidence("What prognostic factors should we consider?")

    def test_survival_rate_triggers(self) -> None:
        assert _needs_prognostic_evidence("What is the 5-year survival rate?")

    def test_life_expectancy_triggers(self) -> None:
        assert _needs_prognostic_evidence("What is the life expectancy for COPD patients?")

    def test_mortality_triggers(self) -> None:
        assert _needs_prognostic_evidence("What is the mortality rate for this condition?")

    def test_staging_triggers(self) -> None:
        assert _needs_prognostic_evidence("What staging applies to this tumor?")

    def test_nyha_triggers(self) -> None:
        assert _needs_prognostic_evidence("What NYHA class fits these symptoms?")

    def test_charlson_triggers(self) -> None:
        assert _needs_prognostic_evidence("What is the Charlson comorbidity index?")

    def test_meld_triggers(self) -> None:
        assert _needs_prognostic_evidence("What MELD score is significant?")

    def test_gold_stage_triggers(self) -> None:
        assert _needs_prognostic_evidence("What GOLD stage is this COPD patient?")

    def test_five_year_survival_triggers(self) -> None:
        assert _needs_prognostic_evidence("What is the five-year survival for colon cancer?")

    def test_median_survival_triggers(self) -> None:
        assert _needs_prognostic_evidence("What is the median survival for stage 4 lung cancer?")

    def test_expected_outcome_triggers(self) -> None:
        assert _needs_prognostic_evidence("What is the expected outcome for this condition?")

    def test_medication_list_does_not_trigger(self) -> None:
        assert not _needs_prognostic_evidence("What medications is she on?")

    def test_lab_results_does_not_trigger(self) -> None:
        assert not _needs_prognostic_evidence("Show me her lab results.")

    def test_empty_does_not_trigger(self) -> None:
        assert not _needs_prognostic_evidence("")

    def test_allergy_does_not_trigger(self) -> None:
        assert not _needs_prognostic_evidence("What allergies does the patient have?")


class TestSupervisorRouting:
    """Unit tests for supervisor() routing decisions."""

    def _base_state(self, message: str = "") -> CopilotState:
        return {
            "patient_uuid": "patient-1",
            "user_message": message,
            "doc_file": None,
            "doc_type": None,
            "document_id": "",
            "extracted_data": None,
            "evidence_chunks": [],
            "tool_trace": [],
            "final_answer": None,
            "citations": [],
            "patient_context": "",
            "document_references": [],
            "request_id": "req-1",
            "error": None,
        }

    def test_data_lookup_routes_to_synthesizer(self) -> None:
        """Non-guideline questions bypass evidence retriever."""
        state = self._base_state("What medications is she on?")
        result = supervisor(state)
        assert result["_next"] == ["synthesizer"]

    def test_guideline_question_routes_to_evidence_retriever(self) -> None:
        """Guideline-intent questions route to evidence_retriever."""
        state = self._base_state("Should we adjust her Metformin given CKD stage 3?")
        result = supervisor(state)
        assert "evidence_retriever" in result["_next"]
        assert "synthesizer" not in result["_next"]

    def test_doc_upload_routes_to_intake_extractor(self) -> None:
        """An unextracted document always routes to intake_extractor."""
        state = self._base_state("Process this intake form.")
        state["doc_file"] = b"fake-pdf-bytes"
        result = supervisor(state)
        assert "intake_extractor" in result["_next"]

    def test_doc_upload_with_guideline_question_routes_to_both(self) -> None:
        """Document + guideline question triggers both workers."""
        state = self._base_state("What should we adjust based on this intake form?")
        state["doc_file"] = b"fake-pdf-bytes"
        result = supervisor(state)
        assert "intake_extractor" in result["_next"]
        assert "evidence_retriever" in result["_next"]

    def test_already_extracted_skips_intake_extractor(self) -> None:
        """A previously extracted document does not re-trigger intake_extractor."""
        state = self._base_state("Should we adjust her dose?")
        state["doc_file"] = b"fake-pdf-bytes"
        state["extracted_data"] = {"chief_concern": "Ankle swelling"}
        result = supervisor(state)
        assert "intake_extractor" not in result["_next"]
        assert "evidence_retriever" in result["_next"]

    def test_trace_entry_appended(self) -> None:
        """Supervisor always appends a trace entry."""
        state = self._base_state("What is her A1c?")
        result = supervisor(state)
        assert len(result["tool_trace"]) == 1
        assert result["tool_trace"][0]["node"] == "supervisor"

    def test_supervisor_propagates_span_id_to_workers(self) -> None:
        """Supervisor forwards its span_id as parent_observation_id for worker spans."""

        @contextmanager
        def fake_trace_span(**_kwargs):
            yield {"span_id": "span-supervisor-123", "span": None}

        state = self._base_state("Should we adjust her Metformin given CKD stage 3?")
        state["parent_observation_id"] = "sidecar-parent-1"

        with patch("app.nodes.supervisor.trace_span", fake_trace_span):
            result = supervisor(state)

        assert result["parent_observation_id"] == "span-supervisor-123"

    def test_prognostic_question_routes_to_evidence_retriever(self) -> None:
        """Prognostic-intent questions route to evidence_retriever with prognosis collection."""
        state = self._base_state("What is the 5-year survival rate for stage 3 colon cancer?")
        result = supervisor(state)
        assert "evidence_retriever" in result["_next"]
        assert result.get("retrieval_collection") == "prognosis"

    def test_guideline_and_prognostic_routes_to_both(self) -> None:
        """A question with both guideline and prognostic intent sets collection to 'both'."""
        state = self._base_state("What is the recommended staging and survival rate for this cancer?")
        result = supervisor(state)
        assert "evidence_retriever" in result["_next"]
        assert result.get("retrieval_collection") == "both"
