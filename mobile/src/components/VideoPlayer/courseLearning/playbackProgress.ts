import {serverNowMs} from '../../../utils/serverClock';
import {AppState} from 'react-native';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  type AccountSessionBoundary,
} from '../../../services/accountStorage';
import {hasSession} from '../../../services/roknApi';
import {
  isWatchHistoryEnabled,
  updatePlayerStateForScope,
} from '../../../services/learningPlayerState';
import {
  playbackProgressOutbox,
  playbackEvidenceId,
  isTerminalWatchHistory,
  type PendingWatchHistory,
} from '../../../services/playbackProgressOutbox';
import type {DurableOutboxItem} from '../../../services/durableOutbox';
import {
  sanitizePlaybackDiagnostics,
  sanitizePlaybackErrorCode,
} from '../playbackTelemetry';
import {createKeyedAsyncQueue} from '../../../utils/keyedAsyncQueue';
import {
  nextPlaybackSequence,
  postPlaybackSample,
  restorePlaybackSequence,
  type PlaybackEvidenceContext,
  type PlaybackSessionEvent,
} from './playbackSession';

/**
 * Watch evidence: the newest sample per session rides the durable outbox
 * (services/playbackProgressOutbox). This module owns sampling and the
 * 30-second heartbeat throttle; the engine owns storage and the retry clock.
 */
const WATCH_HISTORY_SYNC_INTERVAL_MS = 30_000;
const replayFlights = new Map<string, Promise<void>>();
const watchHistoryTimers = new Map<string, ReturnType<typeof setTimeout>>();
const watchHistoryFlights = new Map<string, Promise<boolean>>();
const watchHistoryLastSyncedAt = new Map<string, number>();
const MAX_RECENT_WATCH_SYNC_KEYS = 128;
let playbackRuntimeGeneration = 0;
// Reserve enqueue order synchronously, before account/storage awaits. This
// queue owns only write ordering, never network waits or a second retry clock.
const evidenceWrites = createKeyedAsyncQueue();
const closedSessions = new Set<string>();
const evidenceWriteKey = (
  generation: number,
  lessonId: string,
  sessionId?: string,
) => `${generation}:${sessionId || lessonId}`;

const assertWatchHistoryOwner = (
  generation: number,
  boundary: AccountSessionBoundary,
) => {
  if (generation !== playbackRuntimeGeneration) {
    throw new Error('ACCOUNT_SESSION_CHANGED');
  }
  assertAccountSessionBoundary(boundary);
};

const ownedBy = (generation: number, boundary: AccountSessionBoundary) => {
  try {
    assertWatchHistoryOwner(generation, boundary);
    return true;
  } catch {
    return false;
  }
};

const sampleBody = (pending: PendingWatchHistory) => ({
  lesson_id: pending.lessonId,
  position_seconds: pending.positionSeconds,
  ...(pending.observedAtMs ? {observed_at_ms: pending.observedAtMs} : {}),
  ...(pending.checkpoints?.length ? {checkpoints: pending.checkpoints} : {}),
  ...(pending.seekDiscontinuity ? {seek_discontinuity: true} : {}),
  ...(pending.durationSeconds && pending.durationSeconds > 0
    ? {duration_seconds: pending.durationSeconds}
    : {}),
  is_completed: pending.completed,
  ...(pending.playbackSessionId
    ? {playback_session_id: pending.playbackSessionId}
    : {}),
  ...(pending.sequence ? {sequence: pending.sequence} : {}),
  ...(pending.effectiveQuality
    ? {effective_quality: pending.effectiveQuality}
    : {}),
  ...(pending.effectiveBitrateKbps
    ? {effective_bitrate_kbps: pending.effectiveBitrateKbps}
    : {}),
  ...(pending.playbackRate ? {playback_rate: pending.playbackRate} : {}),
  ...(Number.isFinite(pending.recoveryCount)
    ? {recovery_count: pending.recoveryCount}
    : {}),
  ...(Number.isFinite(pending.bufferCount)
    ? {buffer_count: pending.bufferCount}
    : {}),
  ...(Number.isFinite(pending.bufferDurationMs)
    ? {buffer_duration_ms: pending.bufferDurationMs}
    : {}),
  ...(Number.isFinite(pending.startupLatencyMs)
    ? {startup_latency_ms: pending.startupLatencyMs}
    : {}),
  event_type:
    pending.eventType || (pending.completed ? 'complete' : 'heartbeat'),
  ...(pending.endReason ? {end_reason: pending.endReason} : {}),
  ...(pending.errorCode ? {error_code: pending.errorCode} : {}),
  ...(pending.eventType === 'error' && pending.endReason
    ? {is_terminal: true}
    : {}),
  ...(pending.diagnostics ? {diagnostics: pending.diagnostics} : {}),
});

