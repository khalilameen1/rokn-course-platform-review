import axios, {type InternalAxiosRequestConfig} from 'axios';
import AsyncStorage from '@react-native-async-storage/async-storage';
import * as serverClock from '../src/utils/serverClock';

const mockTransport = jest.fn(async (_request: InternalAxiosRequestConfig) => ({
  status: 200,
  statusText: 'OK',
  headers: {} as Record<string, string>,
  data: null,
  config: _request,
}));
jest.mock('react-native', () => ({
  NativeModules: {},
  Platform: {OS: 'android', Version: 34, constants: {Release: '14'}},
}));

jest.mock('expo/virtual/env', () => ({env: {}}));

jest.mock('expo-crypto', () => ({
  randomUUID: () => '8d78f65e-8385-4b8b-8ea1-ccf985a4a191',
}));
jest.mock('../src/services/sentryTelemetry', () => ({
  captureSentryDiagnostic: jest.fn(),
  requestCorrelationFor: (_error: Error, supplied: Record<string, string>) => ({
    endpoint: supplied.endpoint ? `/${supplied.endpoint}` : undefined,
    requestId: supplied.requestId,
  }),
}));

describe('operational telemetry contract', () => {
  const previousAdapter = axios.defaults.adapter;
  afterAll(() => {
    axios.defaults.adapter = previousAdapter;
  });

  beforeEach(() => {
    jest.clearAllMocks();
    axios.defaults.adapter = mockTransport;
  });

  it('retires expired diagnostics without blocking a fresh error report', async () => {
    (globalThis as any).__DEV__ = false;
    await AsyncStorage.clear();
    const telemetry = require('../src/services/operationalTelemetry');
    const start = Date.now();
    const clock = jest.spyOn(serverClock, 'serverNowMs').mockReturnValue(start);
    mockTransport.mockRejectedValueOnce(new Error('offline'));
    try {
      await telemetry.reportClientError(new Error('old event'), {
        source: 'expiry_old',
      });
      expect(
        JSON.parse(
          (await AsyncStorage.getItem(telemetry.operationalTelemetryQueueKey))!,
        ),
      ).toHaveLength(1);
      mockTransport.mockClear();
      clock.mockReturnValue(start + 8 * 24 * 60 * 60 * 1000);
      await telemetry.flushOperationalTelemetry();
      expect(mockTransport).not.toHaveBeenCalled();
      await telemetry.reportClientError(new Error('fresh event'), {
        source: 'expiry_fresh',
      });
      expect(mockTransport).toHaveBeenCalledTimes(1);
      expect(
        JSON.parse(String(mockTransport.mock.calls[0][0].data)).screen_key,
      ).toBe('expiry_fresh');
    } finally {
      clock.mockRestore();
    }
  });

  it('sends only the allowlisted backend schema without free-form diagnostics', async () => {
    (globalThis as any).__DEV__ = false;
    const {reportClientError} = require('../src/services/operationalTelemetry');

    await reportClientError(
      new Error('payment_status_timeout user@example.com token=secret'),
      {source: 'coin_checkout'},
    );

    expect(mockTransport).toHaveBeenCalledTimes(1);
    const [request] = mockTransport.mock.calls[0];
    const payload = JSON.parse(String(request.data));

    expect(payload).toMatchObject({
      client_event_id: '8d78f65e-8385-4b8b-8ea1-ccf985a4a191',
      event_name: 'payment_flow_failure',
      severity: 'error',
      platform: 'android',
      os_major: 14,
      device_tier: 'unknown',
      screen_key: 'coin_checkout',
      error_code: 'PAYMENT_STATUS_TIMEOUT',
      error_fingerprint: expect.stringMatching(/^[a-f0-9]{64}$/),
    });
    expect(payload).not.toHaveProperty('message');
    expect(payload).not.toHaveProperty('stack');
    expect(payload).not.toHaveProperty('component_stack');
    expect(JSON.stringify(payload)).not.toContain('user@example.com');
    expect(JSON.stringify(payload)).not.toContain('secret');
  });

  it('sends a new diagnostic with the server-calibrated time', async () => {
    (globalThis as any).__DEV__ = false;
    const telemetry = require('../src/services/operationalTelemetry');
    const serverTime = Date.now() - 45 * 60_000;
    const clock = jest
      .spyOn(serverClock, 'serverNowMs')
      .mockReturnValue(serverTime);
    try {
      await telemetry.reportClientError(new Error('media timeout'), {
        source: 'clock_test',
      });
      const [request] = mockTransport.mock.calls[0];
      expect(JSON.parse(String(request.data)).occurred_at).toBe(
        new Date(serverTime).toISOString(),
      );
    } finally {
      clock.mockRestore();
    }
  });

  it('keeps a safe chat request correlation without recording prompt text', async () => {
    (globalThis as any).__DEV__ = false;
    const {reportClientError} = require('../src/services/operationalTelemetry');

    await reportClientError(new Error('ai_temporarily_unavailable'), {
      source: 'course_chat',
      endpoint: 'course-chat/turns',
      requestId: '1f87903b-6035-4d5d-bb12-c6f796a71f47',
    });

    expect(mockTransport).toHaveBeenCalledTimes(1);
    const [request] = mockTransport.mock.calls[0];
    const payload = JSON.parse(String(request.data));
    expect(payload).toMatchObject({
      event_name: 'course_chat_failure',
      screen_key: 'course_chat',
      error_code: 'AI_TEMPORARILY_UNAVAILABLE',
      endpoint: '/course-chat/turns',
      request_id: '1f87903b-6035-4d5d-bb12-c6f796a71f47',
    });
    expect(payload).not.toHaveProperty('message');
  });
  it.each([
    ['notification_response_cleanup', false, 'client_error'],
    ['portfolio_video_terminal_cleanup', false, 'client_error'],
    ['native_store_billing', false, 'payment_flow_failure'],
    ['video_primary', false, 'video_failure'],
    ['javascript', true, 'app_crash'],
  ] as const)(
    'classifies %s with fatal=%s as %s',
    async (source, fatal, event_name) => {
      (globalThis as any).__DEV__ = false;
      const {
        reportClientError,
      } = require('../src/services/operationalTelemetry');
      await reportClientError(new Error('failed'), {source, fatal});
      expect(
        JSON.parse(String(mockTransport.mock.calls[0][0].data)),
      ).toMatchObject({
        event_name,
        severity: fatal ? 'fatal' : 'error',
      });
    },
  );

  it('retains a throttled diagnostic until the retry window', async () => {
    mockTransport.mockImplementationOnce(async config => ({
      status: 429,
      statusText: 'Too Many Requests',
      headers: {'retry-after': '60'},
      config,
      data: null,
    }));
    const telemetry = require('../src/services/operationalTelemetry');
    await telemetry.reportClientError(new Error('media_timeout'), {
      source: 'player',
    });
    const stored = await AsyncStorage.getItem(
      telemetry.operationalTelemetryQueueKey,
    );
    expect(JSON.parse(stored ?? '[]')).toEqual(
      expect.arrayContaining([expect.objectContaining({attempts: 1})]),
    );
    await telemetry.flushOperationalTelemetry();
    expect(mockTransport).toHaveBeenCalledTimes(1);
  });
});
