import {useCallback, useEffect, useRef, useState} from 'react';
import type {MutableRefObject} from 'react';
import {
  persistLocalPlaybackPosition,
  reportPlaybackSessionEvent,
} from '../../components/VideoPlayer/courseLearningApi';
import type {
  PlaybackPlayerEvent,
  PlaybackRuntimeMetrics,
} from '../../components/VideoPlayer/playbackTelemetry';
import type {CourseReel} from '../../components/VideoPlayer/types';
import {serverNowMs} from '../../utils/serverClock';

type Params = {
  courseId?: string;
  currentReel?: CourseReel;
  getPlaybackSpeed: () => number;
  isScreenFocused: boolean;
  mounted: MutableRefObject<boolean>;
  onSessionClosed: () => void;
  ownerGeneration: MutableRefObject<number>;
  scopeKey: string;
};

export const useReelsPlaybackRuntime = ({
  courseId,
  currentReel,
  getPlaybackSpeed,
  isScreenFocused,
  mounted,
  onSessionClosed,
  ownerGeneration,
  scopeKey,
}: Params) => {
  const [playingScope, setPlayingScope] = useState<string | null>(null);
  const positions = useRef<Record<string, number>>({});
  const lastPersisted = useRef<Record<string, number>>({});
  const completionSent = useRef(new Set<string>());
  const durations = useRef<Record<string, number>>({});
  const runtime = useRef<Record<string, PlaybackRuntimeMetrics>>({});
  const closedSessions = useRef(new Set<string>());
  const observations = useRef<
    Record<
      string,
      {sessionId?: string; positionSeconds: number; observedAtMs: number}
    >
  >({});
  const activeReel = useRef<CourseReel | undefined>(currentReel);
  activeReel.current = currentReel;

  useEffect(() => {
    setPlayingScope(null);
    positions.current = {};
    lastPersisted.current = {};
    completionSent.current.clear();
    durations.current = {};
    runtime.current = {};
    closedSessions.current.clear();
    observations.current = {};
  }, [scopeKey]);

  const renderedOwnerGeneration = ownerGeneration.current;
  const observeProgress = useCallback(
    (reel: CourseReel, positionSeconds: number) => {
      if (
        ownerGeneration.current !== renderedOwnerGeneration ||
        activeReel.current?.id !== reel.id ||
        activeReel.current.playbackSessionId !== reel.playbackSessionId
      ) {
        return;
      }
      observations.current[reel.id] = {
        sessionId: reel.playbackSessionId,
        positionSeconds,
        observedAtMs: Math.floor(serverNowMs()),
      };
    },
    [ownerGeneration, renderedOwnerGeneration],
  );
  const getObservation = useCallback((reel: CourseReel) => {
    const observation = observations.current[reel.id];
    return observation?.sessionId === reel.playbackSessionId
      ? observation
      : undefined;
  }, []);
  const handlePlaybackEvent = useCallback(
    (reel: CourseReel, event: PlaybackPlayerEvent) => {
      if (ownerGeneration.current !== renderedOwnerGeneration) return;

      if (
        event.eventType === 'start' &&
        activeReel.current?.id === reel.id &&
        activeReel.current.playbackSessionId === reel.playbackSessionId
      ) {
        setPlayingScope(scopeKey);
      }
      const stopped = event.eventType === 'stop';
      const observation =
        stopped || event.eventType === 'pause' ? getObservation(reel) : undefined;

      if (event.durationSeconds && event.durationSeconds > 0) {
        durations.current[reel.id] = event.durationSeconds;
      }
      if (courseId && (!stopped || observation)) {
        const positionSeconds =
          observation?.positionSeconds ?? event.positionSeconds;
        positions.current[`${courseId}:${reel.id}`] = positionSeconds;
        if (observation || event.eventType === 'seek') {
          void persistLocalPlaybackPosition(
            courseId,
            reel.id,
            positionSeconds,
            undefined,
            observation?.observedAtMs,
          ).catch(() => undefined);
        }
      }
      runtime.current[reel.id] = {
        effectiveQuality: event.effectiveQuality,
        effectiveBitrateKbps: event.effectiveBitrateKbps,
        recoveryCount: event.recoveryCount,
        bufferCount: event.bufferCount,
        bufferDurationMs: event.bufferDurationMs,
        startupLatencyMs: event.startupLatencyMs,
        diagnostics: event.diagnostics,
      };

      // Position and local resume do not depend on a telemetry session. Public
      // previews can still be resumed even when no signed session was issued.
      if (!reel.playbackSessionId) return;
      if (
        stopped ||
        (event.eventType === 'error' && event.endReason)
      ) {
        const wasAlreadyClosed = closedSessions.current.has(
          reel.playbackSessionId,
        );
        closedSessions.current.add(reel.playbackSessionId);
        while (closedSessions.current.size > 64) {
          const oldest = closedSessions.current.values().next().value;
          if (typeof oldest !== 'string') break;
          closedSessions.current.delete(oldest);
        }
        if (
          !wasAlreadyClosed &&
          event.endReason !== 'replaced' &&
          mounted.current &&
          isScreenFocused
        ) {
          onSessionClosed();
        }
      }
      // The decoder may still be loading or seeking. Closing an unused
      // player must not write its start or seek target as a watch sample.
      if (stopped && !observation) return;
      void reportPlaybackSessionEvent({
        lessonId: reel.lessonId,
        playbackSessionId: reel.playbackSessionId,
        playbackRate: getPlaybackSpeed(),
        ...event,
        ...(observation && {
          positionSeconds: observation.positionSeconds,
          observedAtMs: observation.observedAtMs,
        }),
      });
    },
    [
      courseId,
      getObservation,
      getPlaybackSpeed,
      isScreenFocused,
      mounted,
      onSessionClosed,
      ownerGeneration,
      renderedOwnerGeneration,
      scopeKey,
    ],
  );

  const closeReplacedSession = useCallback(
    (reel: CourseReel, sessionId: string) => {
      const previous = {...reel, playbackSessionId: sessionId};
      const observation = getObservation(previous);
      if (!observation || closedSessions.current.has(sessionId)) return;

      handlePlaybackEvent(previous, {
        ...runtime.current[reel.id],
        eventType: 'stop',
        endReason: 'replaced',
        positionSeconds: observation.positionSeconds,
        durationSeconds: durations.current[reel.id],
        recoveryCount: runtime.current[reel.id]?.recoveryCount ?? 0,
      });
    },
    [getObservation, handlePlaybackEvent],
  );

  const handlePlaybackMetrics = useCallback(
    (reel: CourseReel, metrics: PlaybackRuntimeMetrics) => {
      if (ownerGeneration.current !== renderedOwnerGeneration) return;
      runtime.current[reel.id] = metrics;
    },
    [ownerGeneration, renderedOwnerGeneration],
  );

  const reportBackground = useCallback(() => {
    if (ownerGeneration.current !== renderedOwnerGeneration) return;
    const reel = activeReel.current;
    const observation = reel && getObservation(reel);
    // The UI also keeps resume targets loaded from disk and from My Corner.
    // Backgrounding a reel before it plays cannot turn those into new samples.
    if (
      !courseId ||
      !isScreenFocused ||
      !reel ||
      !observation
    ) {
      return;
    }
    const {positionSeconds, observedAtMs} = observation;
    void persistLocalPlaybackPosition(
      courseId,
      reel.id,
      positionSeconds,
      undefined,
      observedAtMs,
    ).catch(() => undefined);
    if (
      !reel.playbackSessionId ||
      closedSessions.current.has(reel.playbackSessionId)
    ) {
      return;
    }
    void reportPlaybackSessionEvent({
      lessonId: reel.lessonId,
      playbackSessionId: reel.playbackSessionId,
      eventType: 'background',
      endReason: 'app_closed',
      positionSeconds,
      observedAtMs,
      durationSeconds: durations.current[reel.id],
      playbackRate: getPlaybackSpeed(),
      ...runtime.current[reel.id],
    });
  }, [
    courseId,
    getObservation,
    getPlaybackSpeed,
    isScreenFocused,
    ownerGeneration,
    renderedOwnerGeneration,
  ]);

  return {
    activeReel,
    closeReplacedSession,
    playbackStarted: playingScope === scopeKey,
    closedSessions,
    completionSent,
    durations,
    handlePlaybackEvent,
    handlePlaybackMetrics,
    lastPersisted,
    observeProgress,
    positions,
    reportBackground,
    runtime,
  };
};