const deliverSample =
  (boundary: AccountSessionBoundary) =>
  async (item: DurableOutboxItem<PendingWatchHistory>) => {
    await postPlaybackSample(
      item.payload.playbackSessionId,
      sampleBody(item.payload),
      boundary,
    );
    return 'ack' as const;
  };

const scheduleWatchHistoryFlush = (
  key: string,
  boundary: AccountSessionBoundary,
  generation: number,
  delay: number,
) => {
  const existing = watchHistoryTimers.get(key);
  if (existing) clearTimeout(existing);
  const timer = setTimeout(() => {
    watchHistoryTimers.delete(key);
    if (AppState.currentState !== 'active') return;
    void flushWatchHistoryEntry(key, boundary, generation, false);
  }, Math.max(0, delay));
  watchHistoryTimers.set(key, timer);
};

const rememberSync = (key: string) => {
  watchHistoryLastSyncedAt.set(key, Date.now());
  while (watchHistoryLastSyncedAt.size > MAX_RECENT_WATCH_SYNC_KEYS) {
    const oldest = watchHistoryLastSyncedAt.keys().next().value;
    if (typeof oldest !== 'string') break;
    watchHistoryLastSyncedAt.delete(oldest);
  }
};

/**
 * Keep only the newest sample and retry it on the engine's clock (never
 * sooner than the heartbeat interval). Playback never waits for this.
 */
const scheduleRemaining = async (
  key: string,
  lessonId: string,
  boundary: AccountSessionBoundary,
  generation: number,
) => {
  if (!ownedBy(generation, boundary) || watchHistoryTimers.has(key)) return;
  const pending = await playbackProgressOutbox
    .get(lessonId, {boundary})
    .catch(() => null);
  if (
    !pending ||
    !ownedBy(generation, boundary) ||
    watchHistoryTimers.has(key) ||
    watchHistoryFlights.has(key)
  ) {
    return;
  }
  const due = Math.max(
    Date.parse(pending.nextAttemptAt) - Date.now(),
    WATCH_HISTORY_SYNC_INTERVAL_MS -
      (Date.now() - (watchHistoryLastSyncedAt.get(key) || 0)),
    0,
  );
  scheduleWatchHistoryFlush(key, boundary, generation, due);
};

/** One flight per evidence id (lesson + session), independent of other sessions. */
const flushWatchHistoryEntry = (
  key: string,
  boundary: AccountSessionBoundary,
  generation: number,
  ignoreBackoff: boolean,
  completionDrain = false,
  candidate?: DurableOutboxItem<PendingWatchHistory>,
): Promise<boolean> => {
  const activeFlight = watchHistoryFlights.get(key);
  if (activeFlight) return activeFlight;
  if (!ownedBy(generation, boundary)) return Promise.resolve(false);
  const lessonId = key.slice(boundary.scope.length + 1);
  const timer = watchHistoryTimers.get(key);
  if (timer) clearTimeout(timer);
  watchHistoryTimers.delete(key);

  const flight: Promise<boolean> = playbackProgressOutbox
    .flush({
      boundary,
      ids: [lessonId],
      candidates: candidate ? [candidate] : undefined,
      ignoreBackoff,
      // Completion gates need the newest evidence, not whichever heartbeat
      // owned the request; heartbeats otherwise keep their 30 s throttle.
      redeliverSuperseded: completionDrain,
      // An accepted sample never waits for its native cleanup.
      awaitRetirement: false,
      deliver: deliverSample(boundary),
    })
    .then(report => {
      if (report.results.some(result => result.outcome === 'ack')) {
        rememberSync(key);
      }
      return report.results.every(result => result.outcome === 'ack');
    })
    .catch(() => false)
    .finally(() => {
      if (watchHistoryFlights.get(key) === flight) {
        watchHistoryFlights.delete(key);
      }
      void scheduleRemaining(key, lessonId, boundary, generation);
    });
  watchHistoryFlights.set(key, flight);
  return flight;
};

