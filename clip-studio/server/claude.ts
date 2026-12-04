import Anthropic from "@anthropic-ai/sdk";
import { z } from "zod";
import type { Caption } from "@remotion/captions";
import { config } from "./config";
import { getApiKey } from "./settings";
import { captionsToLines, type Line } from "./transcribe";
import { defaultSettings, listTracks, newId, type Clip, type JobOptions } from "./store";
import type { TransitionType } from "../src/remotion/types";

// A chave vem do .env (ANTHROPIC_API_KEY) ou da tela de Configurações
const getClient = () => {
  const apiKey = getApiKey();
  if (!apiKey) throw new Error("Configure a chave da API do Claude em Configurações antes de analisar.");
  return new Anthropic({ apiKey });
};

const TRANSITIONS = ["cut", "fade", "slide", "wipe", "flip", "clock-wipe"] as const;

const ClipSchema = z.object({
  title: z.string(),
  hook: z.string(),
  reason: z.string(),
  score: z.number(),
  segments: z.array(z.object({ start_line: z.number(), end_line: z.number() })),
  transitions: z.array(z.enum(TRANSITIONS)),
  emphasis_words: z.array(z.string()),
  music_mood: z.string(),
  social_caption: z.string(),
  hashtags: z.array(z.string()),
});
const ResultSchema = z.object({ summary: z.string(), clips: z.array(ClipSchema) });

/** JSON Schema para structured outputs (additionalProperties: false em todos os objetos) */
const jsonSchema = {
  type: "object",
  additionalProperties: false,
  required: ["summary", "clips"],
  properties: {
    summary: { type: "string", description: "Resumo do vídeo em 2-3 frases" },
    clips: {
      type: "array",
      items: {
        type: "object",
        additionalProperties: false,
        required: [
          "title",
          "hook",
          "reason",
          "score",
          "segments",
          "transitions",
          "emphasis_words",
          "music_mood",
          "social_caption",
          "hashtags",
        ],
        properties: {
          title: { type: "string", description: "Título curto para o corte (máx. 90 caracteres)" },
          hook: { type: "string", description: "Texto de gancho exibido nos 3 primeiros segundos (máx. 60 caracteres)" },
          reason: { type: "string", description: "Por que este trecho funciona como vídeo curto" },
          score: { type: "number", description: "Potencial de viralização de 1 a 10" },
          segments: {
            type: "array",
            description: "Faixas de linhas da transcrição que compõem o corte, em ordem cronológica",
            items: {
              type: "object",
              additionalProperties: false,
              required: ["start_line", "end_line"],
              properties: { start_line: { type: "integer" }, end_line: { type: "integer" } },
            },
          },
          transitions: {
            type: "array",
            description: "Uma transição entre cada par de segmentos consecutivos (tamanho = segments - 1)",
            items: { type: "string", enum: [...TRANSITIONS] },
          },
          emphasis_words: { type: "array", items: { type: "string" }, description: "3 a 8 palavras-chave para destacar na legenda" },
          music_mood: { type: "string" },
          social_caption: { type: "string", description: "Legenda para o post nas redes sociais" },
          hashtags: { type: "array", items: { type: "string" } },
        },
      },
    },
  },
} as const;

const fmt = (ms: number) => (ms / 1000).toFixed(1);

const SYSTEM = `Você é um editor de vídeos curtos (Reels, Shorts, TikTok) experiente.
Recebe a transcrição de um vídeo longo, com linhas numeradas e tempos em segundos, e escolhe os melhores trechos para cortes verticais.

Critérios para um bom corte:
- Começa com uma frase forte (pergunta, afirmação polêmica, número, promessa); nunca no meio de um raciocínio.
- Faz sentido sozinho, sem o contexto do vídeo inteiro, e termina com uma conclusão ou frase de efeito.
- Prefira um único segmento contínuo. Use vários segmentos apenas para remover enrolação, repetições ou digressões, ou para juntar falas do mesmo assunto.
- Transições: use "cut" entre segmentos que continuam a mesma ideia; "fade" para pausas suaves; "slide" ou "wipe" para mudança de tópico; "flip" e "clock-wipe" com moderação, para momentos de virada.
- Os cortes não devem se sobrepor entre si.
- O gancho (hook) é um texto curto e chamativo, no idioma do vídeo, que complementa (não repete) a primeira frase.
- Escolha o music_mood apenas entre os disponíveis; use "none" se música atrapalharia (ex.: assunto sério ou triste).
- Escreva títulos, ganchos, legendas e hashtags no idioma do vídeo.`;

