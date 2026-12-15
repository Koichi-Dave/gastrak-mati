import type { CSSProperties, ReactNode } from "react";
import {
  AbsoluteFill,
  Img,
  Sequence,
  interpolate,
  spring,
  staticFile,
  useCurrentFrame,
  useVideoConfig,
} from "remotion";
import { BrandMark, COLORS } from "../components/Visuals";

const PUBLIC_SCREEN = "screenshots/Screenshot 2026-12-14 114833.png";
const MAP_SCREEN = "screenshots/Screenshot 2026-12-14 115003.png";
const FORECAST_SCREEN = "screenshots/Screenshot 2026-12-14 123555.png";
const FEATURE_SCENE_OFFSETS = [0, 77, 154, 231] as const;
const FEATURE_SCENE_DURATIONS = [77, 77, 77, 229] as const;

const LandscapeBackdrop: React.FC<{ warm?: boolean }> = ({ warm = false }) => {
  const frame = useCurrentFrame();
  const dashOffset = interpolate(frame, [0, 1437], [0, -700]);

  return (
    <AbsoluteFill
      style={{
        overflow: "hidden",
        background: warm
          ? "linear-gradient(118deg, #FFFFFF 0%, #FFFEF8 58%, #F8FAFC 100%)"
          : "linear-gradient(118deg, #FFFFFF 0%, #F8FAFC 54%, #FFFDF3 100%)",
      }}
    >
      <div
        style={{
          position: "absolute",
          width: 850,
          height: 850,
          borderRadius: "50%",
          right: -470,
          top: -465,
          background: COLORS.yellow,
          opacity: 0.12,
          filter: "blur(100px)",
        }}
      />
      <div
        style={{
          position: "absolute",
          width: 700,
          height: 700,
          borderRadius: "50%",
          left: -420,
          bottom: -450,
          background: COLORS.green,
          opacity: 0.07,
          filter: "blur(110px)",
        }}
      />
      <svg
        width="100%"
        height="100%"
        viewBox="0 0 1920 1080"
        preserveAspectRatio="none"
        style={{ position: "absolute", inset: 0, opacity: 0.42 }}
        aria-hidden="true"
      >
        <defs>
          <pattern id="landscape-grid" width="72" height="72" patternUnits="userSpaceOnUse">
            <path
              d="M72 0H0V72"
              fill="none"
              stroke="#CBD5E1"
              strokeOpacity=".36"
              strokeWidth="1"
            />
          </pattern>
        </defs>
        <rect width="100%" height="100%" fill="url(#landscape-grid)" />
        <path
          d="M-50 790C270 730 325 930 620 820s350-300 675-227 383 225 700 67"
          fill="none"
          stroke={COLORS.yellow}
          strokeWidth="3"
          strokeDasharray="9 18"
          strokeDashoffset={dashOffset}
          opacity=".8"
        />
      </svg>
    </AbsoluteFill>
  );
};

const BrandLockup: React.FC<{
  logoSize?: number;
  fontSize?: number;
  showLogo?: boolean;
}> = ({ logoSize = 58, fontSize = 40, showLogo = true }) => (
  <div style={{ display: "inline-flex", alignItems: "center", gap: 16 }}>
    {showLogo && <BrandMark size={logoSize} />}
    <div style={{ display: "inline-flex", alignItems: "center", gap: 10, fontSize, fontWeight: 800, letterSpacing: -1.5 }}>
      <span style={{ color: COLORS.ink }}>GasTrak</span>
      <span
        style={{
          color: COLORS.yellow,
          background: COLORS.ink,
          borderRadius: Math.max(5, fontSize * 0.12),
          padding: `0 ${Math.max(7, fontSize * 0.18)}px ${Math.max(2, fontSize * 0.07)}px`,
        }}
      >
        Mati
      </span>
    </div>
  </div>
);

