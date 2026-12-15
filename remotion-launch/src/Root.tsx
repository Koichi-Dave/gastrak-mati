import { Composition } from "remotion";
import { GasTrakLaunch } from "./GasTrakLaunch";
import { GasTrakShowreel } from "./GasTrakShowreel";

export const RemotionRoot: React.FC = () => (
  <>
    <Composition
      id="GasTrakLaunch"
      component={GasTrakLaunch}
      durationInFrames={1437}
      fps={30}
      width={1080}
      height={1080}
    />
    <Composition
      id="GasTrakShowreel"
      component={GasTrakShowreel}
      durationInFrames={1437}
      fps={30}
      width={1920}
      height={1080}
    />
  </>
);
