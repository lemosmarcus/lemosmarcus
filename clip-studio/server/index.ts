import express, { type NextFunction, type Request, type Response } from "express";
import cookieParser from "cookie-parser";
import multer from "multer";
import crypto from "node:crypto";
import fs from "node:fs";
import path from "node:path";
import { z } from "zod";
import { spawn } from "node:child_process";
import { config, DATA_DIR, INTERNAL_KEY, isLoopbackHost, LIBRARY_DIR, localMode, ROOT } from "./config";
import { apiKeyFromEnv, getApiKey, getWhisperModel, saveSettings, WHISPER_MODELS } from "./settings";
import { ensureYtDlp, isYoutubeUrl } from "./media";
import { enqueueAnalyze, enqueueProcessing, enqueueRender } from "./pipeline";
import { warmupRenderer } from "./render";
import { platformStatus, publish, type Platform } from "./social";
import { captionsToLines, ensureWhisper, resetWhisper } from "./transcribe";
import {
  defaultSettings,
  deleteJob,
  jobDir,
  listJobs,
  listTracks,
  loadCaptions,
  loadJob,
  newId,
  saveJob,
  saveTracks,
  updateJob,
  type Clip,
  type Job,
} from "./store";

if (!config.appPassword && !isLoopbackHost) {
  console.error("Para aceitar acessos de outros computadores (HOST diferente de 127.0.0.1), defina APP_PASSWORD no .env.");
  process.exit(1);
}

const app = express();
app.set("trust proxy", 1);
app.disable("x-powered-by");
app.use(express.json({ limit: "2mb" }));
app.use(cookieParser());

// ---------------- Autenticação (senha única + cookie assinado) ----------------

const COOKIE = "cs_session";
const sign = (v: string) => crypto.createHmac("sha256", config.sessionSecret).update(v).digest("hex");
const makeSession = () => {
  const exp = Date.now() + config.sessionDays * 86400_000;
  return `${exp}.${sign(String(exp))}`;
};
const validSession = (v?: string) => {
  if (!v) return false;
  const [exp, sig] = v.split(".");
  if (!exp || !sig || Number(exp) < Date.now()) return false;
  const a = Buffer.from(sig);
  const b = Buffer.from(sign(exp));
  return a.length === b.length && crypto.timingSafeEqual(a, b);
};

const attempts = new Map<string, { n: number; until: number }>();
app.post("/api/login", async (req, res) => {
  const ip = req.ip ?? "?";
  const a = attempts.get(ip);
  if (a && a.until > Date.now()) return res.status(429).json({ error: "Muitas tentativas. Aguarde alguns minutos." });
  await new Promise((r) => setTimeout(r, 400));
  const given = crypto.createHash("sha256").update(String(req.body?.password ?? "")).digest();
  const real = crypto.createHash("sha256").update(config.appPassword).digest();
  if (!crypto.timingSafeEqual(given, real)) {
    const n = (a?.n ?? 0) + 1;
    attempts.set(ip, { n, until: n >= 5 ? Date.now() + 10 * 60_000 : 0 });
    return res.status(401).json({ error: "Senha incorreta" });
  }
  attempts.delete(ip);
  res.cookie(COOKIE, makeSession(), {
    httpOnly: true,
    sameSite: "strict",
    secure: req.secure,
    maxAge: config.sessionDays * 86400_000,
  });
  res.json({ ok: true });
});

app.post("/api/logout", (_req, res) => {
  res.clearCookie(COOKIE);
  res.json({ ok: true });
});

const requireAuth = (req: Request, res: Response, next: NextFunction) =>
  localMode || validSession(req.cookies?.[COOKIE]) ? next() : res.status(401).json({ error: "Não autenticado" });

// ---------------- Arquivos internos (só para o renderizador local) ----------------

app.use("/internal/:key", (req, res, next) => {
  const local = ["127.0.0.1", "::1", "::ffff:127.0.0.1"].includes(req.socket.remoteAddress ?? "");
  if (!local || req.params.key !== INTERNAL_KEY) return res.status(404).end();
  next();
});
app.use(`/internal/${INTERNAL_KEY}`, express.static(DATA_DIR, { dotfiles: "deny", index: false }));

// ---------------- Link público temporário (o Instagram baixa o vídeo daqui) ----------------