const ScreenWindow: React.FC<{
  label: string;
  width: number;
  imageHeight: number;
  src?: string;
  alt?: string;
  children?: ReactNode;
  style?: CSSProperties;
}> = ({ label, width, imageHeight, src, alt = label, children, style }) => (
  <div
    style={{
      width,
      overflow: "hidden",
      borderRadius: 22,
      border: "1px solid rgba(16,26,48,.15)",
      background: COLORS.white,
      boxShadow: "0 30px 90px rgba(16,26,48,.19), 0 4px 14px rgba(16,26,48,.08)",
      ...style,
    }}
  >
    <div
      style={{
        height: 40,
        display: "flex",
        alignItems: "center",
        gap: 8,
        padding: "0 15px",
        borderBottom: `1px solid ${COLORS.border}`,
        background: "#FFFFFF",
      }}
    >
      {["#FF6B6B", "#F5C928", "#168B67"].map((color) => (
        <span
          key={color}
          style={{ width: 9, height: 9, borderRadius: "50%", background: color }}
        />
      ))}
      <span
        style={{
          marginLeft: 10,
          color: COLORS.muted,
          fontSize: 13,
          fontWeight: 700,
          letterSpacing: 0.2,
        }}
      >
        {label}
      </span>
    </div>
    <div style={{ width: "100%", height: imageHeight, overflow: "hidden", background: COLORS.surface }}>
      {src ? (
        <Img
          src={staticFile(src)}
          alt={alt}
          style={{ width: "100%", height: "100%", objectFit: "cover", objectPosition: "center" }}
        />
      ) : (
        children
      )}
    </div>
  </div>
);

const MotionPanel: React.FC<{
  children: ReactNode;
  delay?: number;
  fromX?: number;
  fromY?: number;
  rotateY?: number;
  rotateZ?: number;
  style?: CSSProperties;
}> = ({
  children,
  delay = 0,
  fromX = 100,
  fromY = 24,
  rotateY = -8,
  rotateZ = 0,
  style,
}) => {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const progress = spring({
    frame: frame - delay,
    fps,
    config: { damping: 17, stiffness: 92, mass: 0.8 },
  });
  const x = interpolate(progress, [0, 1], [fromX, 0]);
  const y = interpolate(progress, [0, 1], [fromY, 0]);
  const yaw = interpolate(progress, [0, 1], [rotateY, 0]);
  const roll = interpolate(progress, [0, 1], [rotateZ, 0]);
  const scale = interpolate(progress, [0, 1], [0.94, 1]);

  return (
    <div
      style={{
        opacity: progress,
        transform: `perspective(1900px) translate3d(${x}px, ${y}px, 0) rotateY(${yaw}deg) rotateZ(${roll}deg) scale(${scale})`,
        transformOrigin: "center center",
        ...style,
      }}
    >
      {children}
    </div>
  );
};

const AccentLine: React.FC<{ width?: number }> = ({ width = 112 }) => {
  const frame = useCurrentFrame();
  const scale = interpolate(frame, [0, 24], [0.15, 1], {
    extrapolateLeft: "clamp",
    extrapolateRight: "clamp",
  });

  return (
    <div
      style={{
        width,
        height: 6,
        borderRadius: 10,
        background: `linear-gradient(90deg, ${COLORS.yellow}, ${COLORS.green})`,
        transform: `scaleX(${scale})`,
        transformOrigin: "left",
      }}
    />
  );
};

const ShowreelIntro: React.FC = () => (
  <AbsoluteFill>
    <LandscapeBackdrop />
    <div style={{ position: "absolute", left: 92, top: 62 }}>
      <BrandLockup logoSize={54} fontSize={34} />
    </div>
    <div style={{ position: "absolute", left: 98, top: 257, width: 570 }}>
      <MotionPanel fromX={-72} rotateY={5} delay={2}>
        <div
          style={{
            color: COLORS.green,
            fontSize: 18,
            fontWeight: 800,
            letterSpacing: 3,
            textTransform: "uppercase",
          }}
        >
          Mati City · Fuel price board
        </div>
        <h1
          style={{
            color: COLORS.ink,
            fontSize: 91,
            lineHeight: 0.99,
            letterSpacing: -5,
            margin: "25px 0 24px",
            fontWeight: 800,
          }}
        >
          Know the price.
          <br />
          Plan the stop.
        </h1>
        <AccentLine width={148} />
        <p
          style={{
            color: COLORS.muted,
            fontSize: 28,
            lineHeight: 1.45,
            maxWidth: 520,
            marginTop: 24,
          }}
        >
          A clearer view of fuel prices and stations across Mati.
        </p>
      </MotionPanel>
    </div>
    <MotionPanel
      delay={7}
      fromX={170}
      fromY={70}
      rotateY={-13}
      rotateZ={1}
      style={{ position: "absolute", left: 705, top: 178 }}
    >
      <ScreenWindow
        label="PUBLIC MOTORIST PORTAL · FUEL PRICE BOARD"
        src={PUBLIC_SCREEN}
        alt="Actual GasTrak Mati public fuel price board and station search"
        width={1125}
        imageHeight={572}
      />
    </MotionPanel>
    <div
      style={{
        position: "absolute",
        left: 735,
        top: 826,
        display: "flex",
        alignItems: "center",
        gap: 12,
        padding: "13px 20px",
        border: "1px solid #E3E8EF",
        borderRadius: 30,
        background: "#FFFFFF",
        color: COLORS.ink,
        fontSize: 17,
        fontWeight: 800,
        boxShadow: "0 12px 30px rgba(16,26,48,.1)",
      }}
    >
      <span style={{ width: 10, height: 10, borderRadius: "50%", background: COLORS.green }} />
      35 stations shown · compare by fuel grade
    </div>
    <div
      style={{
        position: "absolute",
        right: 90,
        bottom: 76,
        color: COLORS.muted,
        fontSize: 15,
        fontWeight: 800,
        letterSpacing: 2,
      }}
    >
      DAVAO ORIENTAL
    </div>
  </AbsoluteFill>
);

