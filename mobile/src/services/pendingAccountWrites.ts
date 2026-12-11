import {z} from 'zod';
import omitBy from 'lodash/omitBy';
import {reminderHours} from '../config/learningReminder';
import {isStoredQuality} from '../config/playbackQuality';
import playbackSpeeds from '../config/contracts/playback_speeds.json';
import {MARKETING_NOTIFICATIONS_KEY} from './guestStorageKeys';
import {serverNowMs} from '../utils/serverClock';
import {
  AsyncKeys,
  accountScopedStorageKey,
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  extractApiToken,
  getItem,
  saveItem,
  type AccountSessionBoundary,
} from './accountStorage';
import {
  clearWatchHistory,
  updatePlaybackPreferences,
  updatePrivacyPreferences,
  updateNotificationStatus,
} from './roknApi';
import {createKeyedAsyncQueue} from '../utils/keyedAsyncQueue';
import {REMINDER_HOUR_KEY, setSmartReminderHour} from './smartReminders';
import {WATCH_HISTORY_ENABLED_KEY} from './learningPlayerState';
import {
  markPlaybackPreferenceMutation,
  markPrivacyPreferenceMutation,
  withAccountPreferenceWrite,
} from './accountPreferenceWrites';
import {
  createDurableOutbox,
  type DurableOutboxDelivery,
  type DurableOutboxItem,
} from './durableOutbox';

export {MARKETING_NOTIFICATIONS_KEY} from './guestStorageKeys';

/**
 * Keep one pending edit per account and preference kind across restarts.
 * Each edit gets a new generation so a late acknowledgement for A cannot
 * retire the newer A after an A -> B -> A sequence.
 */

export type PendingPrivacyPreferences = {
  watchHistoryEnabled?: boolean;
  marketingNotificationsEnabled?: boolean;
  learningReminderHour?: number;
  learningReminderTimezone?: string;
};

export type PlaybackPreferencePatch = {
  videoQualityPreference?: string;
  playbackSpeed?: number;
};

type AccountWrite =
  | {kind: 'privacy_preferences'; patch: PendingPrivacyPreferences}
  | {kind: 'playback_preferences'; patch: PlaybackPreferencePatch}
  | {kind: 'notifications_opt_out'}
  | {kind: 'watch_history_clear'; throughMs?: number};

const notificationsOptOut = 'notifications_opt_out';
const withNotificationStatusWrite = createKeyedAsyncQueue();

const playbackCacheFields = [
  ['videoQualityPreference', 'VIDEO_QUALITY'],
  ['playbackSpeed', 'VIDEO_PLAYBACK_SPEED'],
] as const;

const optionalBoolean = z.boolean().optional().catch(undefined);
const privacyPatch = z.object({
  watchHistoryEnabled: optionalBoolean,
  marketingNotificationsEnabled: optionalBoolean,
  learningReminderHour: z.number().refine(hour => reminderHours.includes(hour)).optional().catch(undefined),
  learningReminderTimezone: z.string().trim().min(1).optional().catch(undefined),
}).transform(({learningReminderHour, learningReminderTimezone, ...preferences}) => ({
  ...omitBy(preferences, value => value === undefined),
  ...(learningReminderHour !== undefined && learningReminderTimezone
    ? {learningReminderHour, learningReminderTimezone} : {}),
})).catch({});

const playbackPatch = z.object({
  videoQualityPreference: z.string().refine(isStoredQuality).optional().catch(undefined),
  playbackSpeed: z.number().refine(speed => playbackSpeeds.includes(speed)).optional().catch(undefined),
}).transform(patch => omitBy(patch, value => value === undefined)).catch({});

const validPrivacyPatch = (value: unknown): PendingPrivacyPreferences => privacyPatch.parse(value);
const validPlaybackPatch = (value: unknown): PlaybackPreferencePatch => playbackPatch.parse(value);

const storedWrite = z.discriminatedUnion('kind', [
  z.object({kind: z.literal(notificationsOptOut)}),
  z.object({kind: z.literal('watch_history_clear'), throughMs: z.int().optional().catch(undefined)}),
  z.object({kind: z.literal('privacy_preferences'), patch: privacyPatch}),
  z.object({kind: z.literal('playback_preferences'), patch: playbackPatch}),
]).refine(write => !('patch' in write) || Object.keys(write.patch).length > 0);

