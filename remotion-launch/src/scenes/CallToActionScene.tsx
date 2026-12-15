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
  COLORS,
  Eyebrow,
  FadeScene,
} from "../components/Visuals";

export const CallToActionScene: React.FC = () => {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const enter = spring({
    frame: frame - 4,
    fps,
    config: { damping: 15, stiffness: 85 },
  });
  const glow = interpolate(Math.sin(frame / 13), [-1, 1], [0.08, 0.16]);

  return (
    <FadeScene duration={201}>
      <Backdrop accent={COLORS.yellow} />
      <AbsoluteFill
        style={{
          alignItems: "center",
          justifyContent: "center",
          textAlign: "center",
          padding: "48px 50px",
        }}
      >
        <div
          style={{
            position: "absolute",
            width: 460,
            height: 460,
            borderRadius: "50%",
            background: COLORS.yellow,
            filter: "blur(130px)",
            opacity: glow,
          }}
        />
        <div style={{ position: "relative", transform: `scale(${0.9 + enter * 0.1})` }}>
          <AnimatedIn delay={5}>
            <Eyebrow accent={COLORS.green}>
              <span>
                <span style={{ color: COLORS.ink }}>GasTrak</span>{" "}
                <span
                  style={{
                    color: COLORS.yellow,
                    background: COLORS.ink,
                    borderRadius: 4,
                    padding: "1px 5px",
                  }}
                >
                  Mati
                </span>{" "}
                is live
              </span>
            </Eyebrow>
          </AnimatedIn>
          <div style={{ display: "flex", justifyContent: "center", margin: "26px 0 12px" }}>
            <BrandMark size={108} />
          </div>
          <AnimatedIn delay={10}>
            <h1
              style={{
                color: COLORS.ink,
                fontSize: 76,
                lineHeight: 1,
                letterSpacing: -3.5,
                margin: "18px 0 22px",
                fontWeight: 800,
              }}
            >
              Check it out.
              <br />
              <span style={{ color: COLORS.green }}>Share it around.</span>
            </h1>
          </AnimatedIn>
          <AnimatedIn delay={18}>
            <div
              style={{
                display: "inline-flex",
                alignItems: "center",
                gap: 14,
                padding: "19px 28px",
                border: `1px solid ${COLORS.border}`,
                background: COLORS.white,
                borderRadius: 16,
                color: COLORS.navy,
                fontSize: 25,
                fontWeight: 800,
                boxShadow: "0 12px 34px rgba(16,26,48,.12)",
              }}
            >
              <span style={{ color: COLORS.green }}>↗</span>
              gastrak-mati.infinityfreeapp.com
            </div>
          </AnimatedIn>
          <p
            style={{
              marginTop: 25,
              color: COLORS.muted,
              fontSize: 24,
            }}
          >
            Local fuel prices, at a glance.
          </p>
        </div>
      </AbsoluteFill>
      <div
        style={{
          position: "absolute",
          left: 0,
          right: 0,
          bottom: 38,
          textAlign: "center",
          color: COLORS.muted,
          fontSize: 17,
          letterSpacing: 1.4,
          textTransform: "uppercase",
        }}
      >
        Made for Mati City
      </div>
    </FadeScene>
  );
};