const BrandReveal: React.FC = () => {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const reveal = spring({
    frame: frame - 5,
    fps,
    config: { damping: 13, stiffness: 82, mass: 0.75 },
  });
  const ringScale = interpolate(reveal, [0, 1], [0.52, 1]);
  const ringRotation = interpolate(frame, [0, 230], [0, 38]);
  const photoOpacity = interpolate(reveal, [0, 1], [0.06, 0.16]);

  return (
    <AbsoluteFill>
      <LandscapeBackdrop warm />
      <Img
        src={staticFile(PUBLIC_SCREEN)}
        alt=""
        style={{
          position: "absolute",
          right: -120,
          top: 70,
          width: 1280,
          height: 690,
          objectFit: "cover",
          opacity: photoOpacity,
          filter: "blur(2px)",
          borderRadius: 34,
        }}
      />
      <div
        style={{
          position: "absolute",
          left: "50%",
          top: "48%",
          width: 680,
          height: 680,
          borderRadius: "50%",
          border: `2px solid ${COLORS.yellow}`,
          transform: `translate(-50%, -50%) scale(${ringScale}) rotate(${ringRotation}deg)`,
          opacity: 0.55,
        }}
      />
      <svg
        width="760"
        height="760"
        viewBox="0 0 760 760"
        style={{
          position: "absolute",
          left: "50%",
          top: "48%",
          transform: `translate(-50%, -50%) rotate(${-ringRotation * 0.65}deg)`,
        }}
        aria-hidden="true"
      >
        <circle
          cx="380"
          cy="380"
          r="350"
          fill="none"
          stroke={COLORS.green}
          strokeWidth="2"
          strokeDasharray="5 17"
          opacity=".6"
        />
      </svg>
      <div
        style={{
          position: "absolute",
          left: "50%",
          top: "47%",
          transform: `translate(-50%, -50%) scale(${interpolate(reveal, [0, 1], [0.82, 1])})`,
          textAlign: "center",
        }}
      >
        <div
          style={{
            display: "inline-flex",
            alignItems: "center",
            gap: 12,
            border: "1px solid #F3E2A2",
            borderRadius: 24,
            background: "#FFFDF3",
            color: "#8A6800",
            padding: "11px 20px",
            fontSize: 17,
            fontWeight: 800,
            letterSpacing: 2,
            textTransform: "uppercase",
          }}
        >
          <span style={{ width: 9, height: 9, borderRadius: "50%", background: COLORS.yellow }} />
          Now live in Mati City
        </div>
        <div style={{ display: "flex", justifyContent: "center", margin: "30px 0 22px" }}>
          <BrandMark size={144} />
        </div>
        <BrandLockup logoSize={1} fontSize={112} showLogo={false} />
        <p
          style={{
            color: COLORS.muted,
            fontSize: 31,
            fontWeight: 600,
            marginTop: 24,
          }}
        >
          Local fuel prices. One connected city.
        </p>
      </div>
      <div style={{ position: "absolute", left: 95, top: 85, opacity: 0.88 }}>
        <BrandLockup logoSize={44} fontSize={28} />
      </div>
      <div
        style={{
          position: "absolute",
          right: 96,
          bottom: 78,
          color: COLORS.muted,
          fontSize: 16,
          fontWeight: 800,
          letterSpacing: 2,
        }}
      >
        GAS · TRAK · MATI
      </div>
    </AbsoluteFill>
  );
};

