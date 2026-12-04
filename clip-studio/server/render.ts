import path from "node:path";
import fs from "node:fs";
import { bundle } from "@remotion/bundler";
import { renderMedia, selectComposition } from "@remotion/renderer";
import { config, DATA_DIR, internalUrl, ROOT } from "./config";
import { jobDir, listTracks, loadCaptions, type Clip, type Job } from "./store";
import type { ClipProps } from "../src/remotion/types";

let serveUrl: Promise<string> | null = null;

/** Empacota o projeto Remotion uma única vez (fica em cache durante a execução) */
const getServeUrl = () => {
  serveUrl ??= bundle({
    entryPoint: path.join(ROOT, "src/remotion/index.ts"),
    publicDir: path.join(ROOT, "remotion-public"),
    onProgress: (p) => p % 25 === 0 && console.log(`[remotion] empacotando ${p}%`),
  }).catch((e) => {
    serveUrl = null;
    throw e;
  });
  return serveUrl;
};

/** Pré-aquece o bundle ao iniciar o servidor */
export const warmupRenderer = () => getServeUrl().then(() => console.log("[remotion] bundle pronto"));

const rel = (abs: string) => path.relative(DATA_DIR, abs);

export const buildClipProps = (job: Job, clip: Clip): ClipProps => {
  const tracks = listTracks();
  const s = clip.settings;
  const music = s.musicTrackId ? tracks.find((t) => t.id === s.musicTrackId) : undefined;
  const sfx = s.sfxTrackId ? tracks.find((t) => t.id === s.sfxTrackId) : undefined;
  const captions = loadCaptions(job.id);
  const from = Math.min(...clip.segments.map((x) => x.startMs)) - 1000;
  const to = Math.max(...clip.segments.map((x) => x.endMs)) + 1000;
  return {
    src: internalUrl(rel(path.join(jobDir(job.id), job.videoFile!))),
    bgSrc: fs.existsSync(path.join(jobDir(job.id), "background.mp4"))
      ? internalUrl(rel(path.join(jobDir(job.id), "background.mp4")))
      : null,
    segments: clip.segments,
    transitions: clip.transitions,
    transitionFrames: s.transitionFrames,
    // só as palavras dentro do intervalo do corte (deixa as props leves)
    captions: captions.filter((c) => c.endMs >= from && c.startMs <= to),
    showCaptions: s.showCaptions,
    captionStyle: s.captionStyle,
    highlightColor: s.highlightColor,
    emphasisWords: clip.emphasisWords,
    hook: clip.hook,
    layout: s.layout,
    focusX: s.focusX,
    musicSrc: music ? internalUrl(rel(path.join(DATA_DIR, "library", music.file))) : null,
    musicVolume: s.musicVolume,
    sfxSrc: sfx ? internalUrl(rel(path.join(DATA_DIR, "library", sfx.file))) : null,
    sfxVolume: s.sfxVolume,
  };
};

export const renderClip = async (job: Job, clip: Clip, onProgress: (p: number) => void) => {
  const url = await getServeUrl();
  const inputProps = buildClipProps(job, clip);
  const composition = await selectComposition({
    serveUrl: url,
    id: "VerticalClip",
    inputProps,
    browserExecutable: config.browserExecutable,
  });
  const outDir = path.join(jobDir(job.id), "renders");
  fs.mkdirSync(outDir, { recursive: true });
  // nome novo a cada render: no Windows não dá para sobrescrever um vídeo aberto na prévia
  const file = `${clip.id}-${Date.now()}.mp4`;
  const tmp = path.join(outDir, `${clip.id}.tmp.mp4`);
  await renderMedia({
    composition,
    serveUrl: url,
    codec: "h264",
    crf: 20,
    audioBitrate: "192k",
    outputLocation: tmp,
    inputProps,
    concurrency: config.renderConcurrency,
    browserExecutable: config.browserExecutable,
    chromiumOptions: { gl: "swangle" },
    onProgress: ({ progress }) => onProgress(progress),
  });
  fs.renameSync(tmp, path.join(outDir, file));
  // apaga versões anteriores deste corte (se alguma estiver aberta, fica para a próxima)
  for (const f of fs.readdirSync(outDir)) {
    if (f.startsWith(`${clip.id}-`) && f !== file) {
      try {
        fs.rmSync(path.join(outDir, f), { force: true });
      } catch {}
    }
  }
  return path.join("renders", file);
};