const shareToken = (jobId: string, clipId: string, exp: number) => `${jobId}.${clipId}.${exp}.${sign(`share:${jobId}:${clipId}:${exp}`)}`;
app.get("/share/:token.mp4", (req, res) => {
  const [jobId, clipId, exp, sig] = req.params.token.split(".");
  const ok = sig && Number(exp) > Date.now() && sig === sign(`share:${jobId}:${clipId}:${exp}`);
  const clip = ok ? loadJob(jobId)?.clips.find((c) => c.id === clipId) : undefined;
  if (!clip?.render.file) return res.status(404).end();
  res.sendFile(path.join(jobDir(jobId), clip.render.file));
});

// ---------------- API ----------------

const api = express.Router();
api.use(requireAuth);

api.get("/me", (_req, res) =>
  res.json({
    ok: true,
    localMode,
    platforms: platformStatus(),
    model: config.claudeModel,
    hasApiKey: !!getApiKey(),
    apiKeyFromEnv: apiKeyFromEnv(),
    whisperModel: getWhisperModel(),
    whisperModels: WHISPER_MODELS,
  }),
);

api.post("/settings", (req, res) => {
  const key = typeof req.body?.anthropicApiKey === "string" ? req.body.anthropicApiKey.trim() : undefined;
  const model = req.body?.whisperModel;
  if (key !== undefined && key && !/^sk-ant-[\w-]{20,}$/.test(key)) return res.status(400).json({ error: "Essa não parece uma chave válida (começa com sk-ant-)." });
  if (model !== undefined && !WHISPER_MODELS.includes(model)) return res.status(400).json({ error: "Modelo inválido" });
  const modelChanged = model && model !== getWhisperModel();
  saveSettings({ ...(key ? { anthropicApiKey: key } : {}), ...(model ? { whisperModel: model } : {}) });
  if (modelChanged) {
    resetWhisper();
    ensureWhisper().catch((e) => console.error("[whisper]", e.message));
  }
  res.json({ ok: true });
});

const uploadDir = path.join(DATA_DIR, "uploads");
fs.mkdirSync(uploadDir, { recursive: true });
const upload = multer({ dest: uploadDir, limits: { fileSize: config.maxUploadMb * 1024 * 1024 } });

const OptionsSchema = z.object({
  language: z.string().default("pt"),
  clipCount: z.coerce.number().int().min(1).max(30).default(5),
  minSeconds: z.coerce.number().min(5).max(600).default(20),
  maxSeconds: z.coerce.number().min(5).max(900).default(60),
  instructions: z.string().max(2000).default(""),
  showCaptions: z.preprocess((v) => v === true || v === "true" || v === "on", z.boolean()).default(true),
  captionStyle: z.enum(["karaoke", "bold", "minimal"]).default("karaoke"),
  layout: z.enum(["fill", "blur"]).default("blur"),
});

api.get("/jobs", (_req, res) =>
  res.json(listJobs().map(({ clips, ...j }) => ({ ...j, clipCount: clips.length, rendered: clips.filter((c) => c.render.status === "done").length }))),
);

api.post("/jobs", upload.single("file"), (req, res) => {
  try {
    const options = OptionsSchema.parse(req.body);
    const url = String(req.body.url ?? "").trim();
    if (!req.file && !isYoutubeUrl(url)) return res.status(400).json({ error: "Envie um arquivo de vídeo ou um link do YouTube." });

    const id = newId();
    const dir = jobDir(id);
    fs.mkdirSync(dir, { recursive: true });
    let source: Job["source"];
    if (req.file) {
      const ext = path.extname(req.file.originalname).toLowerCase().replace(/[^.a-z0-9]/g, "") || ".mp4";
      const filename = `upload${ext}`;
      fs.renameSync(req.file.path, path.join(dir, filename));
      source = { type: "upload", filename };
    } else {
      source = { type: "youtube", url };
    }
    const job: Job = {
      id,
      createdAt: new Date().toISOString(),
      title: String(req.body.title ?? "").trim() || (req.file ? path.parse(req.file.originalname).name : ""),
      source,
      status: "queued",
      progress: 0,
      message: "Na fila",
      options,
      clips: [],
    };
    saveJob(job);
    void enqueueProcessing(id);
    res.json(job);
  } catch (e) {
    if (req.file) fs.rmSync(req.file.path, { force: true });
    res.status(400).json({ error: (e as Error).message });
  }
});

