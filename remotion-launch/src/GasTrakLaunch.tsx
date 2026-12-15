import "./styles.css";
import { Audio } from "@remotion/media";
import {
  AbsoluteFill,
  interpolate,
  Sequence,
  staticFile,
} from "remotion";
import { BrandRevealScene } from "./scenes/BrandRevealScene";
import { CallToActionScene } from "./scenes/CallToActionScene";
import { FeatureScene } from "./scenes/FeatureScene";
import { HookScene } from "./scenes/HookScene";
import { PortalsScene } from "./scenes/PortalsScene";

const DURATION_IN_FRAMES = 1437;
const SCENE_HIT_FRAMES = [259, 489, 949];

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

const BackgroundMusic: React.FC = () => (
  <Audio
    src={staticFile("hype-launch-bed.wav")}
    volume={(frame) =>
      (() => {
        const hitLift = Math.max(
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
        const ctaLift = interpolate(
          frame,
          [1236, 1258],
          [0, 0.19],
          { extrapolateLeft: "clamp", extrapolateRight: "clamp" },
        );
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

        return (0.27 + hitLift + ctaLift) * fadeIn * fadeOut;
      })()
    }
  />
);

export const GasTrakLaunch: React.FC = () => (
  <AbsoluteFill style={{ backgroundColor: "#FFFFFF" }}>
    <Sequence from={0} durationInFrames={259}>
      <HookScene />
    </Sequence>
    <Sequence from={259} durationInFrames={230}>
      <BrandRevealScene />
    </Sequence>
    <Sequence from={489} durationInFrames={460}>
      <FeatureScene />
    </Sequence>
    <Sequence from={949} durationInFrames={287}>
      <PortalsScene />
    </Sequence>
    <Sequence from={1236} durationInFrames={201}>
      <CallToActionScene />
    </Sequence>

    <Audio src={staticFile("voiceover.mp3")} volume={1} />
    <BackgroundMusic />
    <SoundCue from={259} durationInFrames={42} src="brand-chime.wav" volume={0.56} />
    <SoundCue from={489} durationInFrames={21} src="scene-whoosh.wav" volume={0.52} />
    <SoundCue from={949} durationInFrames={21} src="scene-whoosh.wav" volume={0.52} />
    <SoundCue from={1236} durationInFrames={21} src="scene-whoosh.wav" volume={0.52} />
    <SoundCue from={516} durationInFrames={12} src="ui-pop.wav" volume={0.5} />
    <SoundCue from={631} durationInFrames={12} src="ui-pop.wav" volume={0.5} />
    <SoundCue from={746} durationInFrames={12} src="ui-pop.wav" volume={0.5} />
    <SoundCue from={861} durationInFrames={12} src="ui-pop.wav" volume={0.5} />
    <SoundCue from={1258} durationInFrames={42} src="brand-chime.wav" volume={0.56} />
  </AbsoluteFill>
);
