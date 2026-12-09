import React from 'react';
import {AppState, type AppStateStatus} from 'react-native';
import TestRenderer, {act} from 'react-test-renderer';
import {useAppUpdateNotice} from '../src/screens/appInitializer/useAppUpdateNotice';
import {
  checkAppUpdatePolicy,
  shouldPresentAppUpdate,
} from '../src/services/appVersionCheck';
import {parseAppVersionResponse} from '../src/services/appVersionPolicy';

let mockRecover: () => void;
const mockUnsubscribe = jest.fn();
jest.mock('../src/services/playbackPreferenceConnectivity', () => ({
  subscribeToConnectivityRecovery: (callback: () => void) => {
    mockRecover = callback;
    return mockUnsubscribe;
  },
}));
jest.mock('../src/services/appVersionCheck', () => ({
  checkAppUpdatePolicy: jest.fn(),
  shouldPresentAppUpdate: jest.fn(),
}));

let update!: ReturnType<typeof useAppUpdateNotice>;
function Harness() {
  update = useAppUpdateNotice();
  return null;
}

it('starts before session restoration and retries one failed in-flight check when connectivity recovers', async () => {
  const check = jest.mocked(checkAppUpdatePolicy);
  let finish!: (
    value: Awaited<ReturnType<typeof checkAppUpdatePolicy>>,
  ) => void;
  check.mockImplementationOnce(
    () =>
      new Promise(resolve => {
        finish = resolve;
      }),
  );
  check.mockResolvedValueOnce({authoritative: true, notice: null});
  let view!: TestRenderer.ReactTestRenderer;
  await act(async () => {
    view = TestRenderer.create(<Harness />);
  });
  try {
    expect(check).toHaveBeenCalledTimes(1);
    await act(async () => {
      mockRecover();
      mockRecover();
      finish({authoritative: false, notice: null});
    });
    expect(check).toHaveBeenCalledTimes(2);
    await act(async () => mockRecover());
    expect(check).toHaveBeenCalledTimes(2);
  } finally {
    await act(async () => view.unmount());
  }
  expect(mockUnsubscribe).toHaveBeenCalled();
});

it('rechecks a mandatory update on foreground after the store could not open', async () => {
  const check = jest.mocked(checkAppUpdatePolicy);
  check.mockClear();
  const notice = parseAppVersionResponse(
    {
      update_required: true,
      is_force_update: true,
      download_url: 'https://rokn.app/app.apk',
    },
    'direct',
  ).notice;
  check.mockResolvedValue({authoritative: true, notice});
  jest.mocked(shouldPresentAppUpdate).mockResolvedValue(true);
  let stateChanged!: (state: AppStateStatus) => void;
  const subscription = jest
    .spyOn(AppState, 'addEventListener')
    .mockImplementation((_event, listener) => {
      stateChanged = listener;
      return {remove: jest.fn()};
    });
  let view!: TestRenderer.ReactTestRenderer;
  try {
    await act(async () => {
      view = TestRenderer.create(<Harness />);
    });
    expect(update.notice?.isBlocking).toBe(true);
    act(() => update.dismiss());
    expect(update.notice).toBeNull();
    await act(async () => stateChanged('active'));
    expect(check).toHaveBeenCalledTimes(2);
    expect(update.notice?.isBlocking).toBe(true);
  } finally {
    await act(async () => view?.unmount());
    subscription.mockRestore();
  }
});