const getJob = (req: Request, res: Response) => {
  let job: Job | null = null;
  try {
    job = loadJob(String(req.params.id));
  } catch {}
  if (!job) res.status(404).json({ error: "Projeto não encontrado" });
  return job;
};

api.get("/jobs/:id", (req, res) => {
  const job = getJob(req, res);
  if (job) res.json(job);
});

api.delete("/jobs/:id", (req, res) => {
  const job = getJob(req, res);
  if (!job) return;
  deleteJob(job.id);
  res.json({ ok: true });
});

api.post("/jobs/:id/retry", (req, res) => {
  const job = getJob(req, res);
  if (!job) return;
  void enqueueProcessing(job.id);
  res.json({ ok: true });
});

api.post("/jobs/:id/reanalyze", (req, res) => {
  const job = getJob(req, res);
  if (!job) return;
  if (!loadCaptions(job.id).length) return res.status(400).json({ error: "Transcrição ainda não disponível" });
  const options = OptionsSchema.parse({ ...job.options, ...req.body });
  updateJob(job.id, { options, status: "analyzing", message: "Na fila para análise" });
  void enqueueAnalyze(job.id);
  res.json({ ok: true });
});

api.get("/jobs/:id/transcript", (req, res) => {
  const job = getJob(req, res);
  if (job) res.json(captionsToLines(loadCaptions(job.id)));
});

api.get("/jobs/:id/transcript/:ext", (req, res) => {
  const job = getJob(req, res);
  if (!job) return;
  if (!["txt", "srt", "json"].includes(req.params.ext)) return res.status(404).end();
  const file = path.join(jobDir(job.id), `transcript.${req.params.ext}`);
  if (!fs.existsSync(file)) return res.status(404).json({ error: "Transcrição ainda não disponível" });
  res.download(file, `${(job.title || job.id).replace(/[^\p{L}\p{N} _-]/gu, "")}.${req.params.ext}`);
});

api.get("/jobs/:id/source", (req, res) => {
  const job = getJob(req, res);
  if (!job) return;
  if (!job.videoFile) return res.status(404).end();
  res.sendFile(path.join(jobDir(job.id), job.videoFile));
});

// ----- cortes -----

