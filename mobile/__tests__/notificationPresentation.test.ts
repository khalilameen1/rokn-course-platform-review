jest.mock('react-native', () => ({Platform: {OS: 'android'}}));
jest.mock('expo-notifications', () => ({
  AndroidImportance: {DEFAULT: 3},
  getPermissionsAsync: jest.fn(),
  requestPermissionsAsync: jest.fn(),
  setNotificationHandler: jest.fn(),
  setNotificationChannelAsync: jest.fn(async () => null),
}));

// Presentation is safe before an account or navigation tree exists.
jest.mock('../src/services/accountStorage', () => {
  throw new Error('Presentation must not load account storage');
});
jest.mock('../src/services/pushDeviceRegistration', () => {
  throw new Error('Presentation must not register a device');
});
jest.mock('../src/services/pushNotificationNavigation', () => {
  throw new Error('Presentation must not initialize notification routing');
});

import {Platform} from 'react-native';
import * as Notifications from 'expo-notifications';
import {
  configureNotificationPresentation,
  prepareNotificationChannels,
  resolveNotificationPermission,
} from '../src/services/notificationPresentation';

describe('native notification presentation', () => {
  beforeEach(() => {
    jest.clearAllMocks();
    (Platform as {OS: string}).OS = 'android';
  });

  it('configures foreground delivery only through the explicit runtime entry point', async () => {
    jest.isolateModules(() => {
      require('../src/services/notificationPresentation');
      const native = require('expo-notifications');
      expect(native.setNotificationHandler).not.toHaveBeenCalled();
    });
    configureNotificationPresentation();
    const handler = (Notifications.setNotificationHandler as jest.Mock).mock
      .calls[0][0];
    await expect(handler.handleNotification()).resolves.toEqual({
      shouldPlaySound: false,
      shouldSetBadge: false,
      shouldShowBanner: true,
      shouldShowList: true,
    });
    expect(Notifications.setNotificationChannelAsync).not.toHaveBeenCalled();
  });

  it('preserves Android channel identities and labels without reading a session', async () => {
    await prepareNotificationChannels();
    expect(
      (Notifications.setNotificationChannelAsync as jest.Mock).mock.calls,
    ).toEqual([
      [
        'rokn-updates',
        expect.objectContaining({name: 'تحديثات الحساب', importance: 3}),
      ],
      [
        'rokn-learning',
        expect.objectContaining({name: 'تذكيرات التعلّم', importance: 3}),
      ],
      [
        'rokn-offers',
        expect.objectContaining({name: 'عروض ركن', importance: 3}),
      ],
    ]);
    expect(Notifications.setNotificationHandler).not.toHaveBeenCalled();
  });

  it('does not create Android channels on iOS', async () => {
    (Platform as {OS: string}).OS = 'ios';
    await prepareNotificationChannels();
    expect(Notifications.setNotificationChannelAsync).not.toHaveBeenCalled();
  });

  it.each([false, true])(
    'waits for Android channels and checks ownership before showing the OS prompt (retired %s)',
    async retired => {
      type Permission = Awaited<
        ReturnType<typeof Notifications.getPermissionsAsync>
      >;
      jest.mocked(Notifications.getPermissionsAsync).mockResolvedValueOnce({
        granted: false,
        canAskAgain: true,
      } as Permission);
      jest.mocked(Notifications.requestPermissionsAsync).mockResolvedValue({
        granted: true,
      } as Permission);
      let finishChannels!: (value: null) => void;
      jest.mocked(Notifications.setNotificationChannelAsync).mockReturnValueOnce(
        new Promise(resolve => {
          finishChannels = resolve;
        }),
      );
      const startup = prepareNotificationChannels();
      let ownerActive = true;
      const permission = resolveNotificationPermission({
        requestPermission: true,
        ownsRequest: () => ownerActive,
      });
      await Promise.resolve();
      expect(Notifications.setNotificationChannelAsync).toHaveBeenCalledTimes(3);
      expect(Notifications.requestPermissionsAsync).not.toHaveBeenCalled();

      ownerActive = !retired;
      finishChannels(null);
      await startup;
      await expect(permission).resolves.toBe(!retired);
      expect(Notifications.requestPermissionsAsync).toHaveBeenCalledTimes(
        retired ? 0 : 1,
      );
    },
  );
  it('does not ask twice after denial and detects permission granted in settings', async () => {
    type Permission = Awaited<
      ReturnType<typeof Notifications.getPermissionsAsync>
    >;
    const denied = {
      status: 'denied',
      granted: false,
      canAskAgain: true,
    } as Permission;
    jest.mocked(Notifications.getPermissionsAsync).mockResolvedValue(denied);
    jest
      .mocked(Notifications.requestPermissionsAsync)
      .mockResolvedValue(denied);
    const enable = () =>
      resolveNotificationPermission({
        requestPermission: true,
        ownsRequest: () => true,
      });
    await expect(enable()).resolves.toBe(false);
    await expect(enable()).resolves.toBe(false);
    expect(Notifications.requestPermissionsAsync).toHaveBeenCalledTimes(1);
    jest
      .mocked(Notifications.getPermissionsAsync)
      .mockResolvedValue({...denied, granted: true});
    await expect(enable()).resolves.toBe(true);
  });
});
