// Instala o whisper.cpp e baixa o modelo antes do primeiro uso: npm run setup:whisper
import { config } from "./config";
import { ensureWhisper } from "./transcribe";
import { getWhisperModel } from "./settings";

await ensureWhisper();
console.log(`Whisper pronto em ${config.whisperDir} (modelo ${getWhisperModel()})`);
