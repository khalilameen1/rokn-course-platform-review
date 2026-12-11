import {Linking} from 'react-native';
import {recordNotificationTap} from '../src/navigation/externalNavigationTap';
import {openRoknDestination} from '../src/navigation/rootNavigation';
import {
  flushLateInitialDestination,
  markRoknNavigationReady,
  resetRoknLinking,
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
    const {
      recordNotificationTap: recordIsolatedNotificationTap,
      latestExternalTap,
    } = require('../src/navigation/externalNavigationTap');
    const linking = require('../src/navigation/roknLinking').roknLinking;
    const native = require('react-native').Linking;
    const cancel = jest.fn();
    recordIsolatedNotificationTap(cancel, true);
    native.getInitialURL.mockResolvedValue('https://rokn.app/course/12');
    await expect(linking.getInitialURL()).resolves.toBe(
      'https://rokn.app/course/12',
    );
    expect(cancel).toHaveBeenCalledTimes(1);
    expect(latestExternalTap()).toBe('link');
    recordIsolatedNotificationTap(jest.fn());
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

describe('warm link delivery', () => {
  const caseId = '01JY7M7QW9WQQRF4S9V4Z0X7GA';
  const caseLink = `https://rokn.app/support/${caseId}`;
  const destination = {name: 'Feedback', params: {caseId}};
  const open = jest.mocked(openRoknDestination);
  const listener = jest.fn();

  const receive = (url: string) =>
    jest.mocked(Linking.addEventListener).mock.lastCall?.[1]({url});

  beforeEach(() => {
    jest.useFakeTimers();
    resetRoknLinking();
    open.mockReset().mockReturnValue(true);
    listener.mockClear();
    roknLinking.subscribe!(listener);
  });

  afterEach(() => jest.useRealTimers());

  it('delivers a case link queued before the ref is ready only once', () => {
    open.mockReturnValue(false);
    receive(caseLink);
    receive(`rokn://support/${caseId}`);
    expect(open).toHaveBeenCalledTimes(1);
    expect(listener).not.toHaveBeenCalled();

    open.mockClear().mockReturnValue(true);
    markRoknNavigationReady();
    expect(flushLateInitialDestination()).toBe(true);
    expect(flushLateInitialDestination()).toBe(false);
    expect(open).toHaveBeenCalledTimes(1);
    expect(open).toHaveBeenCalledWith(destination);
  });

  it('keeps a newer notification ahead of the queued case', () => {
    open.mockReturnValue(false);
    receive(caseLink);
    recordNotificationTap(jest.fn());
    open.mockClear().mockReturnValue(true);
    markRoknNavigationReady();
    expect(flushLateInitialDestination()).toBe(false);
    expect(open).not.toHaveBeenCalled();
  });

  it('dedupes the same ready destination without swallowing a later tap', () => {
    markRoknNavigationReady();
    receive(caseLink);
    receive(`rokn://support/${caseId}`);
    expect(open).toHaveBeenCalledTimes(1);

    jest.advanceTimersByTime(1500);
    receive(caseLink);
    expect(open).toHaveBeenCalledTimes(2);

    const cancel = jest.fn();
    recordNotificationTap(cancel);
    receive(caseLink);
    expect(cancel).toHaveBeenCalledTimes(1);
    expect(open).toHaveBeenCalledTimes(3);
  });
});
