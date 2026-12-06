import {Linking} from 'react-native';
import {openRoknDestination} from '../src/navigation/rootNavigation';
import {
  markRoknNavigationReady,
  roknLinking,
} from '../src/navigation/roknLinking';

jest.mock('@react-navigation/native', () => ({}));
jest.mock('../src/navigation/rootNavigation', () => ({
  openRoknDestination: jest.fn(() => true),
}));
jest.mock('react-native', () => ({
  Linking: {
    getInitialURL: jest.fn(),
    addEventListener: jest.fn(() => ({remove: jest.fn()})),
  },
}));

it('gives the launch URL priority over a restored notification but not a live tap', async () => {
  await jest.isolateModulesAsync(async () => {
    const {recordNotificationTap, latestExternalTap} = require('../src/navigation/externalNavigationTap');
    const linking = require('../src/navigation/roknLinking').roknLinking;
    const native = require('react-native').Linking;
    const cancel = jest.fn();
    recordNotificationTap(cancel, true);
    native.getInitialURL.mockResolvedValue('https://rokn.app/course/12');
    await expect(linking.getInitialURL()).resolves.toBe('https://rokn.app/course/12');
    expect(cancel).toHaveBeenCalledTimes(1);
    expect(latestExternalTap()).toBe('link');
    recordNotificationTap(jest.fn());
    await expect(linking.getInitialURL()).resolves.toBeNull();
  });
});

it('keeps the later course tap when the native launch link arrives after startup', async () => {
  jest.useFakeTimers();
  try {
    let finish!: (url: string) => void;
    (Linking.getInitialURL as jest.Mock).mockImplementation(
      () =>
        new Promise<string>(resolve => {
          finish = resolve;
        }),
    );
    const initial = roknLinking.getInitialURL!();
    jest.advanceTimersByTime(2000);
    await expect(initial).resolves.toBeNull();
    markRoknNavigationReady();
    roknLinking.subscribe!(jest.fn());
    (Linking.addEventListener as jest.Mock).mock.calls[0][1]({
      url: 'https://rokn.app/course/34',
    });
    finish('https://rokn.app/course/12');
    await Promise.resolve();
    await Promise.resolve();
    expect(openRoknDestination).toHaveBeenCalledTimes(1);
    expect(openRoknDestination).toHaveBeenCalledWith({
      name: 'CourseDetails',
      params: {courseId: '34'},
    });
  } finally {
    jest.useRealTimers();
  }
});