const FEATURES = [
  {
    title: "Local prices.\nOne clear board.",
    description: "Compare fuel grades and station listings in one place.",
    kicker: "01 · FUEL PRICE BOARD",
    label: "ACTUAL PUBLIC MOTORIST PORTAL",
    src: PUBLIC_SCREEN,
    alt: "GasTrak Mati public board showing station price benchmarks and filters",
    cue: "Fuel prices by grade",
  },
  {
    title: "Find the station\nnear you.",
    description: "Explore Mati with the Leaflet map and live Near Me lookup.",
    kicker: "02 · LEAFLET MAP + NEAR ME",
    label: "ACTUAL MATI CITY STATION MAP",
    src: MAP_SCREEN,
    alt: "Actual GasTrak Mati Leaflet map with station pins and Near Me live location",
    cue: "Station pins · location · directions",
  },
  {
    title: "See the trend.\nPlan ahead.",
    description: "Review historical movement and 7- or 14-day forecast horizons.",
    kicker: "03 · PRICE TRENDS + FORECASTS",
    label: "ACTUAL BPLO FORECASTING PORTAL",
    src: FORECAST_SCREEN,
    alt: "Actual BPLO forecasting dashboard with fuel horizon controls and forecast chart",
    cue: "7-day and 14-day horizons",
  },
  {
    title: "Report a mismatch.\nSupport a review.",
    description: "Send pump observations and optional photo proof for BPLO verification.",
    kicker: "04 · DISCREPANCY REPORTING",
    label: "MOTORIST REPORT FORM · ACTUAL APP FIELDS",
    cue: "Station · fuel grade · observed pump price",
  },
] as const;

const ReportFormVisual: React.FC = () => {
  const frame = useCurrentFrame();
  const glow = interpolate(Math.sin(frame / 10), [-1, 1], [0.04, 0.14]);

  const field = (label: string, value: string, style?: CSSProperties) => (
    <div style={{ ...style }}>
      <div style={{ color: COLORS.muted, fontSize: 13, fontWeight: 800, marginBottom: 6 }}>
        {label}
      </div>
      <div
        style={{
          minHeight: 40,
          display: "flex",
          alignItems: "center",
          padding: "8px 12px",
          border: `1px solid ${COLORS.border}`,
          borderRadius: 9,
          background: "#FFFFFF",
          color: COLORS.navy,
          fontSize: 15,
        }}
      >
        {value}
      </div>
    </div>
  );

  return (
    <div style={{ height: "100%", padding: "20px 28px", background: "#FFFFFF" }}>
      <div style={{ display: "flex", alignItems: "center", justifyContent: "space-between" }}>
        <div>
          <div style={{ color: COLORS.ink, fontSize: 22, fontWeight: 800 }}>
            Report a Pump Price Discrepancy
          </div>
          <div style={{ color: COLORS.muted, fontSize: 13, marginTop: 4 }}>
            Submit a report for BPLO verification
          </div>
        </div>
        <span
          style={{
            color: COLORS.green,
            background: "#E8F5F0",
            borderRadius: 20,
            padding: "8px 13px",
            fontSize: 12,
            fontWeight: 800,
          }}
        >
          MOTORIST PORTAL
        </span>
      </div>
      <div style={{ display: "grid", gridTemplateColumns: "1fr 1fr", gap: "14px 18px", marginTop: 18 }}>
        {field("GASOLINE STATION *", "Damke Gasoline Station · Brgy. Central")}
        {field("FUEL GRADE *", "Unleaded (RON 91)")}
      </div>
      <div
        style={{
          display: "flex",
          alignItems: "center",
          justifyContent: "space-between",
          border: "1px solid #B7DFC2",
          borderRadius: 10,
          background: `rgba(232,245,240,${0.72 + glow})`,
          padding: "11px 16px",
          marginTop: 14,
        }}
      >
        <span style={{ color: COLORS.green, fontSize: 14, fontWeight: 700 }}>
          Current Posted Online Price
        </span>
        <strong style={{ color: COLORS.ink, fontSize: 22 }}>₱60.37/L</strong>
      </div>
      <div style={{ display: "grid", gridTemplateColumns: "1fr 1fr", gap: 18, marginTop: 13 }}>
        {field("OBSERVED PUMP PRICE (₱ PER LITER) *", "₱60.50")}
        {field("PHOTO PROOF · OPTIONAL", "▧  Choose File  ·  No file chosen")}
      </div>
      {field(
        "OBSERVATION DETAILS *",
        "Describe the pump, date/time observed, and posted signage…",
        { marginTop: 13 },
      )}
      <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", marginTop: 15 }}>
        <span style={{ color: COLORS.muted, fontSize: 12 }}>
          JPG, PNG, or WebP · photo evidence optional
        </span>
        <div style={{ display: "flex", gap: 10 }}>
          <span style={{ color: COLORS.navy, fontSize: 14, fontWeight: 700, padding: "11px 16px" }}>
            View My Reports
          </span>
          <span
            style={{
              color: "#FFFFFF",
              background: COLORS.ink,
              borderRadius: 9,
              padding: "11px 18px",
              fontSize: 14,
              fontWeight: 800,
            }}
          >
            Submit Discrepancy Report
          </span>
        </div>
      </div>
    </div>
  );
};

