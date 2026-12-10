import {
  type ForwardedRef,
  useLayoutEffect,
  useCallback,
  useEffect,
  useImperativeHandle,
  useMemo,
  useRef,
  useState,
} from 'react';
import {Platform} from 'react-native';
import {VideoRef} from 'react-native-video';
import {CourseReel, VideoQuality} from '../types';
import {
  PlaybackPlayerEvent,
  PlaybackRuntimeMetrics,
} from '../playbackTelemetry';
import {createVideoEventHandlers} from './eventHandlers';
import {
  useAppActiveState,
  useAppForegroundState,
} from '../../../hooks/useAppActiveState';
import {usePlaybackInterruption} from './usePlaybackInterruption';
import {usePlaybackRecovery} from './usePlaybackRecovery';
import {usePlaybackStatus} from './usePlaybackStatus';
import {usePlaybackTelemetry} from './usePlaybackTelemetry';
import {useVideoSourceSelection} from './useVideoSourceSelection';
import {useVideoTimelineController} from './useVideoTimelineController';
import {useVideoZoom} from './useVideoZoom';
import {
  captionStyle,
  normalizeReportedTextTracks,
  selectCaptionTrack,
  setCaptionsEnabled,
  toSideloadedTextTracks,
  useCaptionsEnabled,
  type ReportedTextTrack,
} from './captions';
import {
  resolveResumePosition,
  resolveVideoPresentation,
  type VideoContentFrame,
} from './policy';

export interface VideoComponentHandle {
  seekTo: (seconds: number) => void;
}

export interface VideoComponentProps {
  data: CourseReel;
  nativePreloadOwner?: string;
  width: number;
  height: number;
  isVisible: boolean;
  playbackBlocked?: boolean;
  controlsHidden?: boolean;
  playbackSpeed?: number;
  selectedQuality?: VideoQuality;
  initialPosition?: number;
  bottomInset?: number;
  onProgress?: (currentTime: number, duration: number) => void;
  onComplete?: () => void;
  onRefreshSource?: () => void | Promise<void>;
  onPlaybackEvent?: (event: PlaybackPlayerEvent) => void;
  onPlaybackMetrics?: (metrics: PlaybackRuntimeMetrics) => void;
  /** The picture's band inside the frame when a landscape source is letterboxed. */
  onContentFrameChange?: (frame: VideoContentFrame | null) => void;
}

