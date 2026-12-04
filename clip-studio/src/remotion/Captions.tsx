import React, { useMemo } from "react";
import { AbsoluteFill, interpolate, spring, useCurrentFrame, useVideoConfig } from "remotion";
import { createTikTokStyleCaptions, type Caption } from "@remotion/captions";
import type { CaptionStyle } from "./types";
import { fontFamily } from "./fonts";

const normalize = (w: string) =>
  w
    .toLowerCase()
    .normalize("NFD")
    .replace(/[̀-ͯ]/g, "")
    .replace(/[^\p{L}\p{N}]/gu, "");

/**
 * Legendas no estilo "TikTok": 1–4 palavras por página, palavra atual destacada.
 * `sourceStartMs` é o ponto do vídeo original onde este trecho começa.
 */
export const Captions: React.FC<{
  captions: Caption[];
  sourceStartMs: number;
  sourceEndMs: number;
  style: CaptionStyle;
  highlightColor: string;
  emphasisWords: string[];
}> = ({ captions, sourceStartMs, sourceEndMs, style, highlightColor, emphasisWords }) => {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const nowMs = sourceStartMs + (frame / fps) * 1000;

  const pages = useMemo(() => {
    const inRange = captions.filter((c) => c.endMs > sourceStartMs && c.startMs < sourceEndMs);
    return createTikTokStyleCaptions({
      captions: inRange,
      combineTokensWithinMilliseconds: style === "minimal" ? 1400 : 900,
    }).pages;
  }, [captions, sourceStartMs, sourceEndMs, style]);

  const emphasis = useMemo(() => new Set(emphasisWords.map(normalize)), [emphasisWords]);

  const page = pages.find((p, i) => {
    const end = Math.min(p.startMs + p.durationMs, pages[i + 1]?.startMs ?? Infinity);
    return nowMs >= p.startMs && nowMs < end;
  });
  if (!page) return null;

  const pageFrame = ((nowMs - page.startMs) / 1000) * fps;
  const pop = spring({ frame: pageFrame, fps, config: { damping: 200 }, durationInFrames: 6 });
  const scale = style === "minimal" ? 1 : interpolate(pop, [0, 1], [0.85, 1]);

  const base: React.CSSProperties = {
    fontFamily: `${fontFamily}, 'Arial Black', sans-serif`,
    fontWeight: style === "minimal" ? 700 : 900,
    fontSize: style === "minimal" ? 58 : 78,
    textTransform: style === "bold" ? "uppercase" : "none",
    lineHeight: 1.15,
    textAlign: "center",
    color: "white",
    WebkitTextStroke: style === "minimal" ? "0px" : "10px black",
    paintOrder: "stroke",
    textShadow: "0 6px 18px rgba(0,0,0,0.55)",
  };

  return (
    <AbsoluteFill style={{ justifyContent: "flex-end", alignItems: "center", paddingBottom: 380 }}>
      <div
        style={{
          ...base,
          maxWidth: 920,
          transform: `scale(${scale})`,
          background: style === "minimal" ? "rgba(0,0,0,0.55)" : undefined,
          padding: style === "minimal" ? "14px 28px" : undefined,
          borderRadius: 18,
          whiteSpace: "pre-wrap",
        }}
      >
        {page.tokens.map((t, i) => {
          const active = nowMs >= t.fromMs && nowMs < t.toMs;
          const emph = emphasis.has(normalize(t.text));
          const color =
            style === "karaoke" ? (active ? highlightColor : "white") : emph ? highlightColor : "white";
          return (
            <React.Fragment key={`${t.fromMs}-${i}`}>
            {i > 0 ? " " : ""}
            <span
              style={{
                color,
                display: "inline-block",
                margin: "0 4px",
                transform: active && style !== "minimal" ? "scale(1.08)" : undefined,
              }}
            >
              {t.text.trim()}
            </span>
            </React.Fragment>
          );
        })}
      </div>
    </AbsoluteFill>
  );
};
