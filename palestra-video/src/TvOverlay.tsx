import React from "react";
import { AbsoluteFill } from "remotion";
import { SlideStage, SLIDE_H, SLIDE_W } from "./SlideStage";
import { cornerPinMatrix3d } from "./homography";
import type { Timeline } from "./types";

/** Mostra os slides como uma TV (moldura) ou encaixados em perspectiva na TV da gravação. */
export const TvOverlay: React.FC<{ timeline: Timeline }> = ({ timeline }) => {
  const tv = timeline.tv;

  if (tv.mode === "corner-pin") {
    return (
      <AbsoluteFill style={{ pointerEvents: "none" }}>
        <div
          style={{
            position: "absolute",
            left: 0,
            top: 0,
            width: SLIDE_W,
            height: SLIDE_H,
            transformOrigin: "0 0",
            transform: cornerPinMatrix3d(SLIDE_W, SLIDE_H, tv.corners),
          }}
        >
          <SlideStage timeline={timeline} />
        </div>
      </AbsoluteFill>
    );
  }

  const bezel = tv.bezel ?? 14;
  const scale = tv.width / SLIDE_W;
  const screenH = SLIDE_H * scale;
  return (
    <AbsoluteFill style={{ pointerEvents: "none" }}>
      <div
        style={{
          position: "absolute",
          left: tv.x,
          top: tv.y,
          width: tv.width + bezel * 2,
          height: screenH + bezel * 2,
          padding: bezel,
          boxSizing: "border-box",
          background: "#0b0b0d",
          borderRadius: 14,
          boxShadow: "0 18px 50px rgba(0,0,0,.55), inset 0 0 0 2px #2a2a2e",
        }}
      >
        <div style={{ width: tv.width, height: screenH, overflow: "hidden", borderRadius: 4 }}>
          <div style={{ width: SLIDE_W, height: SLIDE_H, transformOrigin: "0 0", scale: String(scale) }}>
            <SlideStage timeline={timeline} />
          </div>
        </div>
      </div>
    </AbsoluteFill>
  );
};
