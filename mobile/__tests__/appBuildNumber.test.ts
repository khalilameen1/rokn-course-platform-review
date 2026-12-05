import {Platform} from 'react-native';
import appConfig from '../app.json';
import {appBuildNumber} from '../src/utils/appBuildNumber';

describe('diagnostic build number', () => {
  const platform = Platform.OS;
  const iosBuild = appConfig.expo.ios.buildNumber;

  afterEach(() => {
    Platform.OS = platform;
    appConfig.expo.ios.buildNumber = iosBuild;
  });

  it('reads the installed platform configuration', () => {
    Platform.OS = 'android';
    expect(appBuildNumber()).toBe(appConfig.expo.android.versionCode);
    Platform.OS = 'ios';
    appConfig.expo.ios.buildNumber = '2147483647';
    expect(appBuildNumber()).toBe(2147483647);
  });

  it.each(['', '0', '7x', '1.5', '2147483648'])('omits invalid iOS build %s', value => {
    Platform.OS = 'ios';
    appConfig.expo.ios.buildNumber = value;
    expect(appBuildNumber()).toBeUndefined();
  });
});
