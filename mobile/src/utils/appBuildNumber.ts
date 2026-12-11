import {Platform} from 'react-native';
import {nativeBuildVersion} from 'expo-application';
import buildPolicy from '../config/contracts/diagnostic_build.json';

export const appBuildNumber = (): number | undefined => {
  if (Platform.OS !== 'android' && Platform.OS !== 'ios') return undefined;
  const value = Number(nativeBuildVersion);
  return Number.isInteger(value) && value > 0 && value <= buildPolicy.maximum
    ? value
    : undefined;
};
