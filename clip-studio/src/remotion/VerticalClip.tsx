import React from "react";
import {
  AbsoluteFill,
  Audio,
  Easing,
  interpolate,
  OffthreadVideo,
  Sequence,
  useCurrentFrame,
  useVideoConfig,
} from "remotion";
import { linearTiming, TransitionSeries, type TransitionPresentation } from "@remotion/transitions";
import { fade } from "@remotion/transitions/fade";
import { slide } from "@remotion/transitions/slide";
import { wipe } from "@remotion/transitions/wipe";
import { flip } from "@remotion/transitions/flip";
import { clockWipe } from "@remotion/transitions/clock-wipe";
import { Captions } from "./Captions";
import { fontFamily } from "./fonts";
import {
  effectiveTransitionFrames,
  FPS,
  HEIGHT,
  msToFrames,
  WIDTH,
  type ClipProps,
  type Segment,
  type TransitionType,
} from "./types";

// eslint-disable-next-line @typescript-eslint/no-explicit-any
const presentationFor = (t: TransitionType, i: number): TransitionPresentation<any> => {
  switch (t) {
    case "slide":
      return slide({ direction: i % 2 === 0 ? "from-right" : "from-left" });
    case "wipe":
      return wipe({ direction: "from-left" });
    case "flip":
      return flip({ direction: "from-right" });
    case "clock-wipe":
      return clockWipe({ width: WIDTH, height: HEIGHT });
    case "fade":
    default:
      return fade();
  }
};

/** Vídeo horizontal adaptado ao 9:16 */
const FramedVideo: React.FC<{
  src: string;
  bgSrc: string | null;
  seg: Segment;
  layout: ClipProps["layout"];
  focusX: number;
}> = ({
  src,
  bgSrc,
  seg,
  layout,
  focusX,
}) => {
  const trimBefore = Math.round((seg.startMs / 1000) * FPS);
  const trimAfter = Math.round((seg.endMs / 1000) * FPS);
  const common = { src, trimBefore, trimAfter } as const;

  if (layout === "fill") {
    return (
      <AbsoluteFill style={{ backgroundColor: "black" }}>
        <OffthreadVideo
          {...common}
          style={{ width: "100%", height: "100%", objectFit: "cover", objectPosition: `${focusX * 100}% 50%` }}
        />
      </AbsoluteFill>
    );
  }

  // "blur": fundo desfocado + vídeo inteiro no centro
  return (
    <AbsoluteFill style={{ backgroundColor: "black" }}>
      {bgSrc ? (
        // fundo pré-desfocado pelo ffmpeg (barato de renderizar)
        <OffthreadVideo
          src={bgSrc}
          trimBefore={trimBefore}
          trimAfter={trimAfter}
          muted
          style={{ position: "absolute", width: "100%", height: "100%", objectFit: "cover" }}
        />
      ) : (
        // alternativa: desfoque em 1/4 da resolução e ampliado
        <div
          style={{
            position: "absolute",
            width: WIDTH / 4,
            height: HEIGHT / 4,
            transformOrigin: "top left",
            transform: "scale(4.8)",
            left: -(WIDTH * 0.1),
            top: -(HEIGHT * 0.1),
            filter: "blur(8px) brightness(0.55)",
          }}
        >
          <OffthreadVideo {...common} muted style={{ width: "100%", height: "100%", objectFit: "cover" }} />
        </div>
      )}
      <AbsoluteFill style={{ justifyContent: "center", alignItems: "center" }}>
        <OffthreadVideo {...common} style={{ width: "100%", height: "auto" }} />
      </AbsoluteFill>
    </AbsoluteFill>
  );
};

/** Leve "zoom de respiração" para dar movimento a cada trecho */
const KenBurns: React.FC<{ children: React.ReactNode; durationInFrames: number; index: number }> = ({
  children,
  durationInFrames,
  index,
}) => {
  const frame = useCurrentFrame();
  const from = index % 2 === 0 ? 1 : 1.06;
  const to = index % 2 === 0 ? 1.06 : 1;
  const scale = interpolate(frame, [0, durationInFrames], [from, to], {
    extrapolateRight: "clamp",
    easing: Easing.inOut(Easing.quad),
  });
  return <AbsoluteFill style={{ transform: `scale(${scale})` }}>{children}</AbsoluteFill>;
};

