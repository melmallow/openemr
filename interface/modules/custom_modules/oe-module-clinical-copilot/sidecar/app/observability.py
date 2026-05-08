"""LangFuse observability integration for the sidecar."""

import logging
from contextlib import contextmanager
from typing import Any, Generator

from app.config import settings

logger = logging.getLogger(__name__)

_langfuse = None


def get_langfuse():
    """Lazy-initialize LangFuse client."""
    global _langfuse
    if _langfuse is None and settings.langfuse_public_key:
        from langfuse import Langfuse

        _langfuse = Langfuse(
            public_key=settings.langfuse_public_key,
            secret_key=settings.langfuse_secret_key,
            host=settings.langfuse_host,
        )
    return _langfuse


@contextmanager
def trace_span(
    name: str,
    parent_id: str = "",
    metadata: dict[str, Any] | None = None,
) -> Generator[dict[str, str], None, None]:
    """Context manager for tracing a span. Yields span info dict."""
    lf = get_langfuse()
    span_info: dict[str, str] = {"span_id": "", "trace_id": parent_id}

    if lf is None:
        yield span_info
        return

    try:
        if parent_id:
            trace = lf.trace(id=parent_id, name=name)
        else:
            trace = lf.trace(name=name)

        span = trace.span(name=name, metadata=metadata or {})
        span_info["span_id"] = span.id
        span_info["trace_id"] = trace.id
        yield span_info
        span.end()
    except Exception as e:
        logger.warning("LangFuse span failed", exc_info=e)
        yield span_info


@contextmanager
def trace_generation(
    name: str,
    model: str,
    parent_id: str = "",
    input_tokens: int = 0,
    output_tokens: int = 0,
    metadata: dict[str, Any] | None = None,
) -> Generator[dict[str, str], None, None]:
    """Context manager for a LangFuse generation (LLM call with cost tracking).

    Creates a GENERATION-type observation so LangFuse can auto-compute cost
    from the model name and token counts using its built-in pricing table.
    Unlike trace_span (SPAN type), generations surface in the Tracing UI under
    the Provided Model Name filter and contribute to the cost dashboards.

    Yields a dict with ``generation_id`` and ``trace_id`` for downstream use.
    Falls back to a no-op yield when LangFuse is not configured.
    """
    lf = get_langfuse()
    gen_info: dict[str, str] = {"generation_id": "", "trace_id": parent_id}

    if lf is None:
        yield gen_info
        return

    try:
        if parent_id:
            trace = lf.trace(id=parent_id, name=name)
        else:
            trace = lf.trace(name=name)

        generation = trace.generation(
            name=name,
            model=model,
            usage={
                "input": input_tokens,
                "output": output_tokens,
                "unit": "TOKENS",
            },
            metadata=metadata or {},
        )
        gen_info["generation_id"] = generation.id
        gen_info["trace_id"] = trace.id
        yield gen_info
        generation.end()
    except Exception as e:
        logger.warning("LangFuse generation failed", exc_info=e)
        yield gen_info


def log_eval_scores(trace_id: str, scores: dict[str, Any]) -> None:
    """Push per-encounter eval outcome scores to LangFuse.

    Each key in *scores* whose value is a bool becomes a named score on the
    trace (1.0 = pass, 0.0 = fail).  None values (not-applicable checks) are
    skipped.  This surfaces eval quality alongside cost and latency in the
    LangFuse Tracing UI without requiring a separate eval run.

    No-ops silently when LangFuse is not configured.
    """
    lf = get_langfuse()
    if lf is None or not trace_id:
        return

    try:
        for name, value in scores.items():
            if not isinstance(value, bool):
                continue  # skip None (not applicable) and non-bool fields
            lf.score(
                trace_id=trace_id,
                name=name,
                value=1.0 if value else 0.0,
                comment="live eval — deterministic",
            )
    except Exception as e:
        logger.warning("LangFuse eval score logging failed", exc_info=e)


def flush() -> None:
    """Flush any pending LangFuse events."""
    lf = get_langfuse()
    if lf:
        lf.flush()
