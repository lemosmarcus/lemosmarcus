import React from "react";
import { AbsoluteFill, Sequence, interpolate, staticFile, useCurrentFrame, useVideoConfig } from "remotion";
import { Video } from "@remotion/media";
import { TvOverlay } from "./TvOverlay";
import type { Timeline, VideoClip } from "./types";

const FADE = 0.3; // segundos de fade na entrada/saída do vídeo em tela cheia

export const Palestra: React.FC<{ timeline: Timeline }> = ({ timeline }) => {
  const { fps } = useVideoConfig();
  const trimBefore = Math.round((timeline.speaker.trimFrom ?? 0) * fps);

  // Intervalos (em frames) onde o palestrante deve ser silenciado.
  const muteRanges = timeline.videos
    .filter((v) => !v.keepSpeakerAudio)
    .map((v) => [Math.round(v.at * fps), Math.round((v.at + v.duration) * fps)] as const);

  const speakerVolume = (f: number) => {
    for (const [s, e] of muteRanges) {
      if (f >= s - 3 && f <= e + 3) return 0;
    }
    return 1;
  };

  return (
    <AbsoluteFill style={{ background: "#000" }}>
      {/* 1. Câmera principal (palestrante) durante toda a palestra */}
      <Video
        src={staticFile(timeline.speaker.file)}
        trimBefore={trimBefore}
        volume={speakerVolume}
        objectFit="cover"
        style={{ width: "100%", height: "100%" }}
      />

      {/* 2. Slides na TV (a TV some enquanto um vídeo está em tela cheia) */}
      <TvOverlay timeline={timeline} />

      {/* 3. Vídeos em tela cheia */}
      {timeline.videos.map((clip) => {
        const from = Math.round(clip.at * fps);
        const dur = Math.round(clip.duration * fps);
        const fade = Math.round(FADE * fps);
        return (
          <Sequence key={`${clip.file}-${clip.at}`} from={from} durationInFrames={dur} premountFor={2 * fps}>
            <FullscreenClip clip={clip} fade={fade} dur={dur} fps={fps} />
          </Sequence>
        );
      })}
    </AbsoluteFill>
  );
};

const FullscreenClip: React.FC<{ clip: VideoClip; fade: number; dur: number; fps: number }> = ({
  clip,
  fade,
  dur,
  fps,
}) => {
  const frame = useCurrentFrame();
  const opacity = interpolate(frame, [0, fade, dur - fade, dur], [0, 1, 1, 0], {
    extrapolateLeft: "clamp",
    extrapolateRight: "clamp",
  });
  return (
    <AbsoluteFill style={{ background: "#000", opacity }}>
      <Video
        src={staticFile(`videos/${clip.file}`)}
        trimBefore={Math.round((clip.trimFrom ?? 0) * fps)}
        volume={(clip.volume ?? 1) * opacity}
        objectFit="contain"
        style={{ width: "100%", height: "100%" }}
      />
    </AbsoluteFill>
  );
};