const Hook: React.FC<{ text: string }> = ({ text }) => {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const dur = Math.round(fps * 3);
  const opacity = interpolate(frame, [0, 6, dur - 8, dur], [0, 1, 1, 0], { extrapolateRight: "clamp" });
  const y = interpolate(frame, [0, 8], [-40, 0], { extrapolateRight: "clamp", easing: Easing.out(Easing.cubic) });
  if (frame > dur) return null;
  return (
    <AbsoluteFill style={{ alignItems: "center", paddingTop: 260 }}>
      <div
        style={{
          opacity,
          transform: `translateY(${y}px)`,
          maxWidth: 900,
          background: "white",
          color: "black",
          fontFamily: `${fontFamily}, 'Arial Black', sans-serif`,
          fontWeight: 900,
          fontSize: 60,
          lineHeight: 1.15,
          textAlign: "center",
          padding: "22px 34px",
          borderRadius: 20,
          boxShadow: "0 10px 30px rgba(0,0,0,0.35)",
        }}
      >
        {text}
      </div>
    </AbsoluteFill>
  );
};

export const VerticalClip: React.FC<ClipProps> = (props) => {
  const { fps, durationInFrames } = useVideoConfig();
  const segFrames = props.segments.map((s) => msToFrames(s.endMs - s.startMs));

  // Momento (no vídeo final) em que cada transição acontece, para o efeito sonoro
  const transitionStarts: number[] = [];
  let cursor = 0;
  segFrames.forEach((f, i) => {
    cursor += f;
    const t = props.transitions[i];
    if (i < segFrames.length - 1) {
      const tf = t && t !== "cut" ? effectiveTransitionFrames(props.transitionFrames, f, segFrames[i + 1]) : 0;
      cursor -= tf;
      transitionStarts.push(cursor);
    }
  });

  const children: React.ReactNode[] = [];
  props.segments.forEach((seg, i) => {
    children.push(
      <TransitionSeries.Sequence key={`s${i}`} durationInFrames={segFrames[i]}>
        <KenBurns durationInFrames={segFrames[i]} index={i}>
          <FramedVideo src={props.src} bgSrc={props.bgSrc} seg={seg} layout={props.layout} focusX={props.focusX} />
        </KenBurns>
        {props.showCaptions && (
          <Captions
            captions={props.captions}
            sourceStartMs={seg.startMs}
            sourceEndMs={seg.endMs}
            style={props.captionStyle}
            highlightColor={props.highlightColor}
            emphasisWords={props.emphasisWords}
          />
        )}
      </TransitionSeries.Sequence>,
    );
    const t = props.transitions[i];
    if (i < props.segments.length - 1 && t && t !== "cut") {
      children.push(
        <TransitionSeries.Transition
          key={`t${i}`}
          presentation={presentationFor(t, i)}
          timing={linearTiming({
            durationInFrames: effectiveTransitionFrames(props.transitionFrames, segFrames[i], segFrames[i + 1]),
          })}
        />,
      );
    }
  });

  return (
    <AbsoluteFill style={{ backgroundColor: "black" }}>
      <TransitionSeries>{children}</TransitionSeries>

      {props.hook ? <Hook text={props.hook} /> : null}

      {props.musicSrc ? (
        <Audio
          src={props.musicSrc}
          loop
          volume={(f) =>
            interpolate(f, [0, fps, durationInFrames - fps, durationInFrames], [0, props.musicVolume, props.musicVolume, 0], {
              extrapolateLeft: "clamp",
              extrapolateRight: "clamp",
            })
          }
        />
      ) : null}

      {props.sfxSrc
        ? transitionStarts.map((start, i) =>
            props.transitions[i] && props.transitions[i] !== "cut" ? (
              <Sequence key={`sfx${i}`} from={Math.max(0, start - 3)} durationInFrames={fps * 2}>
                <Audio src={props.sfxSrc!} volume={props.sfxVolume} />
              </Sequence>
            ) : null,
          )
        : null}
    </AbsoluteFill>
  );
};
