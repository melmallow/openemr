"""One-shot script to index the clinical guideline corpus."""

import argparse
import sys
from pathlib import Path

# Add parent to path so app imports work
sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

from app.rag.indexer import COLLECTION_NAME, index_corpus


def main() -> None:
    parser = argparse.ArgumentParser(description="Index clinical corpus into ChromaDB")
    parser.add_argument(
        "--collection",
        default=COLLECTION_NAME,
        help=f"Chroma collection name (default: {COLLECTION_NAME})",
    )
    parser.add_argument(
        "--corpus-dir",
        default=None,
        help="Path to corpus directory (default: app/rag/corpus)",
    )
    args = parser.parse_args()

    corpus_dir = args.corpus_dir
    if corpus_dir is None and args.collection == "prognosis":
        corpus_dir = "app/rag/corpus/prognosis"

    count = index_corpus(corpus_dir=corpus_dir, collection_name=args.collection)
    if count == 0:
        print("No chunks indexed. Check that corpus_dir has PDF/TXT files.")
        sys.exit(1)
    print(f"Successfully indexed {count} chunks into collection '{args.collection}'.")


if __name__ == "__main__":
    main()
