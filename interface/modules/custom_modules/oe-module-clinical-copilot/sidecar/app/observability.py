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


def flush() -> None:
    """Flush any pending LangFuse events."""
    lf = get_langfuse()
    if lf:
        lf.flush()
