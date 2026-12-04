import React from "react";
import { Composition } from "remotion";
import { VerticalClip } from "./VerticalClip";
import { defaultClipProps, FPS, HEIGHT, totalDurationInFrames, WIDTH, type ClipProps } from "./types";

export const RemotionRoot: React.FC = () => (
  <Composition
    id="VerticalClip"
    component={VerticalClip}
    width={WIDTH}
    height={HEIGHT}
    fps={FPS}
    durationInFrames={300}
    defaultProps={defaultClipProps}
    calculateMetadata={({ props }: { props: ClipProps }) => ({
      durationInFrames: totalDurationInFrames(props),
    })}
  />
);
