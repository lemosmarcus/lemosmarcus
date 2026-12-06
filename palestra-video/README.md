# Palestra: câmera principal + slides na TV + vídeos em tela cheia

Composição `Palestra` (Remotion), dirigida por `data/timeline.json`.

- **Câmera principal** (`public/speaker.mp4`) durante toda a palestra.
- **Slides** em uma TV (moldura) ou encaixados em perspectiva na TV real da gravação, com transição (`fade`, `slide`, `none`).
- **Vídeos** em tela cheia (`public/videos/`), com fade e o áudio do palestrante silenciado enquanto tocam.

## Passo a passo

1. Coloque a gravação bruta em `public/speaker.mp4` e os vídeos em `public/videos/`.
2. Exporte os slides: `npm run slides -- minha-palestra.pptx` (precisa de LibreOffice + poppler; ou passe um PDF).
   Gera `public/slides/slide-001.png`, `slide-002.png`...
3. Marque os tempos (segundos da gravação bruta) em `data/timeline.json`, ou crie um CSV e rode
   `node scripts/make-timeline.mjs marcacoes.csv` (formato no cabeçalho do script).
4. Ajuste `width`, `height`, `fps` e `durationSeconds` ao vídeo bruto.
5. Pré-visualize: `npm run dev` (abre o Studio, composição `Palestra`).
6. Renderize: `npm run render` (saída em `out/palestra.mp4`).

## Modos da TV (`tv` no timeline)

```json
{ "mode": "overlay", "x": 1180, "y": 90, "width": 680, "bezel": 14 }
```
Moldura desenhada pelo Remotion, posição fixa (px sobre 1920x1080).

```json
{ "mode": "corner-pin", "corners": [{"x":1100,"y":150},{"x":1700,"y":110},{"x":1700,"y":430},{"x":1100,"y":400}] }
```
Cantos da tela da TV na gravação (topo-esq, topo-dir, base-dir, base-esq), com câmera fixa.
