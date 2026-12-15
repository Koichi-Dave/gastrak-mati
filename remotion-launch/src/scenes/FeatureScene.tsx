import {
  AbsoluteFill,
  Img,
  Sequence,
  interpolate,
  staticFile,
  useCurrentFrame,
} from "remotion";
import {
  AnimatedIn,
  Backdrop,
  CaptionBar,
  COLORS,
  Eyebrow,
  FadeScene,
  GlassCard,
} from "../components/Visuals";

const FEATURES = [
  {
    eyebrow: "01 · Live fuel prices",
    title: "Compare current rates.",
    description: "See fuel grades, station updates, and price changes at a glance.",
    caption: "Current fuel prices across Mati City, in one clear view.",
    visual: "prices",
  },
  {
    eyebrow: "02 · Map & Near Me",
    title: "Find a nearby station.",
    description: "Use the map and Near Me lookup to see stations around you.",
    caption: "Find stations nearby with the map and Near Me.",
    visual: "map",
  },
  {
    eyebrow: "03 · Trends & forecasts",
    title: "See where prices are heading.",
    description: "Explore recent trends and 7- or 14-day price forecasts.",
    caption: "Explore price trends and seven- or fourteen-day forecasts.",
    visual: "chart",
  },
  {
    eyebrow: "04 · Discrepancy reporting",
    title: "Spot a mismatch? Report it.",
    description: "Send a price discrepancy to the City for review.",
    caption: "Report a price mismatch for City review.",
    visual: "report",
  },
] as const;

const PriceVisual: React.FC = () => (
  <GlassCard style={{ padding: 26, width: 440 }}>
    <div style={{ display: "flex", justifyContent: "space-between", marginBottom: 20 }}>
      <div>
        <div style={{ color: COLORS.muted, fontSize: 14, fontWeight: 700 }}>
          MATI CITY · PRICE BOARD
        </div>
        <div style={{ color: COLORS.ink, fontWeight: 800, fontSize: 24, marginTop: 6 }}>
          Fuel prices by grade
        </div>
      </div>
      <span
        style={{
          color: COLORS.green,
          background: "#E8F5F0",
          borderRadius: 16,
          padding: "8px 12px",
          fontSize: 13,
          fontWeight: 800,
          height: 32,
        }}
      >
        STATIONS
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
      Illustrative values · Compare station listings
    </div>
  </GlassCard>
);

const MapVisual: React.FC = () => {
  const frame = useCurrentFrame();
  const pulse = 1 + Math.sin(frame / 8) * 0.06;

  return (
    <GlassCard style={{ width: 470, padding: 16, overflow: "hidden" }}>
      <div
        style={{
          display: "flex",
          alignItems: "center",
          justifyContent: "space-between",
          margin: "0 2px 12px",
        }}
      >
        <div style={{ color: COLORS.ink, fontSize: 18, fontWeight: 800 }}>
          Mati City Station Map
        </div>
        <span
          style={{
            color: COLORS.blue,
            background: "#EFF6FF",
            border: "1px solid #BFDBFE",
            borderRadius: 12,
            padding: "6px 10px",
            fontSize: 13,
            fontWeight: 800,
            boxShadow: `0 0 0 ${Math.max(1, pulse * 5)}px rgba(29,78,216,.10)`,
          }}
        >
          Near Me
        </span>
      </div>
      <div style={{ height: 220, position: "relative", borderRadius: 14, overflow: "hidden" }}>
        <Img
          src={staticFile("mati-city-map.png")}
          alt="OpenStreetMap view of Mati City with GasTrak station markers"
          style={{ width: "100%", height: "100%", objectFit: "cover" }}
        />
      </div>
      <div
        style={{
          display: "flex",
          alignItems: "center",
          gap: 8,
          color: COLORS.muted,
          fontSize: 13,
          margin: "12px 2px 0",
        }}
      >
        <span style={{ width: 8, height: 8, borderRadius: "50%", background: COLORS.green }} />
        © OpenStreetMap contributors · Mati City stations
      </div>
    </GlassCard>
  );
};

