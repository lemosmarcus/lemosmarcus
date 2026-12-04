// Configurações editadas pela interface (ficam em data/settings.json)
import fs from "node:fs";
import path from "node:path";
import { config, DATA_DIR } from "./config";

export const WHISPER_MODELS = ["tiny", "base", "small", "medium", "large-v3-turbo", "large-v3"] as const;

type Settings = { anthropicApiKey?: string; whisperModel?: string };
const file = path.join(DATA_DIR, "settings.json");

const read = (): Settings => {
  try {
    return JSON.parse(fs.readFileSync(file, "utf8"));
  } catch {
    return {};
  }
};

export const getApiKey = () => process.env.ANTHROPIC_API_KEY?.trim() || read().anthropicApiKey || "";
export const apiKeyFromEnv = () => !!process.env.ANTHROPIC_API_KEY?.trim();
export const getWhisperModel = () => read().whisperModel || config.whisperModel;

export const saveSettings = (patch: Settings) => {
  const next = { ...read(), ...patch };
  fs.writeFileSync(file, JSON.stringify(next, null, 2), { mode: 0o600 });
};
