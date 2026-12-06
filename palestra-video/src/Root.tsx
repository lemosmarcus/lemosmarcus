import React from "react";
import { CalculateMetadataFunction, Composition } from "remotion";
import { Palestra } from "./Palestra";
import timelineJson from "../data/timeline.json";
import type { Timeline } from "./types";

type Props = { timeline: Timeline };

const calculateMetadata: CalculateMetadataFunction<Props> = ({ props }) => {
  const t = props.timeline;
  return {
    durationInFrames: Math.round(t.durationSeconds * t.fps),
    fps: t.fps,
    width: t.width,
    height: t.height,
  };
};

export const RemotionRoot: React.FC = () => {
  const timeline = timelineJson as Timeline;
  return (
    <Composition
      id="Palestra"
      component={Palestra}
      durationInFrames={Math.round(timeline.durationSeconds * timeline.fps)}
      fps={timeline.fps}
      width={timeline.width}
      height={timeline.height}
      defaultProps={{ timeline }}
      calculateMetadata={calculateMetadata}
    />
  );
};
