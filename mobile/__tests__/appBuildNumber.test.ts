import {Platform} from 'react-native';
let mockBuild: string | null = null;
jest.mock('expo-application', () => ({
  get nativeBuildVersion() {
    return mockBuild;
  },
}));
import {appBuildNumber} from '../src/utils/appBuildNumber';

describe('diagnostic build number', () => {
  const platform = Platform.OS;

  afterEach(() => {
    Platform.OS = platform;
    mockBuild = null;
  });

  it('reads the installed platform configuration', () => {
    Platform.OS = 'android';
    mockBuild = '76';
    expect(appBuildNumber()).toBe(76);
    Platform.OS = 'ios';
    mockBuild = '2147483647';
    expect(appBuildNumber()).toBe(2147483647);
  });

  it.each(['', '0', '7x', '1.5', '2147483648'])(
    'omits invalid iOS build %s',
    value => {
      Platform.OS = 'ios';
      mockBuild = value;
      expect(appBuildNumber()).toBeUndefined();
    },
  );
});
