import path from "node:path";
import crypto from "node:crypto";
import fs from "node:fs";

const env = (k: string, fallback = "") => process.env[k]?.trim() || fallback;

export const ROOT = process.cwd();
export const DATA_DIR = path.resolve(env("DATA_DIR", path.join(ROOT, "data")));
export const JOBS_DIR = path.join(DATA_DIR, "jobs");
export const LIBRARY_DIR = path.join(DATA_DIR, "library");
fs.mkdirSync(JOBS_DIR, { recursive: true });
fs.mkdirSync(LIBRARY_DIR, { recursive: true });

export const config = {
  port: Number(env("PORT", "3000")),
  /** URL pública (https://clips.seudominio.com) – necessária para publicar no Instagram */
  publicBaseUrl: env("PUBLIC_BASE_URL").replace(/\/$/, ""),

  appPassword: env("APP_PASSWORD"),
  sessionSecret: env("SESSION_SECRET") || crypto.randomBytes(32).toString("hex"),
  sessionDays: Number(env("SESSION_DAYS", "7")),

  claudeModel: env("CLAUDE_MODEL", "claude-opus-5-5"),

  whisperDir: path.resolve(env("WHISPER_DIR", path.join(DATA_DIR, "whisper"))),
  whisperVersion: env("WHISPER_CPP_VERSION", "1.7.6"),
  whisperModel: env("WHISPER_MODEL", "large-v3-turbo"),

  ytDlpPath: env("YTDLP_PATH", "yt-dlp"),
  ytDlpCookies: env("YTDLP_COOKIES"),
  /** yt-dlp precisa de um runtime JS para o YouTube; o Node já está instalado */
  ytDlpExtraArgs: env("YTDLP_EXTRA_ARGS", "--js-runtimes node").split(/\s+/).filter(Boolean),
  ffmpegPath: env("FFMPEG_PATH", "ffmpeg"),
  ffprobePath: env("FFPROBE_PATH", "ffprobe"),

  /** Opcional: caminho de um Chrome/Chromium já instalado (senão o Remotion baixa o dele) */
  browserExecutable: env("BROWSER_EXECUTABLE") || null,
  renderConcurrency: env("RENDER_CONCURRENCY") ? Number(env("RENDER_CONCURRENCY")) : null,
  maxUploadMb: Number(env("MAX_UPLOAD_MB", "4096")),

  youtube: {
    clientId: env("YOUTUBE_CLIENT_ID"),
    clientSecret: env("YOUTUBE_CLIENT_SECRET"),
    refreshToken: env("YOUTUBE_REFRESH_TOKEN"),
    privacy: env("YOUTUBE_PRIVACY", "private"),
  },
  instagram: {
    userId: env("INSTAGRAM_USER_ID"),
    accessToken: env("INSTAGRAM_ACCESS_TOKEN"),
    graphVersion: env("META_GRAPH_VERSION", "v23.0"),
  },
  tiktok: {
    clientKey: env("TIKTOK_CLIENT_KEY"),
    clientSecret: env("TIKTOK_CLIENT_SECRET"),
    refreshToken: env("TIKTOK_REFRESH_TOKEN"),
    privacy: env("TIKTOK_PRIVACY", "SELF_ONLY"),
  },
};

/** Chave aleatória usada só pelo renderizador local para ler os vídeos */
export const INTERNAL_KEY = crypto.randomBytes(24).toString("hex");

export const internalUrl = (relPath: string) =>
  `http://127.0.0.1:${config.port}/internal/${INTERNAL_KEY}/${relPath.split(path.sep).map(encodeURIComponent).join("/")}`;
