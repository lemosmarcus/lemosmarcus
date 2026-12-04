import fs from "node:fs";
import path from "node:path";
import crypto from "node:crypto";
import type { Caption } from "@remotion/captions";
import { JOBS_DIR, LIBRARY_DIR } from "./config";
import type { CaptionStyle, Layout, Segment, TransitionType } from "../src/remotion/types";

export type JobStatus = "queued" | "downloading" | "transcribing" | "analyzing" | "ready" | "error";

export type JobOptions = {
  language: string;
  clipCount: number;
  minSeconds: number;
  maxSeconds: number;
  instructions: string;
  showCaptions: boolean;
  captionStyle: CaptionStyle;
  layout: Layout;
};

export type ClipSettings = {
  showCaptions: boolean;
  captionStyle: CaptionStyle;
  layout: Layout;
  focusX: number;
  highlightColor: string;
  musicTrackId: string | null;
  musicVolume: number;
  sfxTrackId: string | null;
  sfxVolume: number;
  transitionFrames: number;
};

export type PublishState = { status: "publishing" | "done" | "error"; url?: string; error?: string; at: string };

export type Clip = {
  id: string;
  title: string;
  hook: string;
  reason: string;
  score: number;
  segments: Segment[];
  transitions: TransitionType[];
  emphasisWords: string[];
  musicMood: string;
  socialCaption: string;
  hashtags: string[];
  settings: ClipSettings;
  render: { status: "none" | "queued" | "rendering" | "done" | "error"; progress: number; file?: string; error?: string; renderedAt?: string };
  publish: Partial<Record<"youtube" | "instagram" | "tiktok", PublishState>>;
};

export type Job = {
  id: string;
  createdAt: string;
  title: string;
  source: { type: "upload" | "youtube"; url?: string; filename?: string };
  status: JobStatus;
  progress: number;
  message: string;
  error?: string;
  options: JobOptions;
  durationMs?: number;
  videoFile?: string;
  summary?: string;
  clips: Clip[];
};

export const jobDir = (id: string) => {
  if (!/^[a-z0-9-]+$/i.test(id)) throw new Error("id inválido");
  return path.join(JOBS_DIR, id);
};

export const newId = () => crypto.randomBytes(6).toString("hex");

export const saveJob = (job: Job) => {
  const dir = jobDir(job.id);
  fs.mkdirSync(dir, { recursive: true });
  const tmp = path.join(dir, "job.json.tmp");
  const data = JSON.stringify(job, null, 2);
  fs.writeFileSync(tmp, data);
  try {
    fs.renameSync(tmp, path.join(dir, "job.json"));
  } catch {
    // Windows: o antivírus pode travar o arquivo por um instante
    fs.writeFileSync(path.join(dir, "job.json"), data);
    fs.rmSync(tmp, { force: true });
  }
};

export const loadJob = (id: string): Job | null => {
  try {
    return JSON.parse(fs.readFileSync(path.join(jobDir(id), "job.json"), "utf8"));
  } catch {
    return null;
  }
};

export const updateJob = (id: string, patch: Partial<Job> | ((j: Job) => void)) => {
  const job = loadJob(id);
  if (!job) throw new Error(`Projeto ${id} não encontrado`);
  if (typeof patch === "function") patch(job);
  else Object.assign(job, patch);
  saveJob(job);
  return job;
};

export const listJobs = (): Job[] =>
  fs
    .readdirSync(JOBS_DIR)
    .map((id) => loadJob(id))
    .filter((j): j is Job => !!j)
    .sort((a, b) => b.createdAt.localeCompare(a.createdAt));

export const deleteJob = (id: string) => fs.rmSync(jobDir(id), { recursive: true, force: true });

export const loadCaptions = (id: string): Caption[] => {
  try {
    return JSON.parse(fs.readFileSync(path.join(jobDir(id), "transcript.json"), "utf8"));
  } catch {
    return [];
  }
};

// ---------- Biblioteca de áudio (músicas e efeitos) ----------

export type Track = { id: string; name: string; kind: "music" | "sfx"; mood: string; file: string };

const libFile = path.join(LIBRARY_DIR, "library.json");

export const listTracks = (): Track[] => {
  try {
    return JSON.parse(fs.readFileSync(libFile, "utf8"));
  } catch {
    return [];
  }
};

export const saveTracks = (tracks: Track[]) => fs.writeFileSync(libFile, JSON.stringify(tracks, null, 2));

export const defaultSettings = (o: JobOptions): ClipSettings => ({
  showCaptions: o.showCaptions,
  captionStyle: o.captionStyle,
  layout: o.layout,
  focusX: 0.5,
  highlightColor: "#FFD400",
  musicTrackId: null,
  musicVolume: 0.1,
  sfxTrackId: null,
  sfxVolume: 0.45,
  transitionFrames: 10,
});