const FeatureSlide: React.FC<{ index: number }> = ({ index }) => {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const feature = FEATURES[index];
  const enter = spring({
    frame: frame - 2,
    fps,
    config: { damping: 16, stiffness: 95, mass: 0.8 },
  });
  const lineWidth = interpolate(frame, [8, 34], [0, 250], {
    extrapolateLeft: "clamp",
    extrapolateRight: "clamp",
  });

  return (
    <AbsoluteFill>
      <LandscapeBackdrop />
      <div style={{ position: "absolute", left: 92, top: 54 }}>
        <BrandLockup logoSize={44} fontSize={27} />
      </div>
      <div
        style={{
          position: "absolute",
          right: 100,
          top: 75,
          color: COLORS.muted,
          fontSize: 16,
          fontWeight: 800,
          letterSpacing: 2,
        }}
      >
        PRODUCT SHOWCASE · {String(index + 1).padStart(2, "0")} / 04
      </div>
      <div
        style={{
          position: "absolute",
          left: 100,
          top: 300,
          width: 500,
          opacity: enter,
          transform: `translateY(${interpolate(enter, [0, 1], [32, 0])}px)`,
        }}
      >
        <div
          style={{
            color: COLORS.green,
            fontSize: 16,
            fontWeight: 800,
            letterSpacing: 2.4,
          }}
        >
          {feature.kicker}
        </div>
        <h2
          style={{
            color: COLORS.ink,
            fontSize: 68,
            lineHeight: 1.02,
            letterSpacing: -3.2,
            whiteSpace: "pre-line",
            margin: "21px 0 22px",
            fontWeight: 800,
          }}
        >
          {feature.title}
        </h2>
        <div
          style={{
            width: lineWidth,
            height: 6,
            borderRadius: 8,
            background: `linear-gradient(90deg, ${COLORS.yellow}, ${COLORS.green})`,
          }}
        />
        <p
          style={{
            color: COLORS.muted,
            fontSize: 25,
            lineHeight: 1.45,
            maxWidth: 460,
            marginTop: 22,
          }}
        >
          {feature.description}
        </p>
      </div>
      <MotionPanel
        delay={index === 3 ? 0 : 5}
        fromX={145}
        fromY={56}
        rotateY={-11}
        rotateZ={0.7}
        style={{ position: "absolute", left: 650, top: 184 }}
      >
        <ScreenWindow
          label={feature.label}
          src={"src" in feature ? feature.src : undefined}
          alt={"alt" in feature ? feature.alt : undefined}
          width={1160}
          imageHeight={578}
        >
          {feature.kicker.startsWith("04") ? <ReportFormVisual /> : undefined}
        </ScreenWindow>
      </MotionPanel>
      <div
        style={{
          position: "absolute",
          left: 655,
          top: 828,
          color: COLORS.navy,
          fontSize: 16,
          fontWeight: 800,
          letterSpacing: 0.5,
        }}
      >
        {feature.cue}
      </div>
      {index === 2 && (
        <div
          style={{
            position: "absolute",
            right: 130,
            top: 824,
            display: "flex",
            alignItems: "center",
            gap: 10,
            color: COLORS.muted,
            fontSize: 14,
            fontWeight: 800,
          }}
        >
          <span style={{ color: COLORS.ink, background: "#FFF8DC", borderRadius: 20, padding: "8px 13px" }}>
            7 DAYS
          </span>
          <span style={{ color: COLORS.ink, background: "#FFF8DC", borderRadius: 20, padding: "8px 13px" }}>
            14 DAYS
          </span>
          FORECAST HORIZONS
        </div>
      )}
      <div
        style={{
          position: "absolute",
          left: 100,
          bottom: 59,
          color: COLORS.muted,
          fontSize: 13,
          fontWeight: 800,
          letterSpacing: 2,
        }}
      >
        MATI CITY · FUEL PRICE TRANSPARENCY
      </div>
    </AbsoluteFill>
  );
};