const enqueueWatchHistory = async (
  lessonId: number,
  seconds: number,
  durationSeconds: number | undefined,
  completed: boolean,
  context: PlaybackEvidenceContext | undefined,
  owner: AccountSessionBoundary,
  generation: number,
  observedAtMs: number,
  event?: PlaybackSessionEvent,
) => {
  assertWatchHistoryOwner(generation, owner);
  const id = playbackEvidenceId({
    lessonId,
    playbackSessionId: context?.playbackSessionId,
  });
  const key = `${owner.scope}:${id}`;
  if (context?.playbackSessionId && closedSessions.has(key)) return null;
  const pending = await playbackProgressOutbox.get(id, {boundary: owner});
  // Existing v2 entries used the lesson id. Replay them unchanged, but never
  // reuse their sequence when recording new evidence for the same session.
  const legacy =
    id === String(lessonId)
      ? null
      : await playbackProgressOutbox.get(String(lessonId), {boundary: owner});
  assertWatchHistoryOwner(generation, owner);
  for (const existing of [pending, legacy]) {
    if (
      context?.playbackSessionId &&
      existing?.payload.playbackSessionId === context.playbackSessionId
    ) {
      restorePlaybackSequence(
        context.playbackSessionId,
        owner.scope,
        existing.payload.sequence || 0,
      );
      if (isTerminalWatchHistory(existing.payload)) return null;
    }
  }
  const diagnostics = sanitizePlaybackDiagnostics(context?.diagnostics);
  const seekDiscontinuity = event?.eventType === 'seek';
  const eventType = seekDiscontinuity ? 'heartbeat' : event?.eventType;
  const next: PendingWatchHistory = {
    lessonId,
    observedAtMs,
    positionSeconds: Math.max(0, Math.floor(seconds)),
    ...(durationSeconds && durationSeconds > 0
      ? {durationSeconds: Math.floor(durationSeconds)}
      : {}),
    completed,
    ...(context?.playbackSessionId
      ? {
          playbackSessionId: context.playbackSessionId,
          sequence: nextPlaybackSequence(
            context.playbackSessionId,
            owner.scope,
          ),
        }
      : {}),
    ...(context?.effectiveQuality
      ? {effectiveQuality: context.effectiveQuality}
      : {}),
    ...(context?.effectiveBitrateKbps
      ? {
          effectiveBitrateKbps: Math.max(
            1,
            Math.min(100_000, Math.round(context.effectiveBitrateKbps)),
          ),
        }
      : {}),
    ...(context?.playbackRate ? {playbackRate: context.playbackRate} : {}),
    ...(Number.isFinite(context?.recoveryCount)
      ? {
          recoveryCount: Math.max(
            0,
            Math.min(20, Number(context?.recoveryCount)),
          ),
        }
      : {}),
    ...(Number.isFinite(context?.bufferCount)
      ? {bufferCount: Math.max(0, Math.min(500, Number(context?.bufferCount)))}
      : {}),
    ...(Number.isFinite(context?.bufferDurationMs)
      ? {
          bufferDurationMs: Math.max(
            0,
            Math.min(3_600_000, Math.round(Number(context?.bufferDurationMs))),
          ),
        }
      : {}),
    ...(Number.isFinite(context?.startupLatencyMs)
      ? {
          startupLatencyMs: Math.max(
            0,
            Math.min(120_000, Math.round(Number(context?.startupLatencyMs))),
          ),
        }
      : {}),
    eventType: completed ? 'complete' : eventType || 'heartbeat',
    ...(seekDiscontinuity ? {seekDiscontinuity: true} : {}),
    ...(event?.endReason ? {endReason: event.endReason} : {}),
    ...(sanitizePlaybackErrorCode(event?.errorCode)
      ? {errorCode: sanitizePlaybackErrorCode(event?.errorCode)}
      : {}),
    ...(diagnostics ? {diagnostics} : {}),
  };
  const item = await playbackProgressOutbox.enqueue(id, next, {
    boundary: owner,
  });
  if (!ownedBy(generation, owner)) {
    // A runtime reset (logout, token replacement) landed during the native
    // write. Retract only this exact generation; a newer runtime may already
    // have persisted a newer sample at the same id.
    await playbackProgressOutbox
      .remove(id, {boundary: owner, generation: item.generation})
      .catch(() => undefined);
    assertWatchHistoryOwner(generation, owner);
  }
  if (context?.playbackSessionId && isTerminalWatchHistory(item.payload)) {
    closedSessions.add(key);
    while (closedSessions.size > 256) {
      const oldest = closedSessions.values().next().value;
      if (!oldest) break;
      closedSessions.delete(oldest);
    }
  }
  return {key, item, owner, generation};
};