const decodeWrite = (value: unknown): AccountWrite | null => storedWrite.safeParse(value).data ?? null;

const privacyPatchOf = (write: AccountWrite) =>
  write.kind === 'privacy_preferences' ? write.patch : null;
const playbackPatchOf = (write: AccountWrite) =>
  write.kind === 'playback_preferences' ? write.patch : null;

export const accountWritesOutbox = createDurableOutbox<AccountWrite>({
  namespace: '@rokn/account-writes/v1',
  accountScoped: true,
  maxItems: 8,
  ttlMs: 90 * 24 * 60 * 60 * 1000,
  backoff: {baseMs: 5_000, maxMs: 30 * 60 * 1000},
  decode: decodeWrite,
  // Each kind has its own endpoint: one failing never holds back another.
  groupOf: write => write.kind,
  coalesce: (previous, next) =>
    'patch' in previous && 'patch' in next && previous.kind === next.kind
      ? ({kind: next.kind, patch: {...previous.patch, ...next.patch}} as AccountWrite)
      : next,
});

const mirrorPrivacyCache = async (
  patch: PendingPrivacyPreferences,
  boundary: AccountSessionBoundary,
): Promise<boolean> => {
  let complete = true;
  const fields = [
    ['watchHistoryEnabled', WATCH_HISTORY_ENABLED_KEY],
    ['marketingNotificationsEnabled', MARKETING_NOTIFICATIONS_KEY],
    ['learningReminderHour', REMINDER_HOUR_KEY],
  ] as const;
  for (const [field, cacheKey] of fields) {
    if (patch[field] === undefined) continue;
    const key = await accountScopedStorageKey(cacheKey, boundary);
    assertAccountSessionBoundary(boundary);
    if ((await getItem(key)) !== patch[field]) {
      assertAccountSessionBoundary(boundary);
      complete =
        (field === 'learningReminderHour'
          ? await setSmartReminderHour(patch.learningReminderHour!, boundary)
          : await saveItem(key, patch[field])) && complete;
    }
    assertAccountSessionBoundary(boundary);
  }
  return complete;
};

const mirrorPlaybackCache = async (
  patch: PlaybackPreferencePatch,
  boundary: AccountSessionBoundary,
): Promise<boolean> => {
  let complete = true;
  for (const [field, cacheKey] of playbackCacheFields) {
    if (patch[field] === undefined) continue;
    const key = await accountScopedStorageKey(cacheKey, boundary);
    assertAccountSessionBoundary(boundary);
    if ((await getItem(key)) !== patch[field]) {
      assertAccountSessionBoundary(boundary);
      complete = (await saveItem(key, patch[field])) && complete;
    }
    assertAccountSessionBoundary(boundary);
  }
  return complete;
};

const deliverAccountWrite =
  (boundary: AccountSessionBoundary) =>
  async (
    item: DurableOutboxItem<AccountWrite>,
  ): Promise<DurableOutboxDelivery<AccountWrite>> => {
    const write = item.payload;
    assertAccountSessionBoundary(boundary);
    if (write.kind === notificationsOptOut) {
      return withNotificationStatusWrite(
        boundary.scope,
        async (): Promise<DurableOutboxDelivery<AccountWrite>> => {
          assertAccountSessionBoundary(boundary);
          // A snapshot picked up before a newer opt-in may already be retired.
          const current = await accountWritesOutbox.get(item.id, {boundary});
          if (current?.generation !== item.generation) return {outcome: 'ack'};
          if ((await updateNotificationStatus(false, boundary)) !== false)
            return {outcome: 'keep'};
          assertAccountSessionBoundary(boundary);
          return {outcome: 'ack'};
        },
      );
    }
    if (write.kind === 'watch_history_clear') {
      const token = extractApiToken(await getItem(AsyncKeys.USER_DATA));
      assertAccountSessionBoundary(boundary);
      if (!token) return {outcome: 'keep'};
      await clearWatchHistory(boundary, write.throughMs ?? Date.parse(item.createdAt));
      assertAccountSessionBoundary(boundary);
      return {outcome: 'ack'};
    }
    if (write.kind === 'privacy_preferences') {
      await updatePrivacyPreferences(write.patch, boundary);
      assertAccountSessionBoundary(boundary);
      // A successful server write cannot retire the only durable local copy
      // if the optimistic cache write failed: repair it first.
      return {
        outcome: 'ack',
        commit: current =>
          mirrorPrivacyCache(privacyPatchOf(current.payload) ?? {}, boundary),
      };
    }
    await updatePlaybackPreferences(write.patch, boundary);
    assertAccountSessionBoundary(boundary);
    return {
      outcome: 'ack',
      commit: current =>
        mirrorPlaybackCache(playbackPatchOf(current.payload) ?? {}, boundary),
    };
  };

