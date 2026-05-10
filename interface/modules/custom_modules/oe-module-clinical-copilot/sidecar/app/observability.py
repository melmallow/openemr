"""LangFuse observability integration for the sidecar.

Uses the LangFuse Python SDK v3+ OpenTelemetry API. Spans, generations, and
scores all attach to a parent trace whose ID is supplied by the PHP
orchestrator via the request_id field. The PHP side already creates the
trace (and the surrounding ``sidecar_orchestrate`` span) via direct REST
calls, so this module's job is purely to add child observations under the
same trace_id.

Why this file exists:
    The sidecar runs LangGraph nodes in a single process; instrumenting each
    node lets us see supervisor routing, retrieval hit-counts, and the
    synthesizer LLM call as nested observations in the LangFuse Tracing UI
    next to the PHP-emitted ``copilot_request`` and ``sidecar_orchestrate``
    spans. Without this, the trace stops at the sidecar boundary.

Compatibility note:
    The previous implementation used the v2 ``lf.trace(id=...).span(...)``
    API which was removed in langfuse 3.0 (the SDK switched to OTel). All
    v2 calls raised AttributeError that was silently swallowed by the
    ``except Exception`` handler — which is why no sidecar observations
    were reaching LangFuse.
"""

import logging
from contextlib import contextmanager
from typing import Any, Generator

from app.config import settings

logger = logging.getLogger(__name__)

_langfuse: Any = None


def get_langfuse() -> Any:
    """Lazy-initialize the LangFuse client (v3+ OTel-based)."""
    global _langfuse
    if _langfuse is None and settings.langfuse_public_key:
        from langfuse import Langfuse

        _langfuse = Langfuse(
            public_key=settings.langfuse_public_key,
            secret_key=settings.langfuse_secret_key,
            host=settings.langfuse_host,
        )
    return _langfuse


def _trace_context(parent_id: str, parent_observation_id: str = "") -> dict[str, str] | None:
    """Build a TraceContext dict for langfuse v3+ with optional parent span.

    The PHP orchestrator generates request_id via ``bin2hex(random_bytes(16))``
    which produces exactly the 32-char lowercase hex format that the W3C
    Trace Context spec (and therefore LangFuse + OTel) expect.
    """
    if not parent_id or len(parent_id) != 32:
        return None
    context: dict[str, str] = {"trace_id": parent_id}
    if parent_observation_id and len(parent_observation_id) == 32:
        context["parent_span_id"] = parent_observation_id
    return context


@contextmanager
def trace_span(
    name: str,
    parent_id: str = "",
    parent_observation_id: str = "",
    metadata: dict[str, Any] | None = None,
) -> Generator[dict[str, Any], None, None]:
    """Context manager that records a SPAN observation under ``parent_id``.

    Yields a dict with ``span_id``, ``trace_id``, and ``span`` (the live
    LangfuseSpan, or None when LangFuse is disabled). Callers can call
    ``span_info["span"].update(metadata=...)`` from inside the with block
    to attach metrics that aren't known until after the work runs.
    """
    info: dict[str, Any] = {"span_id": "", "trace_id": parent_id, "span": None}

    lf = get_langfuse()
    if lf is None:
        yield info
        return

    try:
        with lf.start_as_current_observation(
            name=name,
            as_type="span",
            trace_context=_trace_context(parent_id, parent_observation_id),
            metadata=metadata or {},
        ) as span:
            info["span"] = span
            info["span_id"] = getattr(span, "id", "")
            info["trace_id"] = parent_id
            yield info
    except Exception as e:
        logger.warning("LangFuse span failed for %s", name, exc_info=e)
        yield info


@contextmanager
def trace_generation(
    name: str,
    model: str,
    parent_id: str = "",
    parent_observation_id: str = "",
    input_tokens: int = 0,
    output_tokens: int = 0,
    metadata: dict[str, Any] | None = None,
) -> Generator[dict[str, Any], None, None]:
    """Context manager that records a GENERATION observation under ``parent_id``.

    A generation is the LangFuse observation type that surfaces in the
    Tracing UI's model column and powers the cost dashboards via the
    built-in pricing table. ``usage_details`` populates token counts; cost
    is auto-computed by LangFuse from ``model``.

    Yields a dict with ``generation_id``, ``trace_id``, and ``generation``
    (the live LangfuseGeneration, or None when LangFuse is disabled).
    """
    info: dict[str, Any] = {
        "generation_id": "",
        "trace_id": parent_id,
        "generation": None,
    }

    lf = get_langfuse()
    if lf is None:
        yield info
        return

    try:
        with lf.start_as_current_observation(
            name=name,
            as_type="generation",
            trace_context=_trace_context(parent_id, parent_observation_id),
            model=model,
            usage_details={"input": input_tokens, "output": output_tokens},
            metadata=metadata or {},
        ) as gen:
            info["generation"] = gen
            info["generation_id"] = getattr(gen, "id", "")
            info["trace_id"] = parent_id
            yield info
    except Exception as e:
        logger.warning("LangFuse generation failed for %s", name, exc_info=e)
        yield info


def log_eval_scores(trace_id: str, scores: dict[str, Any]) -> None:
    """Push per-encounter eval outcome scores onto the parent trace.

    Each bool entry becomes a numeric score (1.0 = pass, 0.0 = fail) on
    the trace identified by ``trace_id``. None values (not-applicable
    checks) are skipped. No-ops silently when LangFuse is not configured
    or when ``trace_id`` is empty.
    """
    lf = get_langfuse()
    if lf is None or not trace_id:
        return

    try:
        for name, value in scores.items():
            if not isinstance(value, bool):
                continue
            lf.create_score(
                trace_id=trace_id,
                name=name,
                value=1.0 if value else 0.0,
                data_type="NUMERIC",
                comment="live eval — deterministic",
            )
    except Exception as e:
        logger.warning("LangFuse eval score logging failed", exc_info=e)


def flush() -> None:
    """Flush any pending LangFuse events (used in tests / shutdown)."""
    lf = get_langfuse()
    if lf is not None:
        try:
            lf.flush()
        except Exception as e:
            logger.warning("LangFuse flush failed", exc_info=e)