const StationManagerVisual: React.FC = () => (
  <div style={{ width: "100%", height: "100%", background: "#F8FAFC", padding: 18 }}>
    <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center" }}>
      <div>
        <div style={{ color: COLORS.ink, fontSize: 16, fontWeight: 800 }}>
          Station Overview
        </div>
        <div style={{ color: COLORS.muted, fontSize: 11, marginTop: 4 }}>
          Damke Gasoline Station · Brgy. Central
        </div>
      </div>
      <div style={{ display: "flex", gap: 6 }}>
        {["OPEN", "AVAILABLE"].map((badge) => (
          <span
            key={badge}
            style={{
              color: COLORS.green,
              background: "#E8F5F0",
              border: "1px solid #B7DFC2",
              borderRadius: 16,
              padding: "5px 8px",
              fontSize: 9,
              fontWeight: 800,
            }}
          >
            {badge}
          </span>
        ))}
      </div>
    </div>
    <div
      style={{
        display: "flex",
        justifyContent: "space-between",
        alignItems: "center",
        marginTop: 14,
        padding: "10px 12px",
        borderRadius: 9,
        background: "#FFFFFF",
        border: `1px solid ${COLORS.border}`,
      }}
    >
      <div>
        <div style={{ color: COLORS.muted, fontSize: 9, fontWeight: 800 }}>LAST PRICE UPDATE</div>
        <div style={{ color: COLORS.ink, fontSize: 12, fontWeight: 700, marginTop: 4 }}>
          Current station listings
        </div>
      </div>
      <span style={{ color: COLORS.green, fontSize: 9, fontWeight: 800 }}>STATUS · UP TO DATE</span>
    </div>
    <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", margin: "13px 1px 8px" }}>
      <span style={{ color: COLORS.ink, fontSize: 14, fontWeight: 800 }}>Current Fuel Prices</span>
      <span style={{ color: COLORS.blue, fontSize: 10, fontWeight: 800 }}>Manage Fuel Types →</span>
    </div>
    {[
      ["Unleaded (RON 91)", "₱60.37/L"],
      ["Premium (RON 95)", "₱62.97/L"],
      ["Diesel", "₱57.27/L"],
    ].map(([fuel, price]) => (
      <div
        key={fuel}
        style={{
          display: "flex",
          justifyContent: "space-between",
          alignItems: "center",
          padding: "8px 11px",
          marginTop: 5,
          border: `1px solid ${COLORS.border}`,
          borderRadius: 8,
          background: "#FFFFFF",
        }}
      >
        <span style={{ color: COLORS.navy, fontSize: 11, fontWeight: 700 }}>{fuel}</span>
        <span style={{ color: COLORS.ink, fontSize: 13, fontWeight: 800 }}>{price}</span>
      </div>
    ))}
    <div style={{ display: "flex", justifyContent: "flex-end", marginTop: 9 }}>
      <span
        style={{
          color: "#FFFFFF",
          background: COLORS.ink,
          borderRadius: 7,
          padding: "8px 13px",
          fontSize: 10,
          fontWeight: 800,
        }}
      >
        Update Price
      </span>
    </div>
  </div>
);

