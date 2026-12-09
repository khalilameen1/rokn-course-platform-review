import AsyncStorage from '@react-native-async-storage/async-storage';
import * as serverClock from '../src/utils/serverClock';
import {publicRequest} from '../src/constants/api';
import {
  flushProductEvents,
  readQueuedProductEvents,
  trackProductEvent,
} from '../src/services/productAnalytics';

jest.mock('../src/constants/api', () => ({
  publicRequest: {post: jest.fn()},
}));

describe('product analytics', () => {
  beforeEach(async () => {
    jest.clearAllMocks();
    const uuids = jest.requireMock('expo-crypto').randomUUID as jest.Mock;
    let sequence = 0;
    uuids.mockImplementation(
      () => '00000000-0000-4000-8000-' + String(++sequence).padStart(12, '0'),
    );
    await AsyncStorage.clear();
  });

  it('sends a bounded structured event without free-form metadata', async () => {
    (publicRequest.post as jest.Mock).mockResolvedValue({
      data: {accepted: true},
    });

    await trackProductEvent({
      event_name: 'course_opened',
      screen_key: 'course_details',
      course_id: 12,
    });
    await flushProductEvents();

    expect(publicRequest.post).toHaveBeenCalledTimes(1);
    expect(publicRequest.post).toHaveBeenCalledWith(
      'product-events',
      {
        events: [
          expect.objectContaining({
            event_name: 'course_opened',
            course_id: 12,
            event_id: expect.stringMatching(/^[a-f0-9-]{36}$/),
          }),
        ],
      },
      {timeout: 6000},
    );
    expect(await readQueuedProductEvents()).toEqual([]);
  });

  it('uses server-calibrated time instead of the fast device clock', async () => {
    const serverTime = Date.now() - 45 * 60_000;
    const clock = jest
      .spyOn(serverClock, 'serverNowMs')
      .mockReturnValue(serverTime);
    try {
      await trackProductEvent({event_name: 'app_opened'});
      expect((await readQueuedProductEvents())[0].payload.occurred_at).toBe(
        new Date(serverTime).toISOString(),
      );
    } finally {
      clock.mockRestore();
    }
  });

  it('persists distinct native event IDs and keeps them when delivering the batch', async () => {
    await trackProductEvent({event_name: 'home_viewed', screen_key: 'home'});
    await trackProductEvent({event_name: 'home_viewed', screen_key: 'home'});
    const payloads = (await readQueuedProductEvents()).map(
      item => item.payload,
    );
    expect(new Set(payloads.map(event => event.event_id)).size).toBe(2);
    expect(new Set(payloads.map(event => event.session_key)).size).toBe(1);
    await flushProductEvents();
    expect(publicRequest.post).toHaveBeenCalledWith(
      'product-events',
      {events: payloads},
      {timeout: 6000},
    );
  });

  it('keeps the whole batch until the server allows another attempt', async () => {
    (publicRequest.post as jest.Mock).mockRejectedValueOnce({
      response: {status: 429, headers: {'retry-after': '60'}},
    });
    await trackProductEvent({event_name: 'home_viewed'});
    await trackProductEvent({event_name: 'search_submitted'});
    const before = Date.now();
    await flushProductEvents();
    const pending = await readQueuedProductEvents();
    expect(pending).toHaveLength(2);
    for (const item of pending)
      expect(Date.parse(item.nextAttemptAt)).toBeGreaterThanOrEqual(
        before + 60_000,
      );
    await flushProductEvents();
    expect(publicRequest.post).toHaveBeenCalledTimes(1);
  });

  it('keeps an event locally when the endpoint is unavailable', async () => {
    (publicRequest.post as jest.Mock).mockRejectedValue(new Error('offline'));

    await trackProductEvent({event_name: 'home_viewed', screen_key: 'home'});
    await flushProductEvents();

    const queued = await readQueuedProductEvents();
    expect(queued).toHaveLength(1);
    expect(queued[0].payload.event_name).toBe('home_viewed');
  });
  it('drops expired events while delivering recent events from the same queue', async () => {
    const start = Date.now();
    const clock = jest.spyOn(serverClock, 'serverNowMs').mockReturnValue(start);
    (publicRequest.post as jest.Mock).mockResolvedValue({
      data: {accepted: true},
    });
    try {
      await trackProductEvent({event_name: 'app_opened'});
      clock.mockReturnValue(start + 6 * 24 * 60 * 60 * 1000);
      await trackProductEvent({event_name: 'home_viewed'});
      clock.mockReturnValue(start + 8 * 24 * 60 * 60 * 1000);
      await flushProductEvents();
      expect(publicRequest.post).toHaveBeenCalledTimes(1);
      expect((publicRequest.post as jest.Mock).mock.calls[0][1].events).toEqual(
        [expect.objectContaining({event_name: 'home_viewed'})],
      );
      expect(await readQueuedProductEvents()).toEqual([]);
    } finally {
      clock.mockRestore();
    }
  });
});
