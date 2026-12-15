import { AbsoluteFill, interpolate, useCurrentFrame } from "remotion";
import {
  AnimatedIn,
  Backdrop,
  CaptionBar,
  COLORS,
  Eyebrow,
  FadeScene,
  GlassCard,
} from "../components/Visuals";

const PORTALS = [
  {
    number: "01",
    title: "Motorists",
    subtitle: "Check. Compare. Report.",
    detail: "A clearer view of local fuel prices and nearby stations.",
    accent: COLORS.green,
    icon: "M",
  },
  {
    number: "02",
    title: "Station Managers",
    subtitle: "Keep listings current.",
    detail: "Update fuel prices and station information.",
    accent: "#C28B00",
    icon: "S",
  },
  {
    number: "03",
    title: "City BPLO",
    subtitle: "Review and monitor.",
    detail: "See reports, station activity, and price trends.",
    accent: COLORS.navy,
    icon: "C",
  },
] as const;

export const PortalsScene: React.FC = () => {
  const frame = useCurrentFrame();
  const breathe = interpolate(Math.sin(frame / 22), [-1, 1], [-3, 3]);

  return (
    <FadeScene duration={287}>
      <Backdrop accent={COLORS.green} />
      <AbsoluteFill style={{ padding: "68px 64px" }}>
        <div style={{ textAlign: "center" }}>
          <AnimatedIn delay={2}>
            <Eyebrow accent={COLORS.green}>One city · Three portals</Eyebrow>
          </AnimatedIn>
          <AnimatedIn delay={8}>
            <h2
              style={{
                color: COLORS.ink,
                fontSize: 54,
                letterSpacing: -2,
                margin: "20px 0 0",
                fontWeight: 800,
              }}
            >
              Built for the whole community.
            </h2>
          </AnimatedIn>
        </div>

        <div
          style={{
            display: "grid",
            gridTemplateColumns: "repeat(3, 1fr)",
            gap: 20,
            marginTop: 90,
          }}
        >
          {PORTALS.map((portal, index) => (
            <AnimatedIn key={portal.title} delay={12 + index * 8}>
              <GlassCard
                style={{
                  minHeight: 370,
                  padding: "30px 26px",
                  borderTop: `4px solid ${portal.accent}`,
                  transform: `translateY(${index === 1 ? breathe : -breathe}px)`,
                }}
              >
                <div
                  style={{
                    width: 64,
                    height: 64,
                    borderRadius: 20,
                    display: "grid",
                    placeItems: "center",
                    color: portal.accent,
                    fontSize: 30,
                    fontWeight: 800,
                    background: `${portal.accent}14`,
                    border: `1px solid ${portal.accent}36`,
                  }}
                >
                  {portal.icon}
                </div>
                <div
                  style={{
                    color: portal.accent,
                    fontSize: 14,
                    letterSpacing: 1.5,
                    fontWeight: 800,
                    marginTop: 30,
                  }}
                >
                  PORTAL {portal.number}
                </div>
                <h3
                  style={{
                    color: COLORS.ink,
                    fontSize: 26,
                    lineHeight: 1.2,
                    margin: "12px 0 8px",
                    fontWeight: 800,
                  }}
                >
                  {portal.title}
                </h3>
                <div style={{ color: COLORS.navy, fontSize: 17, fontWeight: 700 }}>
                  {portal.subtitle}
                </div>
                <p
                  style={{
                    color: COLORS.muted,
                    fontSize: 16,
                    lineHeight: 1.5,
                    marginTop: 16,
                  }}
                >
                  {portal.detail}
                </p>
              </GlassCard>
            </AnimatedIn>
          ))}
        </div>
      </AbsoluteFill>
      <CaptionBar>
        Useful information for motorists, station managers, and City BPLO.
      </CaptionBar>
    </FadeScene>
  );
};
