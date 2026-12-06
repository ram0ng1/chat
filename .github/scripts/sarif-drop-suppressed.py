"""Tira do SARIF os resultados suprimidos no código (`nosemgrep`).

O Semgrep respeita o `nosemgrep`, mas ainda escreve o achado no SARIF, marcado
com `suppressions: [{"kind": "inSource"}]`. O code scanning do GitHub ignora
essa marca e abre (ou mantém aberto) o alerta. Sem este filtro, um falso
positivo revisado e marcado na linha nunca fecha.

Uso: python3 sarif-drop-suppressed.py arquivo.sarif [...]
"""

import json
import sys


def drop_suppressed(path: str) -> None:
    with open(path, encoding="utf-8") as handle:
        sarif = json.load(handle)

    dropped = 0

    for run in sarif.get("runs", []):
        results = run.get("results", [])
        kept = [result for result in results if not result.get("suppressions")]
        dropped += len(results) - len(kept)
        run["results"] = kept

    with open(path, "w", encoding="utf-8") as handle:
        json.dump(sarif, handle)

    print(f"{path}: {dropped} resultado(s) suprimido(s) removido(s)")


if __name__ == "__main__":
    for sarif_path in sys.argv[1:]:
        drop_suppressed(sarif_path)