const flushQueuedSample = async (
  queued: Awaited<ReturnType<typeof enqueueWatchHistory>>,
  immediate = false,
) => {
  if (!queued) return false;
  const {key, item, owner, generation} = queued;
  const drain =
    immediate || item.payload.completed || isTerminalWatchHistory(item.payload);
  const elapsed = Date.now() - (watchHistoryLastSyncedAt.get(key) || 0);
  if (!drain && elapsed < WATCH_HISTORY_SYNC_INTERVAL_MS) {
    if (!watchHistoryTimers.has(key) && !watchHistoryFlights.has(key)) {
      scheduleWatchHistoryFlush(
        key,
        owner,
        generation,
        WATCH_HISTORY_SYNC_INTERVAL_MS - elapsed,
      );
    }
    return true;
  }
  const flushed = await flushWatchHistoryEntry(
    key,
    owner,
    generation,
    drain,
    drain,
  );
  // A completion that arrived while a heartbeat owned the request still has
  // to reach the server now: one bounded drain of the newest sample.
  if (drain && flushed) {
    return flushWatchHistoryEntry(key, owner, generation, true, true);
  }
  return flushed;
};

/** Lifecycle trigger: flush the newest sample of every pending session now. */
export const flushPendingPlaybackPositions = async () => {
  const generation = playbackRuntimeGeneration;
  let boundary: AccountSessionBoundary;
  try {
    boundary = await captureAccountSessionBoundary();
    assertWatchHistoryOwner(generation, boundary);
  } catch {
    return;
  }
  const key = `${generation}:${boundary.scope}:${boundary.epoch}`;
  const running = replayFlights.get(key);
  if (running) return running;
  const flight = replayPending(boundary, generation)
    .catch(() => undefined)
    .finally(() => replayFlights.delete(key));
  replayFlights.set(key, flight);
  return flight;
};

const replayPending = async (boundary: AccountSessionBoundary, generation: number) => {
  const pending = await playbackProgressOutbox.list({boundary});
  assertWatchHistoryOwner(generation, boundary);
  pending.forEach(item => {
    if (item.payload.playbackSessionId && item.payload.sequence) {
      restorePlaybackSequence(
        item.payload.playbackSessionId,
        boundary.scope,
        item.payload.sequence,
      );
    }
  });
  for (const item of pending) {
    if (!ownedBy(generation, boundary)) break;
    await flushWatchHistoryEntry(
      `${boundary.scope}:${item.id}`,
      boundary,
      generation,
      true,
      false,
      item,
    );
  }
};

export const retryPendingPlaybackPositions = async () => {
  if (!(await hasSession())) return;
  await flushPendingPlaybackPositions();
};