export const useVideoController = (
  {
    data,
    nativePreloadOwner,
    width,
    height,
    isVisible,
    playbackBlocked = false,
    controlsHidden = false,
    playbackSpeed = 1,
    selectedQuality = 'auto',
    initialPosition = 0,
    bottomInset = 0,
    onProgress,
    onComplete,
    onRefreshSource,
    onPlaybackEvent,
    onPlaybackMetrics,
    onContentFrameChange,
  }: VideoComponentProps,
  forwardedRef: ForwardedRef<VideoComponentHandle>,
) => {
  const videoRef = useRef<VideoRef>(null);
  const declaredDurationRef = useRef(
    Number.isFinite(Number(data.durationSeconds))
      ? Math.max(0, Number(data.durationSeconds))
      : 0,
  );
  const reelIdentityRef = useRef(data.id);
  const reelInitialPositionRef = useRef(initialPosition);
  const hasRestoredRef = useRef(false);
  const retryPositionRef = useRef<number | null>(null);
  const preferredQualityRef = useRef(selectedQuality);
  const recoveryAttemptsRef = useRef(0);
  const sameSourceRetryUsedRef = useRef(false);
  const deferredPreloadFailureRef = useRef(false);
  const diagnosticRequestRef = useRef(0);
  const playbackLifecycleGenerationRef = useRef(0);
  const manualRetryFlightRef = useRef<symbol | null>(null);
  const activePlayerOwnerRef = useRef<symbol | null>(null);
  const acceptsLearningEventsRef = useRef(false);
  const previousVisibleRef = useRef(isVisible);
  const previousManifestIdentityRef = useRef(
    `${data.playbackSessionId || 'local'}:${
      data.playbackManifestRevision || 0
    }`,
  );
  const stopOnRemovalRef = useRef<() => void>(() => undefined);
  const {
    currentTime,
    durationRef,
    lastPositionRef,
    finishScrub,
    pendingSeekRef,
    pendingSeekStartedAtRef,
    previewTime,
    seekBy,
    seekTo,
    setBufferedTime,
    setCurrentTime,
    setDuration,
    setPreviewTime,
    setTrackWidth,
    timeline,
    trackWidth,
  } = useVideoTimelineController({
    initialDuration: declaredDurationRef.current,
    initialPosition,
    videoRef,
  });
  const {
    bufferCountRef,
    bufferDurationMsRef,
    bufferingStartedAtRef,
    emitPlaybackEvent,
    hasStartedRef,
    isPlayingRef,
    loadStartedAtRef,
    publishRuntimeMetrics,
  } = usePlaybackTelemetry({
    durationRef,
    onPlaybackEvent,
    onPlaybackMetrics,
    positionRef: lastPositionRef,
    recoveryAttemptsRef,
  });
  const {
    error,
    failPlayback,
    failureKind,
    isBuffering,
    isLoaded,
    markStatusHealthy,
    recoveryMessage,
    resetStatus,
    setError,
    setFailureKind,
    setIsBuffering,
    setIsLoaded,
    setRecoveryMessage,
  } = usePlaybackStatus();
  const longBufferTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);
  const recoveryTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);
  const {
    activateQuality,
    adaptiveSource,
    effectiveQuality,
    remountSource,
    resetSource,
    retryKey,
    selectedVariantUri,
    selectedVideoTrack,
    source,
    sourceRefreshRequired,
    sourceType,
    unsupportedSource,
  } = useVideoSourceSelection({
    data,
    preferredQuality: selectedQuality,
  });
  const playerKey = `${data.id}:${data.playbackSessionId || 'local'}:${
    data.playbackManifestRevision || 0
  }:${effectiveQuality}:${retryKey}`;
  const windowIsActive = useAppActiveState();
  const appIsActive = useAppForegroundState();
  const previousAppActiveRef = useRef(appIsActive);
  const [nativeResume, setNativeResume] = useState<{
    owner: string;
    uri: string;
    positionMs: number;
  } | null>(() => {
    const duration = declaredDurationRef.current;
    // Only a prepared, signed HLS lesson has a reconciled duration when
    // mounting. Legacy links and previews still restore after native load.
    if (
      Platform.OS !== 'android' ||
      !data.playbackSessionId ||
      data.mediaStatus !== 'ready' ||
      data.playbackProtocol !== 'hls' ||
      data.isPreview ||
      duration <= 0
    )
      return null;
    const position = resolveResumePosition(initialPosition, duration, false);
    return position > 0
      ? {
          owner: playerKey,
          uri: source.uri,
          positionMs: Math.round(position * 1000),
        }
      : null;
  });
  const nativeStartPositionMs =
    nativeResume?.owner === playerKey && nativeResume.uri === source.uri
      ? nativeResume.positionMs
      : undefined;
  const needsCaptureCover = Platform.OS === 'ios' && !data.isPreview;
  const captureOwner = useMemo(
    () => (needsCaptureCover ? {reelId: data.id} : null),
    [data.id, needsCaptureCover],
  );
  const [capture, setCapture] = useState<{
    owner: NonNullable<typeof captureOwner>;
    active: boolean;
  } | null>(null);
  const onCaptureChange = useCallback(
    (active: boolean) => {
      if (!captureOwner) return;
      setCapture(previous =>
        previous?.owner === captureOwner && previous.active === active
          ? previous
          : {owner: captureOwner, active},
      );
    },
    [captureOwner],
  );
  const captureState =
    capture && capture.owner === captureOwner ? capture.active : null;
  const captureReady = !captureOwner || captureState !== null;
  const captureActive = captureState === true;
  const showPlayer = appIsActive && captureReady && !unsupportedSource;
  // A foreground remount gets a new decoder even when its source key is unchanged.
  const playerOwner = useMemo(
    () => (showPlayer ? Symbol(playerKey) : null),
    [playerKey, showPlayer],
  );
  useLayoutEffect(() => {
    activePlayerOwnerRef.current = playerOwner;
    return () => {
      activePlayerOwnerRef.current = null;
    };
  }, [playerOwner]);

  const playbackEligible =
    isVisible &&
    !playbackBlocked &&
    windowIsActive &&
    captureReady &&
    !captureActive;
  const {
    clearTransientInterruption,
    handleAudioBecomingNoisy,
    handleAudioFocusChanged,
    pauseAtEnd,
    pausedByUser,
    playbackPaused,
    togglePaused: togglePlaybackPaused,
  } = usePlaybackInterruption({
    emitPlaybackEvent,
    isPlayingRef,
    isVisible,
    playbackEligible,
  });

  const togglePaused = useCallback(() => {
    // An ended decoder does not restart from changing `paused` alone. Keep
    // autoplay/navigation owned by completion; only an explicit play tap
    // rewinds, and respect a seek the learner made after the reel ended.
    if (
      playbackPaused &&
      durationRef.current > 0 &&
      lastPositionRef.current >= durationRef.current
    ) {
      seekTo(0);
      setCurrentTime(0);
    }
    togglePlaybackPaused();
  }, [
    durationRef,
    lastPositionRef,
    playbackPaused,
    seekTo,
    setCurrentTime,
    togglePlaybackPaused,
  ]);

  useImperativeHandle(forwardedRef, () => ({seekTo}), [seekTo]);

  const clearPlaybackTimers = useCallback(() => {
    if (longBufferTimerRef.current) {
      clearTimeout(longBufferTimerRef.current);
      longBufferTimerRef.current = null;
    }
    if (recoveryTimerRef.current) {
      clearTimeout(recoveryTimerRef.current);
      recoveryTimerRef.current = null;
    }
  }, []);

  /**
   * Retires the current source generation: delayed recovery, diagnostics and
   * manual retries owned by it can no longer act, and the next generation
   * restores `resumeAt` once it loads. A controller owns exactly one reel:
   * VideoComponent keys it by reel id, so React itself resets reel-owned
   * state and refs when a recycled row receives another reel.
   */
  const retireSourceGeneration = useCallback(
    (resumeAt: number | null) => {
      playbackLifecycleGenerationRef.current += 1;
      diagnosticRequestRef.current += 1;
      manualRetryFlightRef.current = null;
      hasRestoredRef.current = false;
      retryPositionRef.current = resumeAt;
      clearPlaybackTimers();
    },
    [clearPlaybackTimers],
  );

  useEffect(() => {
    // Optional device state can finish after a paused adjacent decoder loads.
    // Adopt its resume hint before playback starts, not by rewinding a reel
    // that has played or replacing a seek already owned by the learner.
    if (
      hasStartedRef.current ||
      pendingSeekRef.current !== null ||
      lastPositionRef.current > 0 ||
      !Number.isFinite(initialPosition) ||
      initialPosition <= 0
    )
      return;
    reelInitialPositionRef.current = initialPosition;
    if (hasRestoredRef.current) seekTo(initialPosition);
  }, [
    data.id,
    initialPosition,
    hasStartedRef,
    lastPositionRef,
    pendingSeekRef,
    seekTo,
  ]);

  useEffect(() => {
    const manifestIdentity = `${data.playbackSessionId || 'local'}:${
      data.playbackManifestRevision || 0
    }`;
    const previousIdentity = previousManifestIdentityRef.current;
    if (previousIdentity && previousIdentity !== manifestIdentity) {
      // A fresh server manifest is a new authoritative source generation.
      // Do not carry a previous generation's emergency fallback, lowered
      // quality or delayed retry into it; doing so can leave a recovered
      // lesson permanently degraded even though the primary source is
      // healthy again. Preserve only the learner's playback position.
      retireSourceGeneration(lastPositionRef.current);
      isPlayingRef.current = false;
      deferredPreloadFailureRef.current = false;
      resetSource(preferredQualityRef.current);
      resetStatus();
    }
    previousManifestIdentityRef.current = manifestIdentity;
  }, [
    data.playbackManifestRevision,
    data.playbackSessionId,
    isPlayingRef,
    lastPositionRef,
    resetSource,
    resetStatus,
    retireSourceGeneration,
  ]);

  useEffect(() => {
    if (preferredQualityRef.current === selectedQuality) return;
    preferredQualityRef.current = selectedQuality;
    // A quality change replaces the source generation just like a renewed
    // Bunny manifest. Cancel recovery work owned by the previous variant;
    // otherwise its delayed remount can fire over the learner's new choice
    // and visibly reload the new source a second time.
    retireSourceGeneration(lastPositionRef.current);
    recoveryAttemptsRef.current = 0;
    sameSourceRetryUsedRef.current = false;
    resetSource(selectedQuality);
    resetStatus('جارٍ ضبط الجودة');
  }, [
    lastPositionRef,
    resetSource,
    resetStatus,
    retireSourceGeneration,
    selectedQuality,
  ]);

  acceptsLearningEventsRef.current = playbackEligible;

  useLayoutEffect(() => {
    if (!hasStartedRef.current) {
      loadStartedAtRef.current = playbackEligible ? Date.now() : null;
    }
  }, [hasStartedRef, loadStartedAtRef, playbackEligible]);

  useEffect(() => {
    if (!playbackEligible) {
      setPreviewTime(null);
      if (longBufferTimerRef.current) {
        clearTimeout(longBufferTimerRef.current);
        longBufferTimerRef.current = null;
      }
      if (bufferingStartedAtRef.current !== null) {
        bufferDurationMsRef.current += Math.max(
          0,
          Date.now() - bufferingStartedAtRef.current,
        );
        bufferingStartedAtRef.current = null;
      }
    } else if (deferredPreloadFailureRef.current) {
      deferredPreloadFailureRef.current = false;
      hasRestoredRef.current = false;
      retryPositionRef.current = lastPositionRef.current;
      setError(false);
      setIsBuffering(true);
      remountSource();
    }
  }, [
    bufferDurationMsRef,
    bufferingStartedAtRef,
    lastPositionRef,
    playbackEligible,
    remountSource,
    setError,
    setIsBuffering,
    setPreviewTime,
  ]);

  useEffect(() => {
    if (appIsActive === previousAppActiveRef.current) return;
    previousAppActiveRef.current = appIsActive;
    if (!appIsActive) {
      const position = lastPositionRef.current;
      // Media3 can prepare a fresh decoder at the measured playhead. Keep
      // that initial position fixed while this native source is mounted.
      setNativeResume(
        Platform.OS === 'android' &&
          hasRestoredRef.current &&
          position > 0 &&
          position < durationRef.current
          ? {
              owner: playerKey,
              uri: source.uri,
              positionMs: Math.round(position * 1000),
            }
          : null,
      );
      clearTransientInterruption();
      retireSourceGeneration(position);
      setIsLoaded(false);
      setIsBuffering(false);
      setPreviewTime(null);
    } else {
      setIsBuffering(true);
      setError(false);
      setFailureKind('source');
      setRecoveryMessage('');
    }
  }, [
    appIsActive,
    clearTransientInterruption,
    durationRef,
    lastPositionRef,
    playerKey,
    retireSourceGeneration,
    setError,
    setFailureKind,
    setIsBuffering,
    setIsLoaded,
    setPreviewTime,
    setRecoveryMessage,
    source.uri,
  ]);

  useEffect(
    () => () => {
      retireSourceGeneration(null);
      // Removal, including another reel arriving in a recycled row (which
      // remounts this keyed controller), closes the owner it left visible.
      if (previousVisibleRef.current) {
        previousVisibleRef.current = false;
        stopOnRemovalRef.current();
      }
    },
    [retireSourceGeneration],
  );

  const [naturalSize, setNaturalSize] = useState<{
    width: number;
    height: number;
    orientation?: string;
  } | null>(null);
  const [reportedTextTracks, setReportedTextTracks] = useState<
    ReportedTextTrack[]
  >([]);
  const captionsEnabled = useCaptionsEnabled();
  const textTracks = useMemo(
    () => toSideloadedTextTracks(data.captionTracks),
    [data.captionTracks],
  );
  const selectedTextTrack = useMemo(
    () =>
      selectCaptionTrack({
        enabled: captionsEnabled,
        reported: reportedTextTracks,
        sideloaded: data.captionTracks,
      }),
    [captionsEnabled, data.captionTracks, reportedTextTracks],
  );
  const captionsAvailable = selectedTextTrack !== undefined;
  // Keep one source object per real change: RNV re-resolves the native source
  // whenever this prop's identity changes.
  const playerSource = useMemo(
    () =>
      textTracks || nativePreloadOwner || nativeStartPositionMs !== undefined
        ? {
            ...source,
            ...(nativeStartPositionMs !== undefined
              ? {startPosition: nativeStartPositionMs}
              : {}),
            ...(textTracks ? {textTracks} : {}),
            ...(nativePreloadOwner
              ? {metadata: {title: data.title, description: nativePreloadOwner}}
              : {}),
          }
        : source,
    [data.title, nativePreloadOwner, nativeStartPositionMs, source, textTracks],
  );
  const subtitleStyle = useMemo(() => captionStyle(bottomInset), [bottomInset]);
  const toggleCaptions = useCallback(
    () => setCaptionsEnabled(!captionsEnabled),
    [captionsEnabled],
  );
  const presentation = useMemo(
    () =>
      resolveVideoPresentation({
        width,
        height,
        naturalHeight: naturalSize?.height,
        naturalOrientation: naturalSize?.orientation,
        naturalWidth: naturalSize?.width,
      }),
    [height, naturalSize, width],
  );
  const contentTop = presentation.contentFrame?.top;
  const contentBottom = presentation.contentFrame?.bottom;
  useEffect(() => {
    if (!onContentFrameChange) return;
    onContentFrameChange(
      contentTop === undefined || contentBottom === undefined
        ? null
        : {top: contentTop, bottom: contentBottom},
    );
  }, [contentBottom, contentTop, onContentFrameChange]);
  useEffect(() => () => onContentFrameChange?.(null), [onContentFrameChange]);
  const zoom = useVideoZoom({active: isVisible, height, width});

  const sourceFailed = unsupportedSource || error;

  stopOnRemovalRef.current = () => {
    isPlayingRef.current = false;
    emitPlaybackEvent('stop', {endReason: 'lesson_changed'});
  };

  useEffect(() => {
    const wasVisible = previousVisibleRef.current;
    previousVisibleRef.current = isVisible;
    if (wasVisible && !isVisible) {
      // Audio focus interruptions belong to the currently visible owner.
      // If that row leaves the viewport before focus returns, carrying the
      // transient pause back to it later leaves a healthy reel frozen.
      clearTransientInterruption();
      isPlayingRef.current = false;
      emitPlaybackEvent('stop', {endReason: 'lesson_changed'});
    }
  }, [clearTransientInterruption, emitPlaybackEvent, isPlayingRef, isVisible]);

  useEffect(() => {
    if (selectedVariantUri && effectiveQuality !== 'auto') {
      publishRuntimeMetrics({effectiveQuality});
    }
  }, [effectiveQuality, publishRuntimeMetrics, selectedVariantUri]);

  const {markPlaybackHealthy, recoverOrFail, retryPlayback} =
    usePlaybackRecovery({
      activateQuality,
      activePlayerOwner: activePlayerOwnerRef,
      adaptiveSource,
      bufferCount: bufferCountRef,
      bufferDurationMs: bufferDurationMsRef,
      bufferingStartedAt: bufferingStartedAtRef,
      data,
      deferredPreloadFailure: deferredPreloadFailureRef,
      diagnosticRequest: diagnosticRequestRef,
      effectiveQuality,
      emitPlaybackEvent,
      failPlayback,
      hasRestored: hasRestoredRef,
      hasStarted: hasStartedRef,
      isBuffering,
      lastPosition: lastPositionRef,
      lifecycleGeneration: playbackLifecycleGenerationRef,
      longBufferTimer: longBufferTimerRef,
      manualRetryFlight: manualRetryFlightRef,
      markStatusHealthy,
      onRefreshSource,
      playbackEligible,
      playerOwner,
      publishRuntimeMetrics,
      recoveryAttempts: recoveryAttemptsRef,
      recoveryTimer: recoveryTimerRef,
      reelIdentity: reelIdentityRef,
      remountSource,
      resetSource,
      resetStatus,
      retryPosition: retryPositionRef,
      sameSourceRetryUsed: sameSourceRetryUsedRef,
      selectedQuality,
      selectedVariantUri,
      setFailureKind,
      setIsBuffering,
      setRecoveryMessage,
      sourceRefreshRequired,
      sourceType,
      sourceUri: source.uri,
      unsupportedSource,
    });

  // Rebuild native callbacks only when their inputs change, not on every
  // playback-clock render.
  const videoEventHandlers = useMemo(() => {
    const ownsPlayback = () =>
      playerOwner !== null && activePlayerOwnerRef.current === playerOwner;
    const handlers = createVideoEventHandlers({
      acceptsLearningEvents: () => acceptsLearningEventsRef.current,
      bufferCount: bufferCountRef,
      bufferDurationMs: bufferDurationMsRef,
      bufferingStartedAt: bufferingStartedAtRef,
      data,
      diagnosticRequest: diagnosticRequestRef,
      durationRef,
      emitPlaybackEvent,
      hasRestored: hasRestoredRef,
      hasStarted: hasStartedRef,
      isPlaying: isPlayingRef,
      lastPosition: lastPositionRef,
      loadStartedAt: loadStartedAtRef,
      longBufferTimer: longBufferTimerRef,
      nativeStartPositionMs,
      onComplete: () => {
        pauseAtEnd();
        onComplete?.();
      },
      onPlaybackHealthy: markPlaybackHealthy,
      onProgressChange: onProgress,
      ownsPlayback,
      pendingSeek: pendingSeekRef,
      pendingSeekStartedAt: pendingSeekStartedAtRef,
      publishRuntimeMetrics,
      recoverOrFail,
      reelInitialPosition: reelInitialPositionRef,
      retryPosition: retryPositionRef,
      setBufferedTime,
      setCurrentTime,
      setDuration,
      setError,
      setIsBuffering,
      setIsLoaded,
      setRecoveryMessage,
      sourceType,
      sourceUri: source.uri,
      videoRef,
    });
    return {
      ...handlers,
      onAudioBecomingNoisy: () => {
        if (ownsPlayback()) handleAudioBecomingNoisy();
      },
      onAudioFocusChanged: (
        event: Parameters<typeof handleAudioFocusChanged>[0],
      ) => {
        if (ownsPlayback()) handleAudioFocusChanged(event);
      },
      onLoad: (event: Parameters<NonNullable<typeof handlers.onLoad>>[0]) => {
        if (!ownsPlayback()) return;
        const size = event.naturalSize;
        if (size?.width > 0 && size?.height > 0) {
          const orientation = size.orientation ?? undefined;
          setNaturalSize(current =>
            current?.width === size.width &&
            current?.height === size.height &&
            current?.orientation === orientation
              ? current
              : {width: size.width, height: size.height, orientation},
          );
        }
        setReportedTextTracks(normalizeReportedTextTracks(event.textTracks));
        handlers.onLoad?.(event);
      },
      onTextTracks: (event: {
        textTracks?: ReadonlyArray<{
          index: number;
          title?: string;
          language?: string;
        }>;
      }) => {
        if (ownsPlayback())
          setReportedTextTracks(normalizeReportedTextTracks(event.textTracks));
      },
    };
  }, [
    bufferCountRef,
    bufferDurationMsRef,
    bufferingStartedAtRef,
    data,
    durationRef,
    emitPlaybackEvent,
    handleAudioBecomingNoisy,
    handleAudioFocusChanged,
    hasStartedRef,
    isPlayingRef,
    lastPositionRef,
    loadStartedAtRef,
    markPlaybackHealthy,
    nativeStartPositionMs,
    onComplete,
    onProgress,
    pauseAtEnd,
    pendingSeekRef,
    pendingSeekStartedAtRef,
    playerOwner,
    publishRuntimeMetrics,
    recoverOrFail,
    setBufferedTime,
    setCurrentTime,
    setDuration,
    setError,
    setIsBuffering,
    setIsLoaded,
    setRecoveryMessage,
    source.uri,
    sourceType,
  ]);

  return {
    captionsAvailable,
    captionsEnabled,
    captureActive,
    captureReady,
    needsCaptureCover,
    onCaptureChange,
    playerKey,
    playerSource,
    showPlayer,
    resizeMode: presentation.resizeMode,
    selectedTextTrack,
    subtitleStyle,
    textTracks,
    toggleCaptions,
    zoom,
    nativePreloadOwner,
    bottomInset,
    controlsHidden,
    currentTime,
    data,
    effectiveQuality,
    failureKind,
    height,
    isBuffering,
    isLoaded,
    finishScrub,
    pausedByUser,
    playbackEligible,
    playbackPaused,
    playbackSpeed,
    previewTime,
    recoveryMessage,
    retryPlayback,
    seekBy,
    selectedVideoTrack,
    setPreviewTime,
    setTrackWidth,
    source,
    sourceFailed,
    timeline,
    togglePaused,
    trackWidth,
    unsupportedSource,
    videoEventHandlers,
    videoRef,
    width,
  };
};

export type VideoController = ReturnType<typeof useVideoController>;