const ChartVisual: React.FC = () => {
  const frame = useCurrentFrame();
  const points = [60, 53, 58, 45, 50, 37, 43, 30, 34, 20];
  const reveal = interpolate(frame, [5, 44], [0, 1], {
    extrapolateLeft: "clamp",
    extrapolateRight: "clamp",
  });
  const d = points
    .map((y, index) => {
      const x = 28 + index * 36;
      const nextY = points[index + 1] ?? y;
      const visibleY = y + (60 - y) * (1 - reveal);
      return `${index === 0 ? "M" : "L"} ${x} ${visibleY}${index < points.length - 1 ? ` Q ${x + 18} ${(visibleY + nextY) / 2} ${x + 36} ${nextY + (60 - nextY) * (1 - reveal)}` : ""}`;
    })
    .join(" ");

  return (
    <GlassCard style={{ width: 470, padding: 24 }}>
      <div style={{ color: COLORS.muted, fontSize: 14, fontWeight: 700 }}>
        PRICE TRENDS · DIESEL
      </div>
      <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", margin: "14px 0 8px" }}>
        <div style={{ color: COLORS.ink, fontSize: 22, fontWeight: 800 }}>
          Recent prices
        </div>
        <div style={{ display: "flex", gap: 8 }}>
          {["7 day", "14 day"].map((item, index) => (
            <span
              key={item}
              style={{
                color: index === 0 ? COLORS.ink : COLORS.muted,
                background: index === 0 ? "#FFF8DC" : COLORS.surface,
                border: `1px solid ${index === 0 ? "#F5D76E" : COLORS.border}`,
                borderRadius: 18,
                padding: "7px 11px",
                fontSize: 13,
                fontWeight: 800,
              }}
            >
              {item}
            </span>
          ))}
        </div>
      </div>
      <svg width="100%" height="190" viewBox="0 0 420 125" aria-hidden="true">
        {[25, 55, 85, 115].map((y) => (
          <path
            key={y}
            d={`M0 ${y}H420`}
            stroke="#CBD5E1"
            strokeOpacity=".7"
            strokeWidth="1"
          />
        ))}
        <path
          d={d}
          fill="none"
          stroke={COLORS.green}
          strokeWidth="4"
          strokeLinecap="round"
          strokeLinejoin="round"
        />
        <circle cx="352" cy="27" r="6" fill={COLORS.yellow} />
      </svg>
      <div style={{ color: COLORS.muted, fontSize: 12 }}>
        Illustrative trend · View current data in the app
      </div>
    </GlassCard>
  );
};

const ReportVisual: React.FC = () => (
  <GlassCard style={{ width: 430, padding: 25 }}>
    <div style={{ display: "flex", alignItems: "center", gap: 13, marginBottom: 19 }}>
      <div
        style={{
          width: 42,
          height: 42,
          borderRadius: 13,
          display: "grid",
          placeItems: "center",
          color: "#8A6800",
          background: "#FFF8DC",
          fontSize: 22,
          fontWeight: 800,
        }}
      >
        !
      </div>
      <div>
        <div style={{ color: COLORS.ink, fontSize: 20, fontWeight: 800 }}>
          Report a price discrepancy
        </div>
        <div style={{ color: COLORS.muted, fontSize: 14 }}>For City review</div>
      </div>
    </div>
    <div style={labelStyle}>STATION</div>
    <div style={fieldStyle}>Select a Mati City station</div>
    <div style={{ display: "flex", gap: 12 }}>
      <div style={{ flex: 1 }}>
        <div style={{ ...labelStyle, marginTop: 14 }}>PUMP PRICE</div>
        <div style={fieldStyle}>Enter observed price</div>
      </div>
      <div style={{ flex: 1 }}>
        <div style={{ ...labelStyle, marginTop: 14 }}>FUEL GRADE</div>
        <div style={fieldStyle}>Choose grade</div>
      </div>
    </div>
    <div
      style={{
        marginTop: 18,
        borderRadius: 12,
        padding: "12px 18px",
        textAlign: "center",
        background: COLORS.navy,
        color: COLORS.white,
        fontWeight: 800,
        fontSize: 16,
      }}
    >
      Submit report
    </div>
    <div style={{ color: COLORS.muted, fontSize: 12, textAlign: "center", marginTop: 10 }}>
      Add a note or photo to support your report
    </div>
  </GlassCard>
);

