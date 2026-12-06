import React from "react";
import { CanvasImage, interpolate, staticFile, useCurrentFrame, useVideoConfig } from "remotion";
import type { SlideChange, SlideTransition, Timeline } from "./types";

const SLIDE_W = 1920;
const SLIDE_H = 1080;

/** Calcula quais slides estão visíveis agora e o progresso da transição. */
const useSlideState = (timeline: Timeline) => {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const t = frame / fps;
  const slides = timeline.slides;

  let index = -1;
  for (let i = 0; i < slides.length; i++) {
    if (slides[i].at <= t) index = i;
  }
  if (index < 0) return null;

  const current = slides[index];
  const previous = index > 0 ? slides[index - 1] : null;
  const type: SlideTransition = current.transition ?? timeline.slideTransition.type;
  const secs = Math.max(timeline.slideTransition.seconds, 0.001);
  const progress =
    type === "none" || !previous
      ? 1
      : interpolate(t, [current.at, current.at + secs], [0, 1], {
          extrapolateLeft: "clamp",
          extrapolateRight: "clamp",
        });
  return { current, previous, type, progress };
};

const SlideImg: React.FC<{ slide: SlideChange; style?: React.CSSProperties }> = ({ slide, style }) => (
  <CanvasImage
    src={staticFile(`slides/${slide.file}`)}
    style={{ position: "absolute", inset: 0, width: "100%", height: "100%", objectFit: "contain", ...style }}
  />
);

/**
 * Conteúdo do "telão": slide atual + transição vinda do slide anterior.
 * Tem tamanho fixo de 1920x1080 e é escalado/posicionado por quem o usa.
 */
export const SlideStage: React.FC<{ timeline: Timeline }> = ({ timeline }) => {
  const state = useSlideState(timeline);
  if (!state) {
    return <div style={{ width: SLIDE_W, height: SLIDE_H, background: "#000" }} />;
  }
  const { current, previous, type, progress } = state;
  const transitioning = previous && progress < 1;

  return (
    <div style={{ position: "relative", width: SLIDE_W, height: SLIDE_H, background: "#000", overflow: "hidden" }}>
      {transitioning && type === "fade" ? (
        <>
          <SlideImg slide={previous} />
          <SlideImg slide={current} style={{ opacity: progress }} />
        </>
      ) : null}
      {transitioning && type === "slide" ? (
        <>
          <SlideImg slide={previous} style={{ translate: `${-progress * SLIDE_W}px 0` }} />
          <SlideImg slide={current} style={{ translate: `${(1 - progress) * SLIDE_W}px 0` }} />
        </>
      ) : null}
      {!transitioning ? <SlideImg slide={current} /> : null}
    </div>
  );
};

export { SLIDE_W, SLIDE_H };
