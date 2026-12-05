import {Platform} from 'react-native';
import appConfig from '../../app.json';
import buildPolicy from '../config/contracts/diagnostic_build.json';

export const appBuildNumber = (): number | undefined => {
  const {android, ios} = appConfig.expo;
  if (Platform.OS !== 'android' && Platform.OS !== 'ios') return undefined;
  const value = Number(Platform.OS === 'ios' ? ios?.buildNumber : android?.versionCode);
  return Number.isInteger(value) &&
    value > 0 &&
    value <= buildPolicy.maximum
    ? value
    : undefined;
};
