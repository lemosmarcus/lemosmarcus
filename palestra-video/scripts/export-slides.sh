#!/usr/bin/env bash
# Converte um .pptx em PNGs 1920x1080 em public/slides/slide-001.png, slide-002.png...
# Requisitos: LibreOffice (soffice) e poppler (pdftoppm).
# Uso: scripts/export-slides.sh minha-palestra.pptx
# Dica: se o PowerPoint estiver instalado, exportar como PDF por ele preserva melhor as fontes.
set -euo pipefail
IN="${1:?uso: $0 arquivo.pptx|arquivo.pdf}"
OUT="$(dirname "$0")/../public/slides"
mkdir -p "$OUT"
TMP="$(mktemp -d)"
if [[ "$IN" == *.pdf ]]; then cp "$IN" "$TMP/deck.pdf"; else
  soffice --headless --convert-to pdf --outdir "$TMP" "$IN" >/dev/null
  mv "$TMP"/*.pdf "$TMP/deck.pdf"
fi
pdftoppm -png -scale-to-x 1920 -scale-to-y 1080 "$TMP/deck.pdf" "$TMP/s"
i=1
for f in "$TMP"/s-*.png; do
  mv "$f" "$OUT/$(printf 'slide-%03d.png' "$i")"; i=$((i+1))
done
echo "$((i-1)) slides exportados para $OUT"
