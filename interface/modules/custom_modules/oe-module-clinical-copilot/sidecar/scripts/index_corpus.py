"""One-shot script to index the clinical guideline corpus."""

import sys
from pathlib import Path

# Add parent to path so app imports work
sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

from app.rag.indexer import index_corpus


def main() -> None:
    count = index_corpus()
    if count == 0:
        print("No chunks indexed. Check that corpus_dir has PDF/TXT files.")
        sys.exit(1)
    print(f"Successfully indexed {count} chunks.")


if __name__ == "__main__":
    main()
