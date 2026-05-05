"""Environment configuration for the sidecar service."""

from pydantic_settings import BaseSettings


class Settings(BaseSettings):
    """Sidecar configuration loaded from environment variables."""

    copilot_anthropic_api_key: str = ""
    cohere_api_key: str = ""
    chroma_persist_dir: str = "data/chroma"
    corpus_dir: str = "app/rag/corpus"
    log_level: str = "info"
    langfuse_public_key: str = ""
    langfuse_secret_key: str = ""
    langfuse_host: str = "https://cloud.langfuse.com"

    model_config = {"env_file": ".env", "env_prefix": "", "case_sensitive": False}


settings = Settings()