const labelStyle: React.CSSProperties = {
  color: COLORS.muted,
  fontSize: 12,
  fontWeight: 800,
  letterSpacing: 0.5,
  marginBottom: 6,
};

const fieldStyle: React.CSSProperties = {
  border: `1px solid ${COLORS.border}`,
  background: COLORS.surface,
  borderRadius: 10,
  padding: "12px 13px",
  color: COLORS.navy,
  fontSize: 14,
};

const FeatureContent: React.FC<{ index: number }> = ({ index }) => {
  const feature = FEATURES[index];
  const frame = useCurrentFrame();
  const show = interpolate(frame, [0, 12], [0, 1], {
    extrapolateLeft: "clamp",
    extrapolateRight: "clamp",
  });
  const visual = {
    prices: <PriceVisual />,
    map: <MapVisual />,
    chart: <ChartVisual />,
    report: <ReportVisual />,
  }[feature.visual];

  return (
    <AbsoluteFill style={{ opacity: show }}>
      <div
        style={{
          position: "absolute",
          top: 73,
          left: 72,
          right: 72,
          display: "flex",
          justifyContent: "space-between",
          alignItems: "center",
        }}
      >
        <Eyebrow accent={COLORS.yellow}>{feature.eyebrow}</Eyebrow>
        <span style={{ color: COLORS.muted, fontSize: 18, fontWeight: 700 }}>
          {String(index + 1).padStart(2, "0")} / 04
        </span>
      </div>
      <div
        style={{
          position: "absolute",
          left: 72,
          top: 240,
          width: 430,
        }}
      >
        <AnimatedIn delay={4}>
          <h2
            style={{
              color: COLORS.ink,
              fontSize: 55,
              lineHeight: 1.11,
              letterSpacing: -2,
              margin: 0,
              fontWeight: 800,
            }}
          >
            {feature.title}
          </h2>
        </AnimatedIn>
        <AnimatedIn delay={12}>
          <p
            style={{
              color: COLORS.muted,
              fontSize: 25,
              lineHeight: 1.5,
              marginTop: 22,
              maxWidth: 395,
            }}
          >
            {feature.description}
          </p>
        </AnimatedIn>
        <div
          style={{
            width: 86,
            height: 5,
            borderRadius: 10,
            background: COLORS.yellow,
            marginTop: 32,
          }}
        />
      </div>
      <div
        style={{
          position: "absolute",
          right: 42,
          top: 230,
          transform: `translateY(${Math.sin(frame / 18) * 7}px)`,
        }}
      >
        {visual}
      </div>
    </AbsoluteFill>
  );
};

export const FeatureScene: React.FC = () => (
  <FadeScene duration={460}>
    <Backdrop />
    {FEATURES.map((feature, index) => (
      <Sequence
        key={feature.visual}
        from={index * 115}
        durationInFrames={115}
        premountFor={10}
      >
        <FeatureContent index={index} />
      </Sequence>
    ))}
    <CaptionBar>
      <FeatureCaption />
    </CaptionBar>
  </FadeScene>
);

const FeatureCaption: React.FC = () => {
  const frame = useCurrentFrame();
  const index = Math.min(3, Math.floor(frame / 115));
  return <>{FEATURES[index].caption}</>;
};
