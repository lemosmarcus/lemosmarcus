// Gera data/timeline.json com os slides a partir de uma lista de tempos.
// Uso: node scripts/make-timeline.mjs marcacoes.csv
// marcacoes.csv (uma linha por evento, tempo em mm:ss ou segundos):
//   slide,00:12            -> próximo slide (slide-001, 002...) aparece em 0:12
//   slide,01:05,slide      -> idem, com transição "slide" (fade|slide|none)
//   video,12:30,demo.mp4,45 -> vídeo public/videos/demo.mp4 (45 s) em tela cheia em 12:30
import fs from "node:fs";
const [, , csv] = process.argv;
if (!csv) throw new Error("uso: node scripts/make-timeline.mjs marcacoes.csv");
const tl = JSON.parse(fs.readFileSync("data/timeline.json", "utf8"));
const sec = (s) => (s.includes(":") ? s.split(":").reduce((a, p) => a * 60 + Number(p), 0) : Number(s));
tl.slides = [];
tl.videos = [];
let n = 0;
for (const line of fs.readFileSync(csv, "utf8").split("\n")) {
  const [kind, at, a, b] = line.split(",").map((x) => x?.trim());
  if (!kind || kind.startsWith("#")) continue;
  if (kind === "slide") {
    n += 1;
    const s = { at: sec(at), file: `slide-${String(n).padStart(3, "0")}.png` };
    if (a) s.transition = a;
    tl.slides.push(s);
  } else if (kind === "video") {
    tl.videos.push({ at: sec(at), file: a, duration: Number(b) });
  }
}
fs.writeFileSync("data/timeline.json", JSON.stringify(tl, null, 2) + "\n");
console.log(`${tl.slides.length} slides, ${tl.videos.length} vídeos`);
