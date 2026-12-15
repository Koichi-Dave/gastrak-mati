# GasTrak Mati launch video

This Remotion project is intentionally isolated from the PHP application.

## Requirements

- Node.js 20.19+ or 22.12+
- npm

## Commands

```bash
npm install
npm run studio
npm run render
npm run render:showreel
npm run typecheck
npm run audio:generate
```

The render command writes `out/gastrak-mati-launch.mp4`. The `out/` directory,
`node_modules/`, and video render files are ignored by this project’s
`.gitignore`.

## Composition

`src/Root.tsx` registers the original 1080 × 1080 launch composition and a
1920 × 1080 landscape showreel. Both run at 30 fps for 1,437 frames (47.9
seconds). Use `npm run render:showreel` for
`out/gastrak-mati-showreel.mp4`. Scene timing and reusable UI elements live in
`src/scenes/` and `src/components/`.

## Visual assets and styling

The compositions use the GasTrak Mati logo copied from
`assets/img/gastrak-fuel-logo-transparent.png` and captured product screens in
`public/screenshots/`, including the public fuel board, Leaflet station map,
and BPLO forecast dashboard. The map capture includes OpenStreetMap
contributor attribution. The discrepancy form and station-manager portal are
recreated from the corresponding PHP portal layouts.

The light UI follows the public portal palette in `assets/css/public.css`:
navy `#101A30`, slate `#26344C`, emerald `#168B67`, yellow `#F5C928`,
off-white `#F8FAFC`, and white `#FFFFFF`. Typography follows the portal's
Google Sans stack, with Manrope as a project-wide fallback.

The on-screen fuel prices and trend chart are illustrative UI visuals, not
live data.

## Audio

The composition uses `public/voiceover.mp3` as the narration. Its measured
duration is approximately 47.882 seconds; the 30 fps composition is timed to
1,437 frames (47.9 seconds). The upbeat launch bed and UI effects are generated
locally as normalized WAV assets in `public/` with `npm run audio:generate`.
Music is mixed at 0.35 during narration, rising to 0.53 on scene hits and 0.54
on the CTA; the whooshes, pops, and chimes use 0.50–0.56 volume.
