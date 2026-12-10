"""CLI entry point to extract ICU clinical episodes into a cPanel-ready JSON batch."""

from __future__ import annotations

import argparse
import json
import os
import sys
from datetime import datetime, timezone
from typing import Any

# Ensure sibling imports work regardless of current working directory
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from episode_merger import build_episodes
from inventory import scan_source
from readers import DocComReader
from taxonomy import load_taxonomy


def run_extraction(
    source_path: str,
    output_path: str | None = None,
    use_word_com: bool = True,
) -> tuple[str, dict[str, Any]]:
    """Run the full deterministic extraction pipeline and write JSON output."""
    rules = load_taxonomy()
    folders, inv_stats = scan_source(source_path)

    has_doc = any(entry.ext == ".doc" for f in folders for entry in f.files)
    doc_reader = DocComReader() if (use_word_com and has_doc) else None
    try:
        episodes, merge_stats = build_episodes(folders, rules, doc_reader=doc_reader)
    finally:
        if doc_reader is not None:
            doc_reader.close()

    if output_path is None:
        base_name = os.path.splitext(os.path.basename(os.path.abspath(source_path)))[0]
        output_dir = os.path.dirname(os.path.abspath(source_path))
        output_path = os.path.join(output_dir, f"lote_{base_name}.json")

    payload: dict[str, Any] = {
        "schema_version": "1.0",
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "source_name": os.path.basename(os.path.abspath(source_path)),
        "stats": {**inv_stats, **merge_stats},
        "episodes": episodes,
    }

    with open(output_path, "w", encoding="utf-8") as handle:
        json.dump(payload, handle, ensure_ascii=False, indent=2)

    return output_path, payload["stats"]


def main() -> None:
    parser = argparse.ArgumentParser(
        description="Extractor local UCI -> genera lote JSON listo para subir a cPanel PHP."
    )
    parser.add_argument("source", help="Ruta a carpeta (ej. ./2024) o archivo .zip")
    parser.add_argument("-o", "--output", default=None, help="Ruta de salida del archivo .json")
    parser.add_argument(
        "--no-word-com",
        action="store_true",
        help="No abrir Microsoft Word para leer .doc antiguos",
    )
    args = parser.parse_args()

    out_path, stats = run_extraction(
        args.source, output_path=args.output, use_word_com=not args.no_word_com
    )
    print("Extracción completada:")
    for k, v in stats.items():
        print(f"  - {k}: {v}")
    print(f"Archivo JSON generado: {out_path}")


if __name__ == "__main__":
    main()
