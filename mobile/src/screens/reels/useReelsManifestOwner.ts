import {createSingleFlight} from '../../utils/singleFlight';
import {LRUCache} from 'lru-cache';
import {useCallback, useEffect, useMemo, useRef, useState} from 'react';
import type {Dispatch, MutableRefObject, SetStateAction} from 'react';
import {Platform} from 'react-native';

import {
  manifestRefreshDelayMs,
  scheduledManifestRefreshDelayMs,
} from '../../components/VideoPlayer/playbackTelemetry';
import type {
  CourseFeedItem,
  CourseLearningData,
  CourseReel,
} from '../../components/VideoPlayer/types';
import {usePlaybackManifest} from './usePlaybackManifest';
import {serverNowMs} from '../../utils/serverClock';

type Params = {
  activeReel: MutableRefObject<CourseReel | undefined>;
  appIsActive: boolean;
  closeReplacedSession: (reel: CourseReel, sessionId: string) => void;
  course: CourseLearningData | null;
  courseRef: MutableRefObject<CourseLearningData | null>;
  currentIndex: number;
  currentReel?: CourseReel;
  dataSaver: boolean;
  feedItems: CourseFeedItem[];
  interactionLocked: boolean;
  isScreenFocused: boolean;
  mounted: MutableRefObject<boolean>;
  onCourseAccessLost?: () => void;
  onCourseRevisionChanged: () => void;
  ownerGeneration: MutableRefObject<number>;
  playbackPreferencesReady: boolean;
  revisionReloadPending: MutableRefObject<boolean>;
  scopeKey: string;
  serverSession: boolean | null;
  setCourse: Dispatch<SetStateAction<CourseLearningData | null>>;
  sessionsClosed: MutableRefObject<Pick<Set<string>, 'has'>>;
};

/**
 * The single owner of signed playback manifests. Visible acquisition,
 * scheduled renewal and adjacent preloading share one flight/version ledger.
 */
