import type { CSSProperties, ReactNode } from "react";
import {
  AbsoluteFill,
  Img,
  interpolate,
  spring,
  useCurrentFrame,
  useVideoConfig,
} from "remotion";
import { staticFile } from "remotion";

export const COLORS = {
  ink: "#101A30",
  navy: "#26344C",
  white: "#FFFFFF",
  surface: "#F8FAFC",
  yellow: "#F5C928",
  green: "#168B67",
  muted: "#687386",
  border: "#E3E8EF",
  blue: "#1D4ED8",
  red: "#B91C1C",
};

export const FadeScene: React.FC<{
  duration: number;
  children: ReactNode;
}> = ({ duration, children }) => {
  const frame = useCurrentFrame();
  const opacity = interpolate(
    frame,
    [0, 20, duration - 20, duration],
    [0, 1, 1, 0],
    { extrapolateLeft: "clamp", extrapolateRight: "clamp" },
  );
  const translateY = interpolate(frame, [0, 22], [28, 0], {
    extrapolateLeft: "clamp",
    extrapolateRight: "clamp",
  });

  return (
    <AbsoluteFill style={{ opacity, transform: `translateY(${translateY}px)` }}>
      {children}
    </AbsoluteFill>
  );
};

export const Backdrop: React.FC<{ accent?: string }> = ({
  accent = COLORS.green,
}) => (
  <AbsoluteFill
    style={{
      background:
        "radial-gradient(ellipse at 82% 18%, #F6F9FC 0%, #FFFFFF 52%, #F8FAFC 100%)",
      overflow: "hidden",
    }}
  >
    <div
      style={{
        position: "absolute",
        width: 520,
        height: 520,
        borderRadius: "50%",
        top: -350,
        right: -180,
        background: accent,
        opacity: 0.07,
        filter: "blur(95px)",
      }}
    />
    <div
      style={{
        position: "absolute",
        width: 440,
        height: 440,
        borderRadius: "50%",
        bottom: -340,
        left: -180,
        background: COLORS.yellow,
        opacity: 0.08,
        filter: "blur(100px)",
      }}
    />
    <svg
      width="100%"
      height="100%"
      viewBox="0 0 1080 1080"
      preserveAspectRatio="none"
      style={{ position: "absolute", inset: 0, opacity: 0.32 }}
      aria-hidden="true"
    >
      <defs>
        <pattern id="grid" width="56" height="56" patternUnits="userSpaceOnUse">
          <path
            d="M56 0H0V56"
            fill="none"
            stroke="#CBD5E1"
            strokeOpacity=".24"
            strokeWidth="1"
          />
        </pattern>
      </defs>
      <rect width="100%" height="100%" fill="url(#grid)" />
    </svg>
  </AbsoluteFill>
);

export const BrandMark: React.FC<{ size?: number }> = ({ size = 58 }) => (
  <Img
    src={staticFile("gastrak-fuel-logo.png")}
    alt="GasTrak Mati fuel nozzle logo"
    style={{ width: size, height: size, objectFit: "contain", display: "block" }}
  />
);

export const Eyebrow: React.FC<{ children: ReactNode; accent?: string }> = ({
  children,
  accent = COLORS.green,
}) => (
  <div
    style={{
      display: "inline-flex",
      alignItems: "center",
      gap: 12,
      color: accent === COLORS.yellow ? "#8A6800" : accent,
      fontSize: 20,
      fontWeight: 800,
      letterSpacing: 2,
      textTransform: "uppercase",
    }}
  >
    <span
      style={{
        width: 9,
        height: 9,
        borderRadius: 20,
        background: accent,
        boxShadow: `0 0 0 5px ${accent}22`,
      }}
    />
    {children}
  </div>
);

export const CaptionBar: React.FC<{ children: ReactNode }> = ({ children }) => (
  <div
    style={{
      position: "absolute",
      bottom: 42,
      left: 64,
      right: 64,
      minHeight: 76,
      padding: "18px 26px",
      borderRadius: 20,
      border: `1px solid ${COLORS.border}`,
      background: "rgba(255,255,255,.97)",
      color: COLORS.ink,
      fontSize: 26,
      lineHeight: 1.35,
      fontWeight: 700,
      textAlign: "center",
      boxShadow: "0 12px 34px rgba(16,26,48,.10)",
    }}
  >
    {children}
  </div>
);

export const GlassCard: React.FC<{
  children: ReactNode;
  style?: CSSProperties;
}> = ({ children, style }) => (
  <div
    style={{
      border: `1px solid ${COLORS.border}`,
      background: COLORS.white,
      borderRadius: 24,
      boxShadow: "0 18px 48px rgba(16,26,48,.12)",
      ...style,
    }}
  >
    {children}
  </div>
);

export const PhoneFrame: React.FC<{
  children: ReactNode;
  style?: CSSProperties;
}> = ({ children, style }) => (
  <div
    style={{
      width: 430,
      padding: 14,
      borderRadius: 48,
      border: `2px solid ${COLORS.border}`,
      background: COLORS.white,
      boxShadow: "0 24px 70px rgba(16,26,48,.16)",
      ...style,
    }}
  >
    <div
      style={{
        overflow: "hidden",
        minHeight: 660,
        borderRadius: 36,
        background: COLORS.surface,
        position: "relative",
      }}
    >
      {children}
    </div>
  </div>
);

export const AnimatedIn: React.FC<{
  children: ReactNode;
  delay?: number;
  style?: CSSProperties;
}> = ({ children, delay = 0, style }) => {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const progress = spring({
    frame: Math.max(0, frame - delay),
    fps,
    config: { damping: 18, stiffness: 100, mass: 0.8 },
  });
  const y = interpolate(progress, [0, 1], [34, 0]);

  return (
    <div style={{ opacity: progress, transform: `translateY(${y}px)`, ...style }}>
      {children}
    </div>
  );
};