const SegmentSchema = z.object({ startMs: z.number().min(0), endMs: z.number().min(0) }).refine((s) => s.endMs - s.startMs >= 500, "Trecho muito curto");
const ClipPatchSchema = z
  .object({
    title: z.string().max(200),
    hook: z.string().max(200),
    socialCaption: z.string().max(2200),
    hashtags: z.array(z.string().max(100)).max(30),
    emphasisWords: z.array(z.string().max(60)).max(40),
    segments: z.array(SegmentSchema).min(1).max(20),
    transitions: z.array(z.enum(["cut", "fade", "slide", "wipe", "flip", "clock-wipe"])),
    settings: z
      .object({
        showCaptions: z.boolean(),
        captionStyle: z.enum(["karaoke", "bold", "minimal"]),
        layout: z.enum(["fill", "blur"]),
        focusX: z.number().min(0).max(1),
        highlightColor: z.string().regex(/^#[0-9a-f]{6}$/i),
        musicTrackId: z.string().nullable(),
        musicVolume: z.number().min(0).max(1),
        sfxTrackId: z.string().nullable(),
        sfxVolume: z.number().min(0).max(1),
        transitionFrames: z.number().int().min(4).max(30),
      })
      .partial(),
  })
  .partial();

const findClip = (job: Job, req: Request, res: Response) => {
  const clip = job.clips.find((c) => c.id === req.params.clipId);
  if (!clip) res.status(404).json({ error: "Corte não encontrado" });
  return clip;
};

api.post("/jobs/:id/clips", (req, res) => {
  const job = getJob(req, res);
  if (!job) return;
  try {
    const body = ClipPatchSchema.parse(req.body);
    const segments = body.segments ?? [{ startMs: 0, endMs: Math.min(30_000, job.durationMs ?? 30_000) }];
    const clip: Clip = {
      id: newId(),
      title: body.title ?? "Corte manual",
      hook: body.hook ?? "",
      reason: "Criado manualmente",
      score: 0,
      segments,
      transitions: segments.slice(1).map((_, i) => body.transitions?.[i] ?? "fade"),
      emphasisWords: body.emphasisWords ?? [],
      musicMood: "none",
      socialCaption: body.socialCaption ?? "",
      hashtags: body.hashtags ?? [],
      settings: { ...defaultSettings(job.options), ...body.settings },
      render: { status: "none", progress: 0 },
      publish: {},
    };
    updateJob(job.id, (j) => j.clips.unshift(clip));
    res.json(clip);
  } catch (e) {
    res.status(400).json({ error: (e as Error).message });
  }
});

api.patch("/jobs/:id/clips/:clipId", (req, res) => {
  const job = getJob(req, res);
  if (!job || !findClip(job, req, res)) return;
  try {
    const body = ClipPatchSchema.parse(req.body);
    const updated = updateJob(job.id, (j) => {
      const c = j.clips.find((x) => x.id === req.params.clipId)!;
      const { settings, ...rest } = body;
      Object.assign(c, rest);
      if (settings) c.settings = { ...c.settings, ...settings };
      // mantém transitions com o tamanho certo
      c.transitions = c.segments.slice(1).map((_, i) => c.transitions[i] ?? "cut");
    });
    res.json(updated.clips.find((x) => x.id === req.params.clipId));
  } catch (e) {
    res.status(400).json({ error: (e as Error).message });
  }
});

api.delete("/jobs/:id/clips/:clipId", (req, res) => {
  const job = getJob(req, res);
  const clip = job && findClip(job, req, res);
  if (!job || !clip) return;
  if (clip.render.file) fs.rmSync(path.join(jobDir(job.id), clip.render.file), { force: true });
  updateJob(job.id, (j) => (j.clips = j.clips.filter((c) => c.id !== clip.id)));
  res.json({ ok: true });
});

api.post("/jobs/:id/clips/:clipId/render", (req, res) => {
  const job = getJob(req, res);
  if (!job || !findClip(job, req, res)) return;
  if (!job.videoFile) return res.status(400).json({ error: "O vídeo ainda está sendo preparado" });
  void enqueueRender(job.id, req.params.clipId);
  res.json({ ok: true });
});

api.post("/jobs/:id/render-all", (req, res) => {
  const job = getJob(req, res);
  if (!job) return;
  job.clips.filter((c) => c.render.status !== "done").forEach((c) => void enqueueRender(job.id, c.id));
  res.json({ ok: true });
});

api.get("/jobs/:id/clips/:clipId/video", (req, res) => {
  const job = getJob(req, res);
  const clip = job && findClip(job, req, res);
  if (!job || !clip) return;
  if (!clip.render.file) return res.status(404).json({ error: "Corte ainda não renderizado" });
  const file = path.join(jobDir(job.id), clip.render.file);
  if (req.query.download) {
    const name = clip.title.replace(/[^\p{L}\p{N} _-]/gu, "").slice(0, 80) || clip.id;
    return res.download(file, `${name}.mp4`);
  }
  res.sendFile(file);
});

api.post("/jobs/:id/clips/:clipId/publish", async (req, res) => {
  const job = getJob(req, res);
  const clip = job && findClip(job, req, res);
  if (!job || !clip) return;
  const platform = z.enum(["youtube", "instagram", "tiktok"]).safeParse(req.body?.platform);
  if (!platform.success) return res.status(400).json({ error: "Plataforma inválida" });
  if (clip.render.status !== "done" || !clip.render.file) return res.status(400).json({ error: "Renderize o corte antes de publicar" });
  if (!platformStatus()[platform.data]) return res.status(400).json({ error: `Publicação no ${platform.data} não configurada (veja o README)` });

  const p: Platform = platform.data;
  const setPub = (s: Clip["publish"][Platform]) =>
    updateJob(job.id, (j) => {
      const c = j.clips.find((x) => x.id === clip.id);
      if (c) c.publish[p] = s;
    });
  setPub({ status: "publishing", at: new Date().toISOString() });
  res.json({ ok: true });

  const exp = Date.now() + 2 * 3600_000;
  publish(p, {
    file: path.join(jobDir(job.id), clip.render.file),
    title: clip.title,
    caption: clip.socialCaption,
    hashtags: clip.hashtags,
    publicUrl: config.publicBaseUrl ? `${config.publicBaseUrl}/share/${shareToken(job.id, clip.id, exp)}.mp4` : undefined,
  })
    .then((url) => setPub({ status: "done", url, at: new Date().toISOString() }))
    .catch((e) => {
      console.error(`[publish ${p}]`, e);
      setPub({ status: "error", error: (e as Error).message, at: new Date().toISOString() });
    });
});

// ----- biblioteca de áudio -----

const audioUpload = multer({ dest: uploadDir, limits: { fileSize: 100 * 1024 * 1024 } });

api.get("/library", (_req, res) => res.json(listTracks()));

api.post("/library", audioUpload.single("file"), (req, res) => {
  if (!req.file) return res.status(400).json({ error: "Envie um arquivo de áudio" });
  const ext = path.extname(req.file.originalname).toLowerCase();
  if (![".mp3", ".wav", ".m4a", ".aac", ".ogg"].includes(ext)) {
    fs.rmSync(req.file.path, { force: true });
    return res.status(400).json({ error: "Formato não suportado (use mp3, wav, m4a, aac ou ogg)" });
  }
  const id = newId();
  const file = `${id}${ext}`;
  fs.renameSync(req.file.path, path.join(LIBRARY_DIR, file));
  const kind = req.body.kind === "sfx" ? "sfx" : "music";
  const mood = String(req.body.mood ?? "").trim().toLowerCase().slice(0, 40) || (kind === "sfx" ? "transicao" : "neutro");
  const name = String(req.body.name ?? "").trim().slice(0, 100) || path.parse(req.file.originalname).name;
  const tracks = [...listTracks(), { id, name, kind, mood, file } as const];
  saveTracks(tracks);
  res.json(tracks);
});

api.delete("/library/:trackId", (req, res) => {
  const tracks = listTracks();
  const t = tracks.find((x) => x.id === req.params.trackId);
  if (t) fs.rmSync(path.join(LIBRARY_DIR, t.file), { force: true });
  saveTracks(tracks.filter((x) => x.id !== req.params.trackId));
  res.json({ ok: true });
});

api.get("/library/:trackId/file", (req, res) => {
  const t = listTracks().find((x) => x.id === req.params.trackId);
  if (!t) return res.status(404).end();
  res.sendFile(path.join(LIBRARY_DIR, t.file));
});

app.use("/api", api);

app.use(express.static(path.join(ROOT, "public"), { index: "index.html" }));

app.use((err: Error, _req: Request, res: Response, _next: NextFunction) => {
  console.error(err);
  res.status(500).json({ error: err.message });
});

// ---------------- Inicialização ----------------

// Retoma o que foi interrompido por um reinício do servidor
for (const job of listJobs()) {
  if (["queued", "downloading", "transcribing", "analyzing"].includes(job.status)) void enqueueProcessing(job.id);
  const stuck = job.clips.filter((c) => c.render.status === "queued" || c.render.status === "rendering");
  if (stuck.length)
    updateJob(job.id, (j) =>
      j.clips.forEach((c) => {
        if (c.render.status === "queued" || c.render.status === "rendering") c.render = { status: "none", progress: 0 };
      }),
    );
}

app.listen(config.port, config.host, () => {
  const url = `http://localhost:${config.port}`;
  console.log(`\n  Clip Studio rodando em ${url}\n  (deixe esta janela aberta enquanto usa; feche-a para encerrar)\n`);
  if (process.env.OPEN_BROWSER === "1") {
    const [cmd, args] =
      process.platform === "win32" ? ["cmd", ["/c", "start", "", url]] : process.platform === "darwin" ? ["open", [url]] : ["xdg-open", [url]];
    spawn(cmd, args as string[], { stdio: "ignore", detached: true }).on("error", () => {}).unref();
  }
  ensureYtDlp().catch((e) => console.error("[yt-dlp]", e.message));
  warmupRenderer().catch((e) => console.error("[remotion] falha ao empacotar:", e));
  // instala o whisper.cpp e baixa o modelo em segundo plano (só demora na 1ª vez)
  ensureWhisper()
    .then(() => console.log(`[whisper] pronto (modelo ${getWhisperModel()})`))
    .catch((e) => console.error("[whisper]", e.message));
});
