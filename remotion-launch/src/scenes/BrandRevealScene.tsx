import {
  AbsoluteFill,
  interpolate,
  spring,
  useCurrentFrame,
  useVideoConfig,
} from "remotion";
import {
  AnimatedIn,
  Backdrop,
  BrandMark,
  CaptionBar,
  COLORS,
  Eyebrow,
  FadeScene,
} from "../components/Visuals";

export const BrandRevealScene: React.FC = () => {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const scale = spring({
    frame: frame - 5,
    fps,
    config: { damping: 12, stiffness: 90, mass: 0.8 },
  });
  const ringScale = interpolate(scale, [0, 1], [0.55, 1.7]);
  const ringOpacity = interpolate(scale, [0, 0.7, 1], [0, 0.5, 0]);

  return (
    <FadeScene duration={230}>
      <Backdrop accent={COLORS.yellow} />
      <AbsoluteFill style={{ alignItems: "center", justifyContent: "center" }}>
        <div
          style={{
            position: "absolute",
            width: 300,
            height: 300,
            borderRadius: "50%",
            border: `2px solid ${COLORS.yellow}`,
            transform: `scale(${ringScale})`,
            opacity: ringOpacity,
          }}
        />
        <div style={{ textAlign: "center", marginTop: -38 }}>
          <AnimatedIn delay={3}>
            <Eyebrow accent={COLORS.yellow}>Now live in Mati City</Eyebrow>
          </AnimatedIn>
          <div
            style={{
              display: "flex",
              alignItems: "center",
              justifyContent: "center",
              gap: 22,
              margin: "30px 0 12px",
              transform: `scale(${interpolate(scale, [0, 1], [0.84, 1])})`,
            }}
          >
            <BrandMark size={96} />
            <h1
              style={{
                color: COLORS.ink,
                fontSize: 82,
                lineHeight: 1,
                letterSpacing: -4,
                margin: 0,
                fontWeight: 800,
              }}
            >
              <span style={{ color: COLORS.ink }}>GasTrak</span>{" "}
              <span
                style={{
                  color: COLORS.yellow,
                  background: COLORS.ink,
                  borderRadius: 8,
                  padding: "0 10px 6px",
                }}
              >
                Mati
              </span>
            </h1>
          </div>
          <AnimatedIn delay={15}>
            <p
              style={{
                color: COLORS.muted,
                fontSize: 30,
                margin: "22px 0 0",
                letterSpacing: 0.2,
              }}
            >
              Fuel prices, made easier to see.
            </p>
          </AnimatedIn>
        </div>
      </AbsoluteFill>
      <CaptionBar>One place to check prices, find stations, and share what you see.</CaptionBar>
    </FadeScene>
  );
};
