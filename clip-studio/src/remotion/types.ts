import type { Caption } from "@remotion/captions";

export type TransitionType = "cut" | "fade" | "slide" | "wipe" | "flip" | "clock-wipe";

export type Segment = {
  /** Início do trecho no vídeo original (ms) */
  startMs: number;
  /** Fim do trecho no vídeo original (ms) */
  endMs: number;
};

export type CaptionStyle = "karaoke" | "bold" | "minimal";
export type Layout = "fill" | "blur";

export type ClipProps = {
  src: string;
  /** Versão pequena e já desfocada do vídeo (gerada pelo ffmpeg) para o fundo do layout "blur" */
  bgSrc: string | null;
  /** Trechos do vídeo original que formam o corte, em ordem */
  segments: Segment[];
  /** Transição entre o trecho i e o trecho i+1 (length = segments.length - 1) */
  transitions: TransitionType[];
  transitionFrames: number;
  /** Legendas palavra a palavra, com tempos relativos ao vídeo ORIGINAL */
  captions: Caption[];
  showCaptions: boolean;
  captionStyle: CaptionStyle;
  highlightColor: string;
  /** Palavras que recebem destaque extra nas legendas */
  emphasisWords: string[];
  /** Título/gancho exibido nos primeiros segundos (vazio = sem título) */
  hook: string;
  layout: Layout;
  /** Posição horizontal do enquadramento no modo "fill" (0 = esquerda, 1 = direita) */
  focusX: number;
  musicSrc: string | null;
  musicVolume: number;
  sfxSrc: string | null;
  sfxVolume: number;
};

export const FPS = 30;
export const WIDTH = 1080;
export const HEIGHT = 1920;

export const msToFrames = (ms: number) => Math.max(1, Math.round((ms / 1000) * FPS));

/** Duração total, descontando a sobreposição das transições */
export const totalDurationInFrames = (p: Pick<ClipProps, "segments" | "transitions" | "transitionFrames">) => {
  const segFrames = p.segments.map((s) => msToFrames(s.endMs - s.startMs));
  let total = segFrames.reduce((a, b) => a + b, 0);
  p.transitions.forEach((t, i) => {
    if (t !== "cut" && i < segFrames.length - 1) {
      total -= effectiveTransitionFrames(p.transitionFrames, segFrames[i], segFrames[i + 1]);
    }
  });
  return Math.max(1, total);
};

/** A transição não pode ser maior que os trechos que ela une */
export const effectiveTransitionFrames = (wanted: number, a: number, b: number) =>
  Math.max(1, Math.min(wanted, Math.floor(a / 2), Math.floor(b / 2)));

export const defaultClipProps: ClipProps = {
  src: "https://remotion.media/BigBuckBunny.mp4",
  bgSrc: null,
  segments: [
    { startMs: 0, endMs: 4000 },
    { startMs: 10000, endMs: 15000 },
  ],
  transitions: ["fade"],
  transitionFrames: 12,
  captions: [],
  showCaptions: true,
  captionStyle: "karaoke",
  highlightColor: "#FFD400",
  emphasisWords: [],
  hook: "Exemplo de gancho",
  layout: "blur",
  focusX: 0.5,
  musicSrc: null,
  musicVolume: 0.12,
  sfxSrc: null,
  sfxVolume: 0.5,
};