/**
 * Deliver every pending account write of this owner. Saves, foreground,
 * startup and reconnection are lifecycle triggers, so they do not wait for
 * the automatic backoff clock; HTTP never holds the preference write lock.
 */
export const flushAccountWrites = async (
  boundary: AccountSessionBoundary,
  {afterCurrent = false}: {afterCurrent?: boolean} = {},
): Promise<void> => {
  assertAccountSessionBoundary(boundary);
  if (boundary.scope.startsWith('guest-')) return;
  await accountWritesOutbox.flush({
    boundary,
    afterCurrent,
    ignoreBackoff: true,
    deliver: deliverAccountWrite(boundary),
  });
};

/** Retry every durable account preference write without opening permission UI. */
export const flushPendingAccountWrites = async (): Promise<void> => {
  const boundary = await captureAccountSessionBoundary();
  await flushAccountWrites(boundary, {afterCurrent: true});
};

/** Opt-out can finish offline; opt-in still requires a confirmed server write. */
export const saveAccountNotificationStatus = async (
  enabled: boolean,
  boundary: AccountSessionBoundary,
): Promise<void> => {
  await withNotificationStatusWrite(boundary.scope, async () => {
    assertAccountSessionBoundary(boundary);
    if (enabled) {
      if ((await updateNotificationStatus(true, boundary)) !== true)
        throw new Error('SETTINGS_REMOTE_WRITE_FAILED');
      assertAccountSessionBoundary(boundary);
      await accountWritesOutbox.remove(notificationsOptOut, {boundary});
      return;
    }
    await accountWritesOutbox.enqueue(
      notificationsOptOut,
      {kind: notificationsOptOut},
      {boundary},
    );
  });
  assertAccountSessionBoundary(boundary);
  if (!enabled)
    void flushAccountWrites(boundary, {afterCurrent: true}).catch(
      () => undefined,
    );
};

const pendingWrite = async (
  kind: AccountWrite['kind'],
  boundary: AccountSessionBoundary,
) => {
  const item = await accountWritesOutbox.get(kind, {boundary});
  assertAccountSessionBoundary(boundary);
  return item?.payload ?? null;
};

export const readPendingPrivacyPreferences = async (
  ownerBoundary?: AccountSessionBoundary,
): Promise<PendingPrivacyPreferences> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  const write = await pendingWrite('privacy_preferences', boundary);
  return (write && privacyPatchOf(write)) ?? {};
};

export const readPendingPlaybackPreferences = async (
  boundary: AccountSessionBoundary,
): Promise<PlaybackPreferencePatch> => {
  const write = await pendingWrite('playback_preferences', boundary);
  return (write && playbackPatchOf(write)) ?? {};
};

