import React from 'react';
import TestRenderer, {act} from 'react-test-renderer';
import {useReelsCaptureProtection} from '../src/screens/reels/useReelsCaptureProtection';

const mockProtect = jest.fn();
const mockReport = jest.fn();
const mockPlatform = {OS: 'android'};

jest.mock('react-native', () => ({
  get Platform() {
    return mockPlatform;
  },
  NativeModules: {
    RoknPlaybackCapture: {
      setProtected: (...args: unknown[]) => mockProtect(...args),
    },
  },
}));
jest.mock('../src/services/backgroundFailure', () => ({
  reportBackgroundWriteFailure: () => (error: unknown) => mockReport(error),
}));

describe('paid reel capture protection', () => {
  let capture: ReturnType<typeof useReelsCaptureProtection>;
  let renderer: TestRenderer.ReactTestRenderer;
  const Player = ({requiresProtection}: {requiresProtection: boolean}) => {
    capture = useReelsCaptureProtection(requiresProtection);
    return null;
  };
  const update = async (requiresProtection: boolean) => {
    await act(async () => {
      renderer.update(<Player requiresProtection={requiresProtection} />);
    });
  };

  beforeEach(async () => {
    mockPlatform.OS = 'android';
    mockProtect.mockReset().mockResolvedValue(true);
    mockReport.mockClear();
    await act(async () => {
      renderer = TestRenderer.create(<Player requiresProtection={false} />);
    });
  });

  afterEach(async () => {
    await act(async () => renderer.unmount());
  });

  it('waits to display paid video until Android confirms that the window is secure', async () => {
    let confirm!: (ready: boolean) => void;
    mockProtect.mockReturnValueOnce(
      new Promise<boolean>(resolve => (confirm = resolve)),
    );
    expect(capture.ready).toBe(true);
    expect(mockProtect).not.toHaveBeenCalled();
    await update(true);
    const [owner] = mockProtect.mock.calls[0];
    expect(capture.ready).toBe(false);

    await act(async () => confirm(true));
    expect(capture.ready).toBe(true);

    await update(false);
    expect(mockProtect).toHaveBeenLastCalledWith(owner, false);
    expect(capture.ready).toBe(true);
  });

  it('keeps the player covered while retrying an unavailable secure window', async () => {
    mockProtect.mockResolvedValueOnce(false);
    await update(true);
    expect(capture.failed).toBe(true);
    expect(capture.ready).toBe(false);
    expect(mockReport).toHaveBeenCalledTimes(1);

    await act(async () => capture.retry());
    expect(capture.ready).toBe(true);
    expect(capture.failed).toBe(false);
    expect(mockProtect.mock.calls[2][0]).not.toBe(mockProtect.mock.calls[0][0]);
  });

  it('leaves the Android window bridge idle on iOS', async () => {
    mockPlatform.OS = 'ios';
    await update(true);
    expect(capture.ready).toBe(true);
    expect(mockProtect).not.toHaveBeenCalled();
  });
});
