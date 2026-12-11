import React from 'react';
import {AppState, Text, type AppStateStatus} from 'react-native';
import TestRenderer, {act} from 'react-test-renderer';

let mockSessionReady = true;
const mockTrack = jest.fn(async (_event: unknown) => undefined);
const mockFlush = jest.fn(async () => undefined);
const mockClaim = jest.fn(async () => ({}));
let mockNow = Date.parse('2026-11-28T23:58:00+02:00');
const mockPlayer = jest.fn(() => <Text>المشغّل</Text>);

jest.mock('../src/navigation/Navigation', () => () => mockPlayer());
jest.mock('react-redux', () => ({
  useSelector: () => ({user: {id: 42}, api_token: 'test'}),
}));
jest.mock('../src/screens/appInitializer/useSessionBootstrap', () => ({
  useSessionBootstrap: () => ({sessionReady: mockSessionReady}),
}));
jest.mock('../src/screens/appInitializer/useAppRuntime', () => ({
  useAppRuntime: jest.fn(),
}));
jest.mock('../src/screens/appInitializer/useAppUpdateNotice', () => ({
  useAppUpdateNotice: () => ({}),
}));
jest.mock('../src/components/AppUpdateGate', () => () => null);
jest.mock('../src/screens/appInitializer/StartupExperience', () => ({
  StartupExperience: ({children}: {children: React.ReactNode}) => children,
}));
jest.mock('../src/utils/fileCache', () => ({
  cleanupOldFiles: async () => undefined,
}));
jest.mock('../src/services/accountStorage', () => ({
  captureAccountSessionBoundary: async () => ({scope: 'learner', epoch: 1}),
}));
jest.mock('../src/services/productAnalytics', () => ({
  trackProductEvent: (event: unknown) => mockTrack(event),
  flushProductEvents: () => mockFlush(),
}));
jest.mock('../src/services/api/walletEconomy', () => ({
  claimDailyReward: () => mockClaim(),
}));
jest.mock('../src/utils/serverClock', () => ({serverNowMs: () => mockNow}));

import AppInitializer from '../src/screens/AppInitializer';

it('records and flushes the cold start once after restoring the existing session', async () => {
  mockSessionReady = false;
  let root!: TestRenderer.ReactTestRenderer;
  try {
    await act(async () => {
      root = TestRenderer.create(<AppInitializer />);
    });
    expect(mockTrack).not.toHaveBeenCalled();
    expect(mockFlush).not.toHaveBeenCalled();

    mockSessionReady = true;
    await act(async () => {
      root.update(<AppInitializer />);
    });
    await act(async () => {
      root.update(<AppInitializer />);
    });

    expect(mockTrack).toHaveBeenCalledTimes(1);
    expect(mockTrack).toHaveBeenCalledWith({
      event_name: 'app_opened',
      screen_key: 'app',
    });
    expect(mockFlush).toHaveBeenCalledTimes(1);
    expect(mockTrack.mock.invocationCallOrder[0]).toBeLessThan(
      mockFlush.mock.invocationCallOrder[0],
    );
  } finally {
    await act(async () => root?.unmount());
  }
});

it('records Sunday after resuming on the player without mounting Home or claiming twice', async () => {
  const initial = AppState.currentState;
  AppState.currentState = 'active';
  let change!: (state: AppStateStatus) => void;
  const listener = jest
    .spyOn(AppState, 'addEventListener')
    .mockImplementation((event, fn) => {
      if (event === 'change') change = fn;
      return {remove: jest.fn()};
    });
  let root: TestRenderer.ReactTestRenderer | undefined;
  const transition = (state: AppStateStatus) =>
    act(async () => {
      AppState.currentState = state;
      change(state);
    });
  try {
    await act(async () => {
      root = TestRenderer.create(<AppInitializer />);
    });
    expect(mockPlayer).toHaveBeenCalled();
    expect(mockClaim).toHaveBeenCalledTimes(1);
    await transition('background');
    mockNow = Date.parse('2026-11-29T00:02:00+02:00');
    await transition('active');
    expect(mockClaim).toHaveBeenCalledTimes(2);
    await transition('background');
    await transition('active');
    expect(mockClaim).toHaveBeenCalledTimes(2);
    expect(root!.root.findByType(Text).props.children).toBe('المشغّل');
  } finally {
    if (root) await act(async () => root!.unmount());
    listener.mockRestore();
    AppState.currentState = initial;
  }
});
