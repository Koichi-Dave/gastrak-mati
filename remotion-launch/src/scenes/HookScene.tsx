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
  GlassCard,
} from "../components/Visuals";

const PricePreview: React.FC = () => (
  <GlassCard
    style={{
      width: 410,
      padding: 26,
      transform: "rotate(-3deg)",
    }}
  >
    <div style={{ display: "flex", justifyContent: "space-between", marginBottom: 20 }}>
      <div>
        <div style={{ color: COLORS.muted, fontSize: 14, fontWeight: 700 }}>
          MATI CITY · PRICE BOARD
        </div>
        <div style={{ color: COLORS.ink, fontSize: 24, fontWeight: 800, marginTop: 6 }}>
          Compare fuel prices
        </div>
      </div>
      <span
        style={{
          color: COLORS.green,
          fontSize: 13,
          fontWeight: 800,
          padding: "8px 11px",
          borderRadius: 16,
          background: "#E8F5F0",
          height: 32,
        }}
      >
        LIVE LISTINGS
      </span>
    </div>
    {[
      ["Unleaded 91", "₱63.20", COLORS.navy],
      ["Premium 95", "₱64.80", COLORS.green],
      ["Diesel", "₱59.45", "#C28B00"],
    ].map(([label, price, color]) => (
      <div
        key={label}
        style={{
          display: "flex",
          alignItems: "center",
          justifyContent: "space-between",
          borderTop: `1px solid ${COLORS.border}`,
          padding: "15px 0",
        }}
      >
        <span style={{ color: COLORS.navy, fontSize: 18 }}>{label}</span>
        <strong style={{ color, fontSize: 24 }}>{price}</strong>
      </div>
    ))}
    <div style={{ color: COLORS.muted, fontSize: 12, marginTop: 4 }}>
      Illustrative values · Check the latest station updates
    </div>
  </GlassCard>
);

export const HookScene: React.FC = () => {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const drift = Math.sin(frame / 24) * 9;
  const priceSpring = spring({ frame: frame - 14, fps, config: { damping: 16 } });
  const cardY = interpolate(priceSpring, [0, 1], [70, 0]);

  return (
    <FadeScene duration={259}>
      <Backdrop />
      <AbsoluteFill style={{ padding: "56px 66px" }}>
        <div style={{ display: "flex", alignItems: "center", gap: 12 }}>
          <BrandMark size={52} />
          <span style={{ color: COLORS.ink, fontSize: 21, fontWeight: 800 }}>
            MATI CITY
          </span>
        </div>

        <div style={{ marginTop: 86, width: 535 }}>
          <AnimatedIn delay={2}>
            <Eyebrow accent={COLORS.yellow}>Before you head out</Eyebrow>
          </AnimatedIn>
          <AnimatedIn delay={8}>
            <h1
              style={{
                color: COLORS.ink,
                fontSize: 64,
                lineHeight: 1.08,
                letterSpacing: -2.7,
                margin: "24px 0 18px",
                fontWeight: 800,
              }}
            >
              Not sure what
              <br />
              fuel costs today?
            </h1>
          </AnimatedIn>
          <AnimatedIn delay={17}>
            <p
              style={{
                color: COLORS.muted,
                fontSize: 27,
                lineHeight: 1.5,
                maxWidth: 470,
                margin: 0,
              }}
            >
              Check station rates around Mati before you make the trip.
            </p>
          </AnimatedIn>
        </div>

        <div
          style={{
            position: "absolute",
            right: 24,
            top: 280 + drift,
            transform: `translateY(${cardY}px)`,
          }}
        >
          <PricePreview />
        </div>
        <div
          style={{
            position: "absolute",
            right: 80,
            bottom: 180,
            border: "1px solid #BFDBFE",
            background: "#EFF6FF",
            borderRadius: 18,
            padding: "16px 21px",
            color: COLORS.blue,
            fontSize: 18,
            fontWeight: 800,
            transform: `translateY(${-drift}px)`,
            boxShadow: "0 8px 24px rgba(16,26,48,.08)",
          }}
        >
          ⌖ &nbsp; Find a station near you
        </div>
      </AbsoluteFill>
      <CaptionBar>Get a clearer picture of fuel prices before you go.</CaptionBar>
    </FadeScene>
  );
};
