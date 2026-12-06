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