export const analyzeTranscript = async (opts: {
  captions: Caption[];
  videoTitle: string;
  durationMs: number;
  options: JobOptions;
}): Promise<{ summary: string; clips: Clip[] }> => {
  const lines = captionsToLines(opts.captions);
  if (!lines.length) throw new Error("A transcrição está vazia – o vídeo tem fala?");

  const moods = [...new Set(listTracks().filter((t) => t.kind === "music").map((t) => t.mood))];
  const transcript = lines.map((l, i) => `${i} [${fmt(l.startMs)}-${fmt(l.endMs)}] ${l.text}`).join("\n");
  const o = opts.options;

  const user = `Título do vídeo: ${opts.videoTitle || "(sem título)"}
Duração: ${fmt(opts.durationMs)} s

Pedido:
- Gere até ${o.clipCount} cortes, ordenados do melhor para o pior.
- Cada corte deve ter entre ${o.minSeconds} e ${o.maxSeconds} segundos no total.
- Moods de música disponíveis: ${moods.length ? moods.join(", ") : "(nenhuma música cadastrada – use \"none\")"}, none.
${o.instructions ? `- Instruções do usuário: ${o.instructions}` : ""}

<transcricao>
${transcript}
</transcricao>`;

  const stream = getClient().beta.messages.stream({
    model: config.claudeModel,
    max_tokens: 32000,
    betas: ["server-side-fallback-2026-07-01"],
    fallbacks: "default",
    system: SYSTEM,
    output_config: { effort: "high", format: { type: "json_schema", schema: jsonSchema } },
    messages: [{ role: "user", content: user }],
  });
  const msg = await stream.finalMessage();

  if (msg.stop_reason === "refusal") throw new Error("O Claude recusou analisar este conteúdo.");
  if (msg.stop_reason === "max_tokens") throw new Error("A resposta do Claude foi cortada (vídeo muito longo). Peça menos cortes.");
  const text = msg.content.flatMap((b) => (b.type === "text" ? [b.text] : [])).join("");
  const parsed = ResultSchema.parse(JSON.parse(text));

  const tracks = listTracks();
  const clips = parsed.clips
    .map((c) => buildClip(c, lines, opts.durationMs, o, tracks))
    .filter((c): c is Clip => !!c);
  return { summary: parsed.summary, clips };
};

const buildClip = (
  c: z.infer<typeof ClipSchema>,
  lines: Line[],
  durationMs: number,
  o: JobOptions,
  tracks: ReturnType<typeof listTracks>,
): Clip | null => {
  const last = lines.length - 1;
  const segs = c.segments
    .map((s) => ({
      a: Math.max(0, Math.min(last, Math.round(Math.min(s.start_line, s.end_line)))),
      b: Math.max(0, Math.min(last, Math.round(Math.max(s.start_line, s.end_line)))),
    }))
    .sort((x, y) => x.a - y.a)
    // remove sobreposições
    .filter((s, i, arr) => i === 0 || s.a > arr[i - 1].b);
  if (!segs.length) return null;

  const segments = segs.map((s) => ({
    startMs: Math.max(0, lines[s.a].startMs - 150),
    endMs: Math.min(durationMs || Infinity, lines[s.b].endMs + 300),
  }));
  const transitions: TransitionType[] = segments.slice(1).map((_, i) => {
    const t = c.transitions[i] ?? "cut";
    // segmentos colados no tempo não precisam de transição
    return segs[i + 1].a === segs[i].b + 1 && t !== "cut" ? "cut" : t;
  });

  const settings = defaultSettings(o);
  const musicOptions = tracks.filter((t) => t.kind === "music" && t.mood === c.music_mood);
  if (musicOptions.length) settings.musicTrackId = musicOptions[Math.floor(Math.random() * musicOptions.length)].id;
  const sfx = tracks.find((t) => t.kind === "sfx");
  if (sfx && transitions.some((t) => t !== "cut")) settings.sfxTrackId = sfx.id;

  return {
    id: newId(),
    title: c.title,
    hook: c.hook,
    reason: c.reason,
    score: Math.max(1, Math.min(10, Math.round(c.score))),
    segments,
    transitions,
    emphasisWords: c.emphasis_words,
    musicMood: c.music_mood,
    socialCaption: c.social_caption,
    hashtags: c.hashtags.map((h) => (h.startsWith("#") ? h : `#${h}`)),
    settings,
    render: { status: "none", progress: 0 },
    publish: {},
  };
};
