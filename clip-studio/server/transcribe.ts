import fs from "node:fs";
import path from "node:path";
import {
  downloadWhisperModel,
  installWhisperCpp,
  toCaptions,
  transcribe,
  type Language,
  type WhisperModel,
} from "@remotion/install-whisper-cpp";
import { serializeSrt, type Caption } from "@remotion/captions";
import { config } from "./config";
import { getWhisperModel } from "./settings";

/** Força baixar de novo o modelo (ex.: depois de trocar nas configurações) */
export const resetWhisper = () => {
  ready = null;
};

let ready: Promise<void> | null = null;

/**
 * No Windows o @remotion/install-whisper-cpp extrai o zip oficial (pasta Release/),
 * mas para versões >= 1.7.4 procura o executável em build/bin/. Ajustamos isso aqui.
 */
const fixWindowsLayout = () => {
  if (process.platform !== "win32") return;
  const release = path.join(config.whisperDir, "Release");
  const bin = path.join(config.whisperDir, "build", "bin");
  if (fs.existsSync(path.join(release, "whisper-cli.exe")) && !fs.existsSync(path.join(bin, "whisper-cli.exe"))) {
    fs.mkdirSync(bin, { recursive: true });
    for (const f of fs.readdirSync(release)) fs.copyFileSync(path.join(release, f), path.join(bin, f));
  }
};

/** Instala o whisper.cpp e baixa o modelo (só na primeira vez). */
export const ensureWhisper = () => {
  ready ??= (async () => {
    fs.mkdirSync(path.dirname(config.whisperDir), { recursive: true });
    fixWindowsLayout();
    await installWhisperCpp({ to: config.whisperDir, version: config.whisperVersion, printOutput: true });
    fixWindowsLayout();
    await downloadWhisperModel({
      model: getWhisperModel() as WhisperModel,
      folder: config.whisperDir,
      printOutput: true,
    });
  })().catch((e) => {
    ready = null;
    throw new Error(`Falha ao preparar o Whisper (instalação ou download do modelo "${getWhisperModel()}"): ${(e as Error).message}`);
  });
  return ready;
};

/** Transcreve um WAV 16 kHz e devolve legendas palavra a palavra */
export const transcribeWav = async (wavPath: string, language: string, onProgress: (p: number) => void) => {
  await ensureWhisper();
  const output = await transcribe({
    inputPath: wavPath,
    whisperPath: config.whisperDir,
    whisperCppVersion: config.whisperVersion,
    model: getWhisperModel() as WhisperModel,
    modelFolder: config.whisperDir,
    tokenLevelTimestamps: true,
    splitOnWord: true,
    language: (language || "auto") as Language,
    onProgress,
  });
  const { captions } = toCaptions({ whisperCppOutput: output });
  return captions.filter((c) => c.text.trim() && !/^\[.*\]$/.test(c.text.trim()));
};

// ---------- Formatação da transcrição ----------

export type Line = { startMs: number; endMs: number; text: string };

/** Agrupa palavras em frases (pontuação, pausa > 0,7 s ou 30 palavras). */
export const captionsToLines = (captions: Caption[]): Line[] => {
  const lines: Line[] = [];
  let cur: Caption[] = [];
  const flush = () => {
    if (!cur.length) return;
    lines.push({
      startMs: cur[0].startMs,
      endMs: cur[cur.length - 1].endMs,
      text: cur.map((c) => c.text).join("").replace(/\s+/g, " ").trim(),
    });
    cur = [];
  };
  captions.forEach((c, i) => {
    const next = captions[i + 1];
    cur.push(c);
    const endsSentence = /[.!?…]["”')]?$/.test(c.text.trim());
    const pause = next ? next.startMs - c.endMs > 700 : true;
    if (endsSentence || pause || cur.length >= 30) flush();
  });
  flush();
  return lines;
};

const ts = (ms: number) => {
  const s = Math.floor(ms / 1000);
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  const sec = s % 60;
  return `${h ? `${h}:` : ""}${String(m).padStart(h ? 2 : 1, "0")}:${String(sec).padStart(2, "0")}`;
};

export const linesToText = (lines: Line[]) => lines.map((l) => `[${ts(l.startMs)}] ${l.text}`).join("\n");

export const captionsToSrt = (captions: Caption[]) => {
  // Agrupa em blocos curtos (até ~42 caracteres) para leitura confortável
  const groups: Caption[][] = [];
  let cur: Caption[] = [];
  let len = 0;
  for (const c of captions) {
    if (cur.length && (len + c.text.length > 42 || c.startMs - cur[cur.length - 1].endMs > 700)) {
      groups.push(cur);
      cur = [];
      len = 0;
    }
    cur.push(c);
    len += c.text.length;
  }
  if (cur.length) groups.push(cur);
  return serializeSrt({ lines: groups });
};

export const writeTranscriptFiles = (dir: string, captions: Caption[]) => {
  fs.writeFileSync(path.join(dir, "transcript.json"), JSON.stringify(captions));
  fs.writeFileSync(path.join(dir, "transcript.txt"), linesToText(captionsToLines(captions)));
  fs.writeFileSync(path.join(dir, "transcript.srt"), captionsToSrt(captions));
};
