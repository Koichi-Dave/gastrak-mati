import "./styles.css";
import { Audio } from "@remotion/media";
import { AbsoluteFill, interpolate, Sequence, staticFile } from "remotion";
import { LandscapeShowreelScenes } from "./scenes/LandscapeShowreelScenes";

const DURATION_IN_FRAMES = 1437;
const SCENE_HIT_FRAMES = [0, 259, 489, 720, 949, 1170];

const SoundCue: React.FC<{
  from: number;
  durationInFrames: number;
  src: string;
  volume: number;
}> = ({ from, durationInFrames, src, volume }) => (
  <Sequence from={from} durationInFrames={durationInFrames}>
    <Audio src={staticFile(src)} volume={volume} />
  </Sequence>
);

const HypeMusic: React.FC = () => (
  <Audio
    src={staticFile("hype-launch-bed.wav")}
    volume={(frame) => {
      const sceneLift = Math.max(
        0,
        ...SCENE_HIT_FRAMES.map((hitFrame) =>
          interpolate(
            frame,
            [hitFrame - 12, hitFrame, hitFrame + 5, hitFrame + 24],
            [0, 0.18, 0.18, 0],
            { extrapolateLeft: "clamp", extrapolateRight: "clamp" },
          ),
        ),
      );
      const ctaLift = interpolate(frame, [1170, 1192], [0, 0.19], {
        extrapolateLeft: "clamp",
        extrapolateRight: "clamp",
      });
      const fadeIn = interpolate(frame, [0, 45], [0, 1], {
        extrapolateLeft: "clamp",
        extrapolateRight: "clamp",
      });
      const fadeOut = interpolate(
        frame,
        [DURATION_IN_FRAMES - 45, DURATION_IN_FRAMES],
        [1, 0],
        { extrapolateLeft: "clamp", extrapolateRight: "clamp" },
      );

      return (0.35 + sceneLift + ctaLift) * fadeIn * fadeOut;
    }}
  />
);

export const GasTrakShowreel: React.FC = () => (
  <AbsoluteFill style={{ backgroundColor: "#FFFFFF" }}>
    <LandscapeShowreelScenes />
    <Audio src={staticFile("voiceover.mp3")} volume={1} />
    <HypeMusic />
    <SoundCue from={0} durationInFrames={21} src="scene-whoosh.wav" volume={0.52} />
    <SoundCue from={259} durationInFrames={42} src="brand-chime.wav" volume={0.56} />
    <SoundCue from={489} durationInFrames={21} src="scene-whoosh.wav" volume={0.52} />
    <SoundCue from={720} durationInFrames={21} src="scene-whoosh.wav" volume={0.52} />
    <SoundCue from={949} durationInFrames={21} src="scene-whoosh.wav" volume={0.52} />
    <SoundCue from={1170} durationInFrames={21} src="scene-whoosh.wav" volume={0.52} />
    <SoundCue from={516} durationInFrames={12} src="ui-pop.wav" volume={0.5} />
    <SoundCue from={593} durationInFrames={12} src="ui-pop.wav" volume={0.5} />
    <SoundCue from={670} durationInFrames={12} src="ui-pop.wav" volume={0.5} />
    <SoundCue from={747} durationInFrames={12} src="ui-pop.wav" volume={0.5} />
    <SoundCue from={984} durationInFrames={12} src="ui-pop.wav" volume={0.5} />
    <SoundCue from={1020} durationInFrames={12} src="ui-pop.wav" volume={0.5} />
    <SoundCue from={1056} durationInFrames={12} src="ui-pop.wav" volume={0.5} />
    <SoundCue from={1192} durationInFrames={42} src="brand-chime.wav" volume={0.56} />
  </AbsoluteFill>
);
