const fs = require("node:fs");
const path = require("node:path");

const sampleRate = 22050;
const outputDirectory = path.join(__dirname, "..", "public");
const frameDurationSeconds = 1437 / 30;

function writeWav(filename, channels, duration, getSample, targetPeak = null) {
  const frameCount = Math.round(sampleRate * duration);
  const dataSize = frameCount * channels * 2;
  const samples = targetPeak === null ? null : new Float32Array(frameCount * channels);
  let peak = 0;

  if (samples) {
    for (let frame = 0; frame < frameCount; frame++) {
      const time = frame / sampleRate;
      for (let channel = 0; channel < channels; channel++) {
        const index = frame * channels + channel;
        const sample = getSample(time, channel);
        samples[index] = sample;
        peak = Math.max(peak, Math.abs(sample));
      }
    }
  }

  const gain = samples && peak > 0 ? targetPeak / peak : 1;
  const wav = Buffer.alloc(44 + dataSize);

  wav.write("RIFF", 0);
  wav.writeUInt32LE(36 + dataSize, 4);
  wav.write("WAVE", 8);
  wav.write("fmt ", 12);
  wav.writeUInt32LE(16, 16);
  wav.writeUInt16LE(1, 20);
  wav.writeUInt16LE(channels, 22);
  wav.writeUInt32LE(sampleRate, 24);
  wav.writeUInt32LE(sampleRate * channels * 2, 28);
  wav.writeUInt16LE(channels * 2, 32);
  wav.writeUInt16LE(16, 34);
  wav.write("data", 36);
  wav.writeUInt32LE(dataSize, 40);

  for (let frame = 0; frame < frameCount; frame++) {
    const time = frame / sampleRate;
    for (let channel = 0; channel < channels; channel++) {
      const index = frame * channels + channel;
      const sample = samples ? samples[index] * gain : getSample(time, channel);
      const clippedSample = Math.max(-1, Math.min(1, sample));
      wav.writeInt16LE(
        Math.round(clippedSample * 32767),
        44 + index * 2,
      );
    }
  }

  fs.writeFileSync(path.join(outputDirectory, filename), wav);
}

const noteFrequency = (note) => 440 * 2 ** ((note - 69) / 12);
const chords = [
  [48, 55, 60, 64, 67],
  [45, 52, 57, 60, 64],
  [41, 48, 53, 57, 60],
  [43, 50, 55, 59, 62],
];

writeWav("hype-launch-bed.wav", 2, frameDurationSeconds, (time, channel) => {
  const beatPosition = time % 0.5;
  const barPosition = time % 2;
  const chord = chords[Math.floor(time / 2) % chords.length];
  const envelope = Math.max(
    0,
    Math.min(1, barPosition / 0.18, (2 - barPosition) / 0.22),
  );
  const pulse = 0.96 + 0.04 * Math.sin(2 * Math.PI * time * 0.5);
  let tone = 0;

  for (let index = 0; index < chord.length; index++) {
    const frequency = noteFrequency(chord[index]);
    const detune = channel === 0 ? 1 : 1.0015;
    tone +=
      Math.sin(2 * Math.PI * frequency * detune * time) *
      (index < 2 ? 0.75 : 0.55);
  }

  const bass = Math.sin(2 * Math.PI * noteFrequency(chord[0] - 12) * time) * 0.5;
  const pad = (tone / 3.25 + bass) * 0.1 * envelope * pulse;
  const kickFrequency = 82 - Math.min(1, beatPosition / 0.16) * 35;
  const kick =
    Math.sin(2 * Math.PI * kickFrequency * beatPosition) *
    Math.exp(-beatPosition * 17) *
    0.24;
  const beatNumber = Math.floor(time / 0.5) % 4;
  const backbeatEnvelope =
    beatNumber === 1 || beatNumber === 3 ? Math.exp(-beatPosition * 26) : 0;
  const backbeat =
    (Math.sin(2 * Math.PI * 185 * beatPosition) +
      Math.sin(2 * Math.PI * 370 * beatPosition) * 0.35) *
    backbeatEnvelope *
    0.075;
  const eighthPosition = time % 0.25;
  const eighthIndex = Math.floor(time / 0.25);
  const arpeggioNotes = [chord[2] + 12, chord[3] + 12, chord[4] + 12, chord[3] + 12];
  const arpeggioEnvelope = Math.exp(-eighthPosition * 20);
  const arpeggio =
    Math.sin(
      2 * Math.PI * noteFrequency(arpeggioNotes[eighthIndex % arpeggioNotes.length]) *
        eighthPosition,
    ) *
    arpeggioEnvelope *
    0.075;
  const hat =
    (Math.sin(2 * Math.PI * 4200 * eighthPosition) +
      Math.sin(2 * Math.PI * 6100 * eighthPosition) * 0.35) *
    Math.exp(-eighthPosition * 38) *
    0.035;
  const stereoSway =
    Math.sin(2 * Math.PI * time * 0.18 + channel * 0.6) * 0.008 * envelope;
  return pad + kick + backbeat + arpeggio + hat + stereoSway;
}, 0.65);

writeWav("ui-pop.wav", 1, 0.28, (time) => {
  const progress = time / 0.28;
  const envelope = Math.exp(-progress * 8) * Math.sin(Math.PI * progress) ** 0.65;
  const frequency = 620 + 280 * progress;
  const body = Math.sin(2 * Math.PI * 230 * time) * 0.18;
  return (Math.sin(2 * Math.PI * frequency * time) + body) * 0.24 * envelope;
}, 0.65);

writeWav("scene-whoosh.wav", 1, 0.68, (() => {
  let filteredNoise = 0;
  let seed = 739391;
  return (time) => {
    const progress = time / 0.68;
    seed = (seed * 1664525 + 1013904223) >>> 0;
    const whiteNoise = (seed / 0xffffffff) * 2 - 1;
    filteredNoise = filteredNoise * 0.82 + whiteNoise * 0.18;
    const envelope = Math.sin(Math.PI * progress) ** 1.6;
    const sweepFrequency = 145 + 360 * progress;
    const sweep = Math.sin(2 * Math.PI * sweepFrequency * time) * 0.11;
    return (filteredNoise * 0.11 + sweep) * envelope;
  };
})(), 0.65);

writeWav("brand-chime.wav", 1, 1.15, (time) => {
  const tones = [
    { frequency: 659.25, start: 0, gain: 0.18 },
    { frequency: 783.99, start: 0.1, gain: 0.15 },
    { frequency: 987.77, start: 0.2, gain: 0.11 },
  ];

  return tones.reduce((sum, tone) => {
    const elapsed = time - tone.start;
    if (elapsed < 0) return sum;
    const attack = Math.min(1, elapsed / 0.025);
    const decay = Math.exp(-elapsed * 3.4);
    return (
      sum +
      Math.sin(2 * Math.PI * tone.frequency * elapsed) *
        tone.gain *
        attack *
        decay
    );
  }, 0);
}, 0.65);

console.log(`Generated hype launch bed and UI effects in ${outputDirectory}`);