export const useReelsManifestOwner = ({
  activeReel,
  appIsActive,
  closeReplacedSession,
  course,
  courseRef,
  currentIndex,
  currentReel,
  dataSaver,
  feedItems,
  interactionLocked,
  isScreenFocused,
  mounted,
  onCourseAccessLost,
  onCourseRevisionChanged,
  ownerGeneration,
  playbackPreferencesReady,
  revisionReloadPending,
  scopeKey,
  serverSession,
  setCourse,
  sessionsClosed,
}: Params) => {
  const [manifestNotice, setConnectionNote] = useState('');
  useEffect(() => {
    setConnectionNote('');
  }, [scopeKey, currentReel?.lessonId]);
  const flights = useRef(createSingleFlight<void>());
  const versions = useRef<Record<string, number>>({});
  const retries = useRef<Record<string, number>>({});
  const scheduledRefreshes = useRef(new LRUCache<string, true>({max: 64}));
  const playbackActive = useRef(false);
  const [refreshNonce, setRefreshNonce] = useState(0);
  const [pendingRetry, setPendingRetry] = useState<{
    action: () => void;
    dueAt: number;
  } | null>(null);
  const visibleSourceActive =
    isScreenFocused && appIsActive && !interactionLocked;
  const scheduleRetry = useCallback((action: () => void, delayMs: number) => {
    setPendingRetry({action, dueAt: serverNowMs() + delayMs});
  }, []);

  useEffect(() => {
    flights.current.cache.clear?.();
    versions.current = {};
    retries.current = {};
    scheduledRefreshes.current.clear();
    setRefreshNonce(0);
    setPendingRetry(null);
  }, [scopeKey]);

  playbackActive.current = visibleSourceActive;
  useEffect(() => {
    if (!visibleSourceActive || !pendingRetry) return;

    // Pausing the player stops the timer without losing a pending renewal.
    const timer = setTimeout(() => {
      if (!playbackActive.current) return;
      setPendingRetry(current => (current === pendingRetry ? null : current));
      pendingRetry.action();
    }, Math.max(0, pendingRetry.dueAt - serverNowMs()));
    return () => clearTimeout(timer);
  }, [pendingRetry, visibleSourceActive]);

  const refs = useMemo(
    () => ({
      activeReel,
      course: courseRef,
      flights,
      mounted,
      ownerGeneration,
      playbackActive,
      retries,
      revisionReloadPending,
      versions,
    }),
    [activeReel, courseRef, mounted, ownerGeneration, revisionReloadPending],
  );

  const requestPlaybackManifest = usePlaybackManifest({
    closeReplacedSession,
    courseId: course?.id,
    dataSaver,
    onCourseAccessLost,
    onCourseRevisionChanged,
    playbackPreferencesReady,
    refs,
    scheduleDelayedAction: scheduleRetry,
    serverSession,
    setConnectionNote,
    setCourse,
    setManifestRefreshNonce: setRefreshNonce,
  });

  useEffect(() => {
    if (!currentReel || !visibleSourceActive) return;

    const sessionId = currentReel.playbackSessionId;
    const sessionWasClosed = Boolean(
      sessionId && sessionsClosed.current.has(sessionId),
    );
    const sourceExpired =
      Boolean(sessionId) &&
      manifestRefreshDelayMs(currentReel.playbackExpiresAt) === 0;
    if (!sessionId || sessionWasClosed || sourceExpired) {
      void requestPlaybackManifest(currentReel, sessionId, !sessionWasClosed);
    }
  }, [
    currentReel,
    refreshNonce,
    requestPlaybackManifest,
    sessionsClosed,
    visibleSourceActive,
  ]);

  useEffect(() => {
    if (!currentReel?.playbackSessionId || !isScreenFocused || !appIsActive) {
      return;
    }
    const delay = scheduledManifestRefreshDelayMs(
      currentReel.playbackRefreshAfter,
      currentReel.playbackExpiresAt,
    );
    if (delay === null) return;
    const expectedSessionId = currentReel.playbackSessionId;
    const refreshKey = [
      expectedSessionId,
      currentReel.playbackRefreshAfter || currentReel.playbackExpiresAt || '',
      refreshNonce,
    ].join(':');
    if (scheduledRefreshes.current.has(refreshKey)) return;
    const timer = setTimeout(() => {
      scheduledRefreshes.current.set(refreshKey, true);
      void requestPlaybackManifest(currentReel, expectedSessionId);
    }, delay);
    return () => clearTimeout(timer);
  }, [
    appIsActive,
    currentReel,
    isScreenFocused,
    refreshNonce,
    requestPlaybackManifest,
  ]);

  const canPreloadAdjacentSource = visibleSourceActive && !dataSaver;
  const androidApiLevel = Number(Platform.Version);
  const canPreloadAdjacentVideo =
    canPreloadAdjacentSource &&
    (Platform.OS !== 'android' ||
      !Number.isFinite(androidApiLevel) ||
      androidApiLevel >= 26);

  useEffect(() => {
    if (!canPreloadAdjacentSource || serverSession !== true) return;
    // Acquire the adjacent authorized sources alongside the current one.
    // Waiting for the current response made rapid swipes start another serial
    // network chain. Android prepares samples without an adjacent decoder;
    // other platforms retain the existing bounded next-player preparation.
    for (const nextItem of [
      feedItems[currentIndex + 1],
      feedItems[currentIndex - 1],
    ]) {
      if (nextItem?.type !== 'reel' || nextItem.reel.isLocked) continue;
      const sessionId = nextItem.reel.playbackSessionId;
      const sessionClosed = Boolean(
        sessionId && sessionsClosed.current.has(sessionId),
      );
      const sourceExpired =
        Boolean(sessionId) &&
        manifestRefreshDelayMs(nextItem.reel.playbackExpiresAt) === 0;
      if (
        sessionId &&
        !sessionClosed &&
        !sourceExpired &&
        nextItem.reel.videoUrl.trim()
      ) {
        continue;
      }
      void requestPlaybackManifest(nextItem.reel, sessionId, !sessionClosed);
    }
  }, [
    canPreloadAdjacentSource,
    currentIndex,
    feedItems,
    refreshNonce,
    requestPlaybackManifest,
    serverSession,
    sessionsClosed,
  ]);

  const refreshSources = useCallback(
    () => setRefreshNonce(value => value + 1),
    [],
  );
  const invalidateManifests = useCallback(() => {
    Object.keys(versions.current).forEach(key => {
      versions.current[key] = (versions.current[key] || 0) + 1;
    });
    retries.current = {};
    scheduledRefreshes.current.clear();
    flights.current.cache.clear?.();
    setPendingRetry(null);
  }, []);

  return {
    manifestNotice,
    canPreloadAdjacentVideo,
    invalidateManifests,
    refreshSources,
    requestPlaybackManifest,
  };
};
