import fs from "node:fs";
import path from "node:path";
import { analyzeTranscript } from "./claude";
import { downloadYoutube, extractWav, makeBlurredBackground, normalizeVideo, probeDurationMs } from "./media";
import { renderClip } from "./render";
import { transcribeWav, writeTranscriptFiles } from "./transcribe";
import { jobDir, loadCaptions, loadJob, updateJob, type JobStatus } from "./store";

/** Fila simples: executa uma tarefa de cada vez (vídeo pesa na CPU). */
class SerialQueue {
  private tail: Promise<unknown> = Promise.resolve();
  push<T>(task: () => Promise<T>) {
    const p = this.tail.then(task, task);
    this.tail = p.catch(() => undefined);
    return p;
  }
}

const processingQueue = new SerialQueue();
const renderQueue = new SerialQueue();

const throttle = (fn: (p: number) => void) => {
  let last = -1;
  return (p: number) => {
    const pct = Math.floor(p * 100);
    if (pct !== last) {
      last = pct;
      fn(p);
    }
  };
};

const setStage = (id: string, status: JobStatus, message: string, progress = 0) =>
  updateJob(id, { status, message, progress, error: undefined });

/** Baixa/normaliza → transcreve → pede os cortes ao Claude */
export const enqueueProcessing = (id: string) => {
  setStage(id, "queued", "Na fila");
  return processingQueue.push(async () => {
    try {
      let job = loadJob(id)!;
      const dir = jobDir(id);
      let raw = path.join(dir, job.source.filename ?? "");

      if (!job.videoFile) {
        if (job.source.type === "youtube") {
          setStage(id, "downloading", "Baixando do YouTube…");
          const dl = await downloadYoutube(
            job.source.url!,
            dir,
            throttle((p) => updateJob(id, { progress: p })),
          );
          raw = dl.file;
          if (dl.title && !job.title) updateJob(id, { title: dl.title });
        }
        const durationMs = await probeDurationMs(raw);
        setStage(id, "downloading", "Preparando o vídeo…");
        await normalizeVideo(raw, path.join(dir, "source.mp4"), durationMs, throttle((p) => updateJob(id, { progress: p })));
        fs.rmSync(raw, { force: true });
        await makeBlurredBackground(path.join(dir, "source.mp4"), path.join(dir, "background.mp4"));
        job = updateJob(id, { videoFile: "source.mp4", durationMs });
      }

      if (!loadCaptions(id).length) {
        setStage(id, "transcribing", "Transcrevendo as falas (pode levar alguns minutos)…");
        const wav = path.join(dir, "audio.wav");
        await extractWav(path.join(dir, job.videoFile!), wav);
        const captions = await transcribeWav(
          wav,
          job.options.language,
          throttle((p) => updateJob(id, { progress: p })),
        );
        fs.rmSync(wav, { force: true });
        writeTranscriptFiles(dir, captions);
      }

      await analyze(id);
    } catch (e) {
      console.error(`[job ${id}]`, e);
      updateJob(id, { status: "error", error: (e as Error).message, message: "Erro" });
    }
  });
};

/** (Re)gera as sugestões de cortes com o Claude */
export const analyze = async (id: string) => {
  setStage(id, "analyzing", "O Claude está escolhendo os melhores trechos…", 0);
  const job = loadJob(id)!;
  const { summary, clips } = await analyzeTranscript({
    captions: loadCaptions(id),
    videoTitle: job.title,
    durationMs: job.durationMs ?? 0,
    options: job.options,
  });
  updateJob(id, (j) => {
    // mantém cortes já renderizados; substitui as sugestões não renderizadas
    j.clips = [...j.clips.filter((c) => c.render.status === "done"), ...clips];
    j.summary = summary;
    j.status = "ready";
    j.progress = 1;
    j.message = `${clips.length} cortes sugeridos`;
  });
};

export const enqueueAnalyze = (id: string) =>
  processingQueue.push(() =>
    analyze(id).catch((e) => {
      console.error(`[job ${id}]`, e);
      updateJob(id, { status: "error", error: (e as Error).message, message: "Erro" });
    }),
  );

const setRender = (id: string, clipId: string, patch: Partial<import("./store").Clip["render"]>) =>
  updateJob(id, (j) => {
    const c = j.clips.find((x) => x.id === clipId);
    if (c) c.render = { ...c.render, ...patch };
  });

export const enqueueRender = (id: string, clipId: string) => {
  setRender(id, clipId, { status: "queued", progress: 0, error: undefined });
  return renderQueue.push(async () => {
    const job = loadJob(id);
    const clip = job?.clips.find((c) => c.id === clipId);
    if (!job || !clip) return;
    try {
      setRender(id, clipId, { status: "rendering", progress: 0 });
      const file = await renderClip(job, clip, throttle((p) => setRender(id, clipId, { progress: p })));
      setRender(id, clipId, { status: "done", progress: 1, file, renderedAt: new Date().toISOString() });
    } catch (e) {
      console.error(`[render ${id}/${clipId}]`, e);
      setRender(id, clipId, { status: "error", error: (e as Error).message });
    }
  });
};