/** Persist intent before optimistic cache writes; do not await connectivity. */
export const queuePendingPrivacyPreferences = async (
  patch: PendingPrivacyPreferences,
  ownerBoundary?: AccountSessionBoundary,
): Promise<void> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(boundary);
  const normalized = validPrivacyPatch(patch);
  if (Object.keys(normalized).length !== Object.keys(patch).length)
    throw new Error('ACCOUNT_PREFERENCE_INVALID');
  if (normalized.watchHistoryEnabled !== undefined)
    markPrivacyPreferenceMutation(boundary, 'watchHistory');
  if (normalized.marketingNotificationsEnabled !== undefined)
    markPrivacyPreferenceMutation(boundary, 'marketing');
  if (normalized.learningReminderHour !== undefined)
    markPrivacyPreferenceMutation(boundary, 'reminder');
  // Settings and playback share this native preference write owner.
  await withAccountPreferenceWrite(boundary, async () => {
    if (!Object.keys(normalized).length) {
      const pending = await readPendingPrivacyPreferences(boundary);
      if (Object.keys(pending).length) {
        await mirrorPrivacyCache(pending, boundary);
      }
      return;
    }
    let stored: DurableOutboxItem<AccountWrite>;
    try {
      stored = await accountWritesOutbox.enqueue(
        'privacy_preferences',
        {kind: 'privacy_preferences', patch: normalized},
        {boundary},
      );
    } catch (error) {
      assertAccountSessionBoundary(boundary);
      throw Object.assign(new Error('DURABLE_ACCOUNT_WRITE_UNAVAILABLE'), {
        cause: error,
      });
    }
    assertAccountSessionBoundary(boundary);
    // The outbox stays authoritative if an optimistic cache mirror fails.
    try {
      await mirrorPrivacyCache(privacyPatchOf(stored.payload) ?? {}, boundary);
    } catch {
      // The accepted durable intent repairs a failed cache write later.
      assertAccountSessionBoundary(boundary);
    }
  });
  void flushAccountWrites(boundary, {afterCurrent: true}).catch(
    () => undefined,
  );
};

/** Persist intent before optimistic cache writes; do not await connectivity. */
export const savePlaybackPreferencePatch = async (
  patch: PlaybackPreferencePatch,
  boundary: AccountSessionBoundary,
): Promise<void> => {
  assertAccountSessionBoundary(boundary);
  const normalized = validPlaybackPatch(patch);
  if (
    Object.keys(normalized).length !== Object.keys(patch).length ||
    !Object.keys(normalized).length
  ) {
    throw new Error('PLAYBACK_PREFERENCE_INVALID');
  }
  if (normalized.videoQualityPreference !== undefined)
    markPlaybackPreferenceMutation(boundary, 'quality');
  if (normalized.playbackSpeed !== undefined)
    markPlaybackPreferenceMutation(boundary, 'speed');
  const authenticated = !boundary.scope.startsWith('guest-');
  await withAccountPreferenceWrite(boundary, async () => {
    if (authenticated) {
      try {
        await accountWritesOutbox.enqueue(
          'playback_preferences',
          {kind: 'playback_preferences', patch: normalized},
          {boundary},
        );
      } catch (error) {
        assertAccountSessionBoundary(boundary);
        throw Object.assign(new Error('SETTINGS_STORAGE_WRITE_FAILED'), {
          cause: error,
        });
      }
      assertAccountSessionBoundary(boundary);
    }
    for (const [field, key] of playbackCacheFields) {
      if (normalized[field] === undefined) continue;
      const storageKey = await accountScopedStorageKey(key, boundary);
      assertAccountSessionBoundary(boundary);
      const stored = await saveItem(storageKey, normalized[field]);
      assertAccountSessionBoundary(boundary);
      // Signed-in playback can recover from its outbox even if a cache write
      // fails. Guests have no server journal and must report the failure.
      if (!stored && !authenticated)
        throw new Error('SETTINGS_STORAGE_WRITE_FAILED');
    }
  });
  if (authenticated)
    void flushAccountWrites(boundary, {afterCurrent: true}).catch(
      () => undefined,
    );
};

/**
 * Clear the server watch history now; when that fails, keep the deletion
 * intent durable and replay it on the next lifecycle trigger.
 * Resolves true only when the server has accepted the deletion.
 */
export const requestWatchHistoryClear = async (
  boundary: AccountSessionBoundary,
  throughMs = Math.floor(serverNowMs()),
): Promise<boolean> => {
  assertAccountSessionBoundary(boundary);
  const write = await accountWritesOutbox.enqueue(
    'watch_history_clear',
    {kind: 'watch_history_clear', throughMs},
    {boundary},
  );
  const report = await accountWritesOutbox.flush({
    boundary,
    ids: [write.id],
    deliver: deliverAccountWrite(boundary),
    ignoreBackoff: true,
    afterCurrent: true,
  });
  assertAccountSessionBoundary(boundary);
  return !report.results.some(result => result.outcome !== 'ack');
};
