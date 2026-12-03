import {Platform} from 'react-native';

export const osMajor = (): number | undefined => {
  const release =
    Platform.OS === 'android' ? Platform.constants?.Release : Platform.Version;
  const value = Number.parseInt(String(release), 10);
  return value > 0 && value <= 255 ? value : undefined;
};