/** Persist the last rendered frame without emitting a second server sample. */
export const persistLocalPlaybackPosition = async (
  courseId: string,
  reelId: string,
  seconds: number,
  boundary?: AccountSessionBoundary,
  observedAtMs = Math.floor(serverNowMs()),
) => {
  const owner = boundary || (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(owner);
  if (!(await isWatchHistoryEnabled())) return;
  assertAccountSessionBoundary(owner);
  const historyKey = `${courseId}:${reelId}`;
  await updatePlayerStateForScope(
    owner.scope,
    state => {
      if (Date.parse(state.lastWatchedAt[historyKey] || '') > observedAtMs)
        return state;
      return {
        ...state,
        positions: {
          ...state.positions,
          [historyKey]: Math.max(0, Math.floor(seconds)),
        },
        lastWatchedAt: {
          ...state.lastWatchedAt,
          [historyKey]: new Date(observedAtMs).toISOString(),
        },
      };
    },
    owner,
  );
};

export const savePlaybackPosition = (
  courseId: string,
  reelId: string,
  seconds: number,
  lessonId?: string,
  durationSeconds?: number,
  completed = false,
  context?: PlaybackEvidenceContext,
): Promise<void> => {
  const generation = playbackRuntimeGeneration;
  const observedAtMs = Math.floor(serverNowMs());
  const boundary = captureAccountSessionBoundary();
  // Queue remote evidence before awaiting the independent local resume mirror.
  // A stop invoked next cannot overtake an earlier completion on slow storage.
  const queued = evidenceWrites(
    evidenceWriteKey(
      generation,
      lessonId || reelId,
      context?.playbackSessionId,
    ),
    async () => {
      const owner = await boundary;
      assertWatchHistoryOwner(generation, owner);
      const remoteLessonId = Number(lessonId);
      if (
        !lessonId ||
        !Number.isFinite(remoteLessonId) ||
        !(await hasSession())
      )
        return null;
      return enqueueWatchHistory(
        remoteLessonId,
        seconds,
        durationSeconds,
        completed,
        context,
        owner,
        generation,
        observedAtMs,
      );
    },
  );
  const local = boundary.then(owner => {
    assertWatchHistoryOwner(generation, owner);
    return persistLocalPlaybackPosition(
      courseId,
      reelId,
      seconds,
      owner,
      observedAtMs,
    );
  });
  return Promise.all([
    local,
    queued.then(sample => flushQueuedSample(sample)),
  ]).then(() => undefined);
};

export const reportPlaybackSessionEvent = async (
  event: PlaybackSessionEvent,
): Promise<boolean> => {
  const generation = playbackRuntimeGeneration;
  const observedAtMs = event.observedAtMs ?? Math.floor(serverNowMs());
  // Observe a failed capture immediately, even while an earlier native write
  // owns the queue. The lifecycle caller receives false, never an unhandled rejection.
  const boundary = captureAccountSessionBoundary().catch(() => null);
  // Use the same write-ahead queue as completion; lifecycle is not a second
  // direct HTTP path that can close a session before its evidence is durable.
  try {
    const queued = await evidenceWrites(
      evidenceWriteKey(generation, event.lessonId, event.playbackSessionId),
      async () => {
        const owner = await boundary;
        if (!owner) return null;
        assertWatchHistoryOwner(generation, owner);
        const lessonId = Number(event.lessonId);
        if (
          !event.playbackSessionId ||
          !Number.isFinite(lessonId) ||
          !(await hasSession())
        )
          return null;
        const duration = Number(event.durationSeconds);
        const position = Math.max(
          0,
          Math.floor(Number(event.positionSeconds) || 0),
        );
        return enqueueWatchHistory(
          lessonId,
          Number.isFinite(duration) && duration > 0
            ? Math.min(position, Math.floor(duration))
            : position,
          duration,
          event.completed === true || event.eventType === 'complete',
          event,
          owner,
          generation,
          observedAtMs,
          event,
        );
      },
    );
    return await flushQueuedSample(queued, true);
  } catch {
    return false;
  }
};

export const resetPlaybackProgressRuntime = () => {
  playbackRuntimeGeneration += 1;
  closedSessions.clear();
  watchHistoryTimers.forEach(timer => clearTimeout(timer));
  watchHistoryTimers.clear();
  watchHistoryFlights.clear();
  // Durable writes stay serialized by the outbox across a runtime reset; the
  // generation check keeps an old response from applying to the new owner.
  watchHistoryLastSyncedAt.clear();
};
