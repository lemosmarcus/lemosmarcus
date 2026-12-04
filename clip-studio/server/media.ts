import { spawn } from "node:child_process";
import fs from "node:fs";
import path from "node:path";
import { config } from "./config";

export const run = (
  cmd: string,
  args: string[],
  onLine?: (line: string) => void,
): Promise<{ stdout: string; stderr: string }> =>
  new Promise((resolve, reject) => {
    const p = spawn(cmd, args, { stdio: ["ignore", "pipe", "pipe"] });
    let stdout = "";
    let stderr = "";
    const handle = (chunk: Buffer, sink: "out" | "err") => {
      const s = chunk.toString();
      if (sink === "out") stdout += s;
      else stderr = (stderr + s).slice(-20000);
      if (onLine) s.split(/\r|\n/).filter(Boolean).forEach(onLine);
    };
    p.stdout.on("data", (c) => handle(c, "out"));
    p.stderr.on("data", (c) => handle(c, "err"));
    p.on("error", (e) => reject(new Error(`Não foi possível executar ${cmd}: ${e.message}`)));
    p.on("close", (code) =>
      code === 0 ? resolve({ stdout, stderr }) : reject(new Error(`${cmd} saiu com código ${code}: ${stderr.slice(-1500)}`)),
    );
  });

export const isYoutubeUrl = (u: string) => {
  try {
    const url = new URL(u);
    return /(^|\.)youtube\.com$|(^|\.)youtu\.be$/.test(url.hostname);
  } catch {
    return false;
  }
};

/** Baixa um vídeo do YouTube com yt-dlp (até 1080p, mp4). */
export const downloadYoutube = async (url: string, dir: string, onProgress: (p: number) => void) => {
  await ensureYtDlp();
  const out = path.join(dir, "download.%(ext)s");
  const args = [
    "-f",
    "bv*[height<=1080][vcodec^=avc1]+ba[ext=m4a]/bv*[height<=1080]+ba/b[height<=1080]/b",
    "--merge-output-format",
    "mp4",
    "--no-playlist",
    "--newline",
    "--print-to-file",
    "%(title)s",
    path.join(dir, "title.txt"),
    "-o",
    out,
  ];
  if (config.ytDlpCookies) args.push("--cookies", config.ytDlpCookies);
  args.push(...config.ytDlpExtraArgs);
  args.push(url);
  await run(config.ytDlpPath, args, (line) => {
    const m = line.match(/\[download\]\s+([\d.]+)%/);
    if (m) onProgress(Number(m[1]) / 100);
  });
  const file = fs.readdirSync(dir).find((f) => f.startsWith("download."));
  if (!file) throw new Error("yt-dlp terminou mas nenhum arquivo foi encontrado");
  let title = "";
  try {
    title = fs.readFileSync(path.join(dir, "title.txt"), "utf8").trim();
  } catch {}
  return { file: path.join(dir, file), title };
};

/** Duração do vídeo lida da saída do ffmpeg (dispensa o ffprobe) */
export const probeDurationMs = async (file: string) => {
  const res = await run(config.ffmpegPath, ["-hide_banner", "-i", file]).catch((e: Error) => ({ stderr: e.message }));
  const m = res.stderr.match(/Duration:\s*(\d+):(\d+):([\d.]+)/);
  if (!m) throw new Error("Não foi possível ler a duração do vídeo (o arquivo é um vídeo válido?)");
  return Math.round((Number(m[1]) * 3600 + Number(m[2]) * 60 + Number(m[3])) * 1000);
};

/** Baixa o yt-dlp (executável único) na primeira vez e tenta atualizá-lo a cada início */
let ytReady: Promise<void> | null = null;
export const ensureYtDlp = () => {
  if (!config.ytDlpManaged) return Promise.resolve();
  ytReady ??= (async () => {
    if (!fs.existsSync(config.ytDlpPath)) {
      const asset =
        process.platform === "win32" ? "yt-dlp.exe" : process.platform === "darwin" ? "yt-dlp_macos" : "yt-dlp_linux";
      const res = await fetch(`https://github.com/yt-dlp/yt-dlp/releases/latest/download/${asset}`);
      if (!res.ok) throw new Error(`Falha ao baixar o yt-dlp: HTTP ${res.status}`);
      fs.mkdirSync(path.dirname(config.ytDlpPath), { recursive: true });
      fs.writeFileSync(config.ytDlpPath, Buffer.from(await res.arrayBuffer()), { mode: 0o755 });
      console.log("[yt-dlp] instalado");
    } else {
      // o YouTube muda com frequência; manter o yt-dlp atualizado evita erros de download
      await run(config.ytDlpPath, ["-U"]).catch((e) => console.warn("[yt-dlp] não foi possível atualizar:", e.message));
    }
  })().catch((e) => {
    ytReady = null;
    throw e;
  });
  return ytReady;
};

/**
 * Converte para um MP4 H.264/AAC "amigável" (o renderizador lê qualquer coisa,
 * mas isso evita surpresas com VFR, HEVC de iPhone, MKV etc.).
 */
export const normalizeVideo = async (input: string, output: string, durationMs: number, onProgress: (p: number) => void) => {
  await run(
    config.ffmpegPath,
    [
      "-y",
      "-i",
      input,
      "-map",
      "0:v:0",
      "-map",
      "0:a:0?",
      "-vf",
      "scale='min(1920,iw)':-2,fps=30",
      "-c:v",
      "libx264",
      "-preset",
      "veryfast",
      "-crf",
      "20",
      "-pix_fmt",
      "yuv420p",
      "-c:a",
      "aac",
      "-b:a",
      "192k",
      "-movflags",
      "+faststart",
      "-progress",
      "pipe:1",
      output,
    ],
    (line) => {
      const m = line.match(/^out_time_ms=(\d+)/);
      if (m && durationMs > 0) onProgress(Math.min(1, Number(m[1]) / 1000 / durationMs));
    },
  );
};

/** Whisper precisa de WAV 16 kHz mono */
export const extractWav = (input: string, output: string) =>
  run(config.ffmpegPath, ["-y", "-i", input, "-vn", "-ar", "16000", "-ac", "1", "-c:a", "pcm_s16le", output]);

/** Fundo vertical pequeno e desfocado, usado no layout "blur" (mesma duração e fps do original) */
export const makeBlurredBackground = (input: string, output: string) =>
  run(config.ffmpegPath, [
    "-y",
    "-i",
    input,
    "-an",
    "-vf",
    "scale=270:480:force_original_aspect_ratio=increase,crop=270:480,boxblur=12:2,eq=brightness=-0.22,fps=30",
    "-c:v",
    "libx264",
    "-preset",
    "veryfast",
    "-crf",
    "30",
    "-pix_fmt",
    "yuv420p",
    output,
  ]);