const PortalCard: React.FC<{
  title: string;
  label: string;
  detail: string;
  accent: string;
  delay: number;
  children: ReactNode;
}> = ({ title, label, detail, accent, delay, children }) => {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const progress = spring({
    frame: frame - delay,
    fps,
    config: { damping: 16, stiffness: 92, mass: 0.8 },
  });
  const y = interpolate(progress, [0, 1], [70, 0]);

  return (
    <div
      style={{
        width: 560,
        height: 584,
        padding: 18,
        border: `1px solid ${COLORS.border}`,
        borderTop: `5px solid ${accent}`,
        borderRadius: 22,
        background: "#FFFFFF",
        boxShadow: "0 24px 60px rgba(16,26,48,.12)",
        opacity: progress,
        transform: `translateY(${y}px) scale(${interpolate(progress, [0, 1], [0.97, 1])})`,
      }}
    >
      {children}
      <div
        style={{
          display: "inline-flex",
          alignItems: "center",
          gap: 8,
          marginTop: 18,
          color: accent,
          fontSize: 13,
          fontWeight: 800,
          letterSpacing: 1.8,
        }}
      >
        <span style={{ width: 7, height: 7, borderRadius: "50%", background: accent }} />
        {label}
      </div>
      <h3 style={{ color: COLORS.ink, fontSize: 29, margin: "9px 0 7px", fontWeight: 800 }}>
        {title}
      </h3>
      <p style={{ color: COLORS.muted, fontSize: 16, lineHeight: 1.4, margin: 0 }}>
        {detail}
      </p>
    </div>
  );
};

const PortalsShowcase: React.FC = () => {
  const frame = useCurrentFrame();
  const underline = interpolate(frame, [10, 40], [0, 470], {
    extrapolateLeft: "clamp",
    extrapolateRight: "clamp",
  });

  return (
    <AbsoluteFill>
      <LandscapeBackdrop warm />
      <div style={{ position: "absolute", left: 90, top: 52 }}>
        <BrandLockup logoSize={44} fontSize={27} />
      </div>
      <div style={{ position: "absolute", left: 93, top: 137, color: COLORS.green, fontSize: 16, fontWeight: 800, letterSpacing: 2.8 }}>
        ONE CITY · THREE CONNECTED PORTALS
      </div>
      <h2
        style={{
          position: "absolute",
          left: 90,
          top: 163,
          color: COLORS.ink,
          fontSize: 61,
          letterSpacing: -3,
          margin: 0,
          fontWeight: 800,
        }}
      >
        Built for the whole community.
      </h2>
      <div
        style={{
          position: "absolute",
          left: 92,
          top: 245,
          width: underline,
          height: 5,
          borderRadius: 8,
          background: `linear-gradient(90deg, ${COLORS.yellow}, ${COLORS.green})`,
        }}
      />
      <div
        style={{
          position: "absolute",
          left: 80,
          top: 300,
          display: "flex",
          gap: 40,
        }}
      >
        <PortalCard
          title="Motorists"
          label="PUBLIC MOTORIST PORTAL"
          detail="Compare local prices, find nearby stations, and report a discrepancy."
          accent={COLORS.green}
          delay={3}
        >
          <ScreenWindow
            label="FUEL PRICE BOARD"
            src={PUBLIC_SCREEN}
            alt="Actual GasTrak Mati motorist price board"
            width={522}
            imageHeight={264}
            style={{ borderRadius: 13, boxShadow: "0 8px 20px rgba(16,26,48,.08)" }}
          />
        </PortalCard>
        <PortalCard
          title="Station Managers"
          label="STATION MANAGER PORTAL"
          detail="Maintain station details and submit current fuel price updates."
          accent="#B07900"
          delay={11}
        >
          <ScreenWindow
            label="STATION DASHBOARD"
            width={522}
            imageHeight={264}
            style={{ borderRadius: 13, boxShadow: "0 8px 20px rgba(16,26,48,.08)" }}
          >
            <StationManagerVisual />
          </ScreenWindow>
        </PortalCard>
        <PortalCard
          title="City BPLO"
          label="BPLO REGULATORY PORTAL"
          detail="Monitor discrepancies, analytics, and 7- or 14-day forecasts."
          accent={COLORS.ink}
          delay={19}
        >
          <ScreenWindow
            label="PRICE FORECASTING"
            src={FORECAST_SCREEN}
            alt="Actual GasTrak Mati City BPLO forecast dashboard"
            width={522}
            imageHeight={264}
            style={{ borderRadius: 13, boxShadow: "0 8px 20px rgba(16,26,48,.08)" }}
          />
        </PortalCard>
      </div>
      <div
        style={{
          position: "absolute",
          right: 95,
          bottom: 58,
          color: COLORS.muted,
          fontSize: 14,
          fontWeight: 800,
          letterSpacing: 1.8,
        }}
      >
        ONE CITY. SHARED FUEL PRICE VISIBILITY.
      </div>
    </AbsoluteFill>
  );
};

const ShowreelCallToAction: React.FC = () => {
  const frame = useCurrentFrame();
  const shine = interpolate(Math.sin(frame / 12), [-1, 1], [0.08, 0.2]);

  return (
    <AbsoluteFill>
      <LandscapeBackdrop warm />
      <div
        style={{
          position: "absolute",
          right: -220,
          top: 40,
          width: 1050,
          height: 1050,
          borderRadius: "50%",
          border: `2px solid rgba(245,201,40,${0.3 + shine})`,
          transform: `scale(${1 + Math.sin(frame / 22) * 0.025})`,
        }}
      />
      <MotionPanel
        delay={3}
        fromX={180}
        rotateY={-12}
        rotateZ={1}
        style={{ position: "absolute", left: 760, top: 140 }}
      >
        <ScreenWindow
          label="GASTRAK MATI · PUBLIC PRICE BOARD"
          src={PUBLIC_SCREEN}
          alt="Actual GasTrak Mati public fuel price board"
          width={1040}
          imageHeight={530}
        />
      </MotionPanel>
      <MotionPanel
        delay={13}
        fromX={210}
        fromY={100}
        rotateY={-5}
        rotateZ={-2}
        style={{ position: "absolute", left: 1195, top: 568 }}
      >
        <ScreenWindow
          label="LEAFLET · NEAR ME"
          src={MAP_SCREEN}
          alt="Actual Mati City station map with Near Me"
          width={590}
          imageHeight={302}
          style={{ borderRadius: 18 }}
        />
      </MotionPanel>
      <div style={{ position: "absolute", left: 105, top: 105 }}>
        <BrandLockup logoSize={64} fontSize={39} />
      </div>
      <div style={{ position: "absolute", left: 112, top: 312, width: 620 }}>
        <div style={{ color: COLORS.green, fontSize: 16, fontWeight: 800, letterSpacing: 3 }}>
          GAS TRAK MATI · MATI CITY
        </div>
        <h2
          style={{
            color: COLORS.ink,
            fontSize: 88,
            lineHeight: 0.98,
            letterSpacing: -5,
            margin: "23px 0 20px",
            fontWeight: 800,
          }}
        >
          Fuel clarity.
          <br />
          Built for Mati.
        </h2>
        <AccentLine width={184} />
        <p style={{ color: COLORS.muted, fontSize: 25, lineHeight: 1.4, maxWidth: 520, marginTop: 22 }}>
          Check prices. Find your station. Share what you see.
        </p>
        <div
          style={{
            display: "inline-flex",
            alignItems: "center",
            gap: 13,
            marginTop: 14,
            padding: "17px 22px",
            border: "1px solid #D7DEE8",
            borderRadius: 14,
            background: "#FFFFFF",
            color: COLORS.ink,
            fontSize: 21,
            fontWeight: 800,
            boxShadow: "0 12px 32px rgba(16,26,48,.1)",
          }}
        >
          <span style={{ color: COLORS.green }}>✓</span>
          Built for motorists in Mati City
        </div>
      </div>
      <div
        style={{
          position: "absolute",
          left: 113,
          bottom: 56,
          color: COLORS.muted,
          fontSize: 14,
          fontWeight: 800,
          letterSpacing: 2,
        }}
      >
        NOW LIVE · SHARE WITH MATI CITY
      </div>
    </AbsoluteFill>
  );
};

export const LandscapeShowreelScenes: React.FC = () => (
  <>
    <Sequence from={0} durationInFrames={259}>
      <ShowreelIntro />
    </Sequence>
    <Sequence from={259} durationInFrames={230}>
      <BrandReveal />
    </Sequence>
    <Sequence from={489} durationInFrames={460}>
      <AbsoluteFill>
        {[0, 1, 2, 3].map((index) => (
          <Sequence
            key={FEATURES[index].kicker}
            from={FEATURE_SCENE_OFFSETS[index]}
            durationInFrames={FEATURE_SCENE_DURATIONS[index]}
            premountFor={8}
          >
            <FeatureSlide index={index} />
          </Sequence>
        ))}
      </AbsoluteFill>
    </Sequence>
    <Sequence from={949} durationInFrames={221}>
      <PortalsShowcase />
    </Sequence>
    <Sequence from={1170} durationInFrames={267}>
      <ShowreelCallToAction />
    </Sequence>
  </>
);
