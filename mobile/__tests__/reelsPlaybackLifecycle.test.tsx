import {createSingleFlight} from '../src/utils/singleFlight';
import fs from 'fs';
import path from 'path';
import React from 'react';
import ReactTestRenderer from 'react-test-renderer';

let mockAppActive = true;
let mockWindowFocused = true;

jest.mock('../src/hooks/useAppActiveState', () => ({
  useAppActiveState: () => mockAppActive && mockWindowFocused,
  useAppForegroundState: () => mockAppActive,
}));
jest.mock('../src/services/operationalTelemetry', () => ({
  reportClientError: jest.fn(),
}));
jest.mock('react-native-video', () => {
  const ReactModule = require('react');
  const ReactNative = require('react-native');
  return {
    __esModule: true,
    default: ReactModule.forwardRef((props: object, _ref: unknown) =>
      ReactModule.createElement(ReactNative.View, {
        ...props,
        testID: 'native-video',
      }),
    ),
    BufferingStrategyType: {DEPENDING_ON_MEMORY: 'DependingOnMemory'},
    SelectedVideoTrackType: {AUTO: 'auto', RESOLUTION: 'resolution'},
    ViewType: {TEXTURE: 'texture'},
  };
});
jest.mock('react-native-linear-gradient', () => 'LinearGradient');
jest.mock('../src/services/courseLearningApi', () => ({
  flushPendingPlaybackPositions: jest.fn(async () => undefined),
  openPlaybackSession: jest.fn(),
  persistLocalPlaybackPosition: jest.fn(async () => undefined),
  reportPlaybackSessionEvent: jest.fn(async () => true),
}));

import VideoComponent from '../src/components/VideoPlayer/VideoComponent';
import {
  openPlaybackSession,
  persistLocalPlaybackPosition,
  reportPlaybackSessionEvent,
} from '../src/services/courseLearningApi';
import type {
  CourseLearningData,
  CourseReel,
} from '../src/components/VideoPlayer/types';
import {usePlaybackManifest} from '../src/screens/reels/usePlaybackManifest';
import {useReelsManifestOwner} from '../src/screens/reels/useReelsManifestOwner';
import {useReelsPosition} from '../src/screens/reels/useReelsPosition';
import {useReelsLifecycle} from '../src/screens/reels/useReelsLifecycle';
import {useReelsPlaybackRuntime} from '../src/screens/reels/useReelsPlaybackRuntime';
import {reportIosVideoCapture} from './helpers/iosVideoCapture';

const reel: CourseReel = {
  id: 'reel-1',
  lessonId: 'lesson-1',
  sectionId: 'section-1',
  moduleId: 'module-1',
  title: 'عنوان المقطع',
  caption: 'شرح المقطع',
  videoUrl: 'https://cdn.example.com/lesson.m3u8',
  availableQualities: ['auto'],
  isPreview: false,
  isLocked: false,
  isCompleted: false,
  reelNumber: 1,
};

describe('reels native playback lifecycle', () => {
  beforeEach(() => {
    mockAppActive = true;
    mockWindowFocused = true;
    jest.useFakeTimers();
  });

  afterEach(() => {
    jest.clearAllTimers();
    jest.useRealTimers();
  });

  it.each(['before', 'during'] as const)(
    'retries a signed source renewal that fails %s a dialog',
    async failure => {
      const opened = jest.mocked(openPlaybackSession);
      opened.mockReset();
      let failRenewal!: (error: unknown) => void;
      const firstRenewal = new Promise<never>((_resolve, reject) => {
        failRenewal = reject;
      });
      opened
        .mockReturnValueOnce(firstRenewal)
        .mockResolvedValueOnce({
          playbackSessionId: 'existing-session',
          sourceUrl: 'https://cdn.example.com/renewed.m3u8',
          protocol: 'hls',
          availableQualities: ['auto'],
          qualitySources: {},
          mediaStatus: 'ready',
        });
      const currentReel = {
        ...reel,
        playbackSessionId: 'existing-session',
        playbackRefreshAfter: new Date(Date.now() + 1_000).toISOString(),
        playbackExpiresAt: new Date(Date.now() + 120_000).toISOString(),
      };
      const course: CourseLearningData = {
        id: 'course-1',
        title: 'كورس',
        accessType: 'paid',
        totalReels: 1,
        attachments: [],
        modules: [
          {id: 'module-1', title: '', order: 1, isLocked: false, reels: [currentReel]},
        ],
      };
      const refs = {
        delayedActions: {current: new Set<ReturnType<typeof setTimeout>>()},
        loadAbort: {current: null},
        loadRequest: {current: 0},
        mounted: {current: true},
        reviewWatcher: {current: 0},
      };
      const onBackground = jest.fn();
      const onForeground = jest.fn();
      const setCourse = jest.fn();
      const params = {
        activeReel: {current: currentReel},
        course,
        courseRef: {current: course},
        closeReplacedSession: jest.fn(),
        currentIndex: 0,
        currentReel,
        dataSaver: true,
        feedItems: [],
        isScreenFocused: true,
        mounted: refs.mounted,
        onCourseRevisionChanged: jest.fn(),
        ownerGeneration: {current: 1},
        playbackPreferencesReady: true,
        revisionReloadPending: {current: false},
        scopeKey: 'user-1:course-1',
        serverSession: true,
        sessionsClosed: {current: new Set<string>()},
        setCourse,
      };
      const Probe = () => {
        const appIsActive = useReelsLifecycle(refs, onForeground, onBackground);
        useReelsManifestOwner({
          ...params,
          appIsActive,
          interactionLocked: !mockWindowFocused,
        });
        return null;
      };

      let renderer!: ReactTestRenderer.ReactTestRenderer;
      await ReactTestRenderer.act(() => {
        renderer = ReactTestRenderer.create(<Probe />);
      });
      await ReactTestRenderer.act(async () => jest.advanceTimersByTime(1_000));
      expect(opened).toHaveBeenCalledTimes(1);
      const rejectRenewal = () =>
        ReactTestRenderer.act(async () => failRenewal({response: {status: 503}}));
      if (failure === 'before') await rejectRenewal();
      mockWindowFocused = false;
      await ReactTestRenderer.act(() => renderer.update(<Probe />));
      if (failure === 'during') await rejectRenewal();
      await ReactTestRenderer.act(async () => jest.advanceTimersByTime(5_000));
      expect(opened).toHaveBeenCalledTimes(1);

      mockWindowFocused = true;
      await ReactTestRenderer.act(() => renderer.update(<Probe />));
      await ReactTestRenderer.act(async () => jest.advanceTimersByTime(4_000));
      await ReactTestRenderer.act(async () => jest.advanceTimersByTime(1));
      expect(opened).toHaveBeenCalledTimes(2);
      expect(opened).toHaveBeenLastCalledWith(
        currentReel.lessonId,
        expect.objectContaining({playbackSessionId: 'existing-session'}),
      );
      expect(setCourse.mock.calls[0][0](course).modules[0].reels[0].videoUrl).toBe(
        'https://cdn.example.com/renewed.m3u8',
      );
      expect(onForeground).not.toHaveBeenCalled();
      expect(onBackground).not.toHaveBeenCalled();
      await ReactTestRenderer.act(() => renderer.unmount());
    },
  );

  it('flushes only a measured playhead on background, preserving when it was measured', async () => {
    jest.mocked(persistLocalPlaybackPosition).mockClear();
    jest.mocked(reportPlaybackSessionEvent).mockClear();
    const activeReel = {...reel, playbackSessionId: 'playback-session-1'};
    const lifecycleRefs = {
      delayedActions: {current: new Set<ReturnType<typeof setTimeout>>()},
      loadAbort: {current: null},
      loadRequest: {current: 0},
      mounted: {current: false},
      reviewWatcher: {current: 0},
    };
    const ownerGeneration = {current: 0};
    const onForeground = jest.fn();
    let runtime!: ReturnType<typeof useReelsPlaybackRuntime>;
    const Player = () => {
      runtime = useReelsPlaybackRuntime({
        courseId: 'course-1',
        currentReel: activeReel,
        getPlaybackSpeed: () => 1,
        isScreenFocused: true,
        mounted: lifecycleRefs.mounted,
        onSessionClosed: onForeground,
        ownerGeneration,
        scopeKey: 'learner-1:course-1',
      });
      useReelsLifecycle(lifecycleRefs, onForeground, runtime.reportBackground);
      return null;
    };
    let renderer!: ReactTestRenderer.ReactTestRenderer;
    await ReactTestRenderer.act(() => {
      renderer = ReactTestRenderer.create(<Player />);
    });
    runtime.positions.current['course-1:reel-1'] = 41;
    mockAppActive = false;
    await ReactTestRenderer.act(() => renderer.update(<Player />));
    expect(persistLocalPlaybackPosition).not.toHaveBeenCalled();
    expect(reportPlaybackSessionEvent).not.toHaveBeenCalled();

    mockAppActive = true;
    await ReactTestRenderer.act(() => renderer.update(<Player />));
    const watchedAt = Date.now();
    runtime.observeProgress(activeReel, 0);
    jest.setSystemTime(watchedAt + 4000);
    mockAppActive = false;
    await ReactTestRenderer.act(() => renderer.update(<Player />));
    expect(persistLocalPlaybackPosition).toHaveBeenCalledWith(
      'course-1',
      'reel-1',
      0,
      undefined,
      watchedAt,
    );
    expect(reportPlaybackSessionEvent).toHaveBeenCalledWith(
      expect.objectContaining({
        eventType: 'background',
        playbackSessionId: 'playback-session-1',
        positionSeconds: 0,
        observedAtMs: watchedAt,
      }),
    );
    await ReactTestRenderer.act(() => renderer.unmount());
  });

  it.each([
    [
      503,
      'feature_temporarily_unavailable',
      'تشغيل الفيديو متوقف مؤقتًا للصيانة',
      false,
    ],
    [403, 'lesson_unavailable', 'هذا المقطع غير متاح الآن', false],
    [409, 'video_processing', 'الفيديو قيد التجهيز', true],
    [409, 'video_unavailable', 'تعذّر تجديد رابط الفيديو', true],
  ] as const)(
    'handles %s %s according to the manifest response',
    async (status, code, message, retry) => {
      jest
        .mocked(openPlaybackSession)
        .mockRejectedValueOnce({response: {status, data: {code}}});
      const setNote = jest.fn();
      const setCourse = jest.fn();
      const schedule = jest.fn();
      const signedReel = {...reel, playbackSessionId: 'active-session'};
      const course: CourseLearningData = {
        id: '1',
        title: 'كورس',
        accessType: 'paid',
        totalReels: 1,
        attachments: [],
        modules: [
          {id: 'm', title: '', order: 1, isLocked: false, reels: [signedReel]},
        ],
      };
      let refresh!: ReturnType<typeof usePlaybackManifest>;
      const Probe = () => {
        refresh = usePlaybackManifest({
          closeReplacedSession: jest.fn(),
          courseId: '1',
          dataSaver: false,
          onCourseRevisionChanged: jest.fn(),
          playbackPreferencesReady: true,
          serverSession: true,
          refs: {
            activeReel: {current: signedReel},
            course: {current: course},
            flights: {current: createSingleFlight<void>()},
            mounted: {current: true},
            ownerGeneration: {current: 1},
            playbackActive: {current: true},
            retries: {current: {}},
            revisionReloadPending: {current: false},
            versions: {current: {}},
          },
          scheduleDelayedAction: schedule,
          setConnectionNote: setNote,
          setCourse,
          setManifestRefreshNonce: jest.fn(),
        });
        return null;
      };
      let renderer!: ReactTestRenderer.ReactTestRenderer;
      await ReactTestRenderer.act(() => {
        renderer = ReactTestRenderer.create(<Probe />);
      });
      await ReactTestRenderer.act(async () => {
        await refresh(signedReel, signedReel.playbackSessionId);
      });
      expect(setNote).toHaveBeenCalledWith(expect.stringContaining(message));
      expect(schedule).toHaveBeenCalledTimes(retry ? 1 : 0);
      if (status === 403) {
        expect(
          setCourse.mock.calls[0][0](course).modules[0].reels[0],
        ).toMatchObject({
          isLocked: true,
          lockReason: 'lesson_unavailable',
          playbackSessionId: undefined,
          videoUrl: '',
        });
      } else {
        expect(setCourse).not.toHaveBeenCalled();
      }
      await ReactTestRenderer.act(() => renderer.unmount());
    },
  );

  it('keeps a retained manifest request and queued result in their original course view', async () => {
    const opened = jest.mocked(openPlaybackSession);
    opened.mockReset().mockResolvedValue({
      playbackSessionId: 'replacement-session',
      sourceUrl: 'https://cdn.example.com/replacement.m3u8',
      protocol: 'hls',
      availableQualities: ['auto'],
      qualitySources: {},
      mediaStatus: 'ready',
    });
    const course: CourseLearningData = {
      id: '1',
      title: 'كورس',
      accessType: 'paid',
      totalReels: 1,
      attachments: [],
      modules: [
        {id: 'module-1', title: '', order: 1, isLocked: false, reels: [reel]},
      ],
    };
    const refs = {
      activeReel: {current: reel},
      course: {current: course},
      flights: {current: createSingleFlight<void>()},
      mounted: {current: true},
      ownerGeneration: {current: 1},
      playbackActive: {current: true},
      retries: {current: {}},
      revisionReloadPending: {current: false},
      versions: {current: {}},
    };
    const setCourse = jest.fn();
    const options = {
      closeReplacedSession: jest.fn(),
      courseId: course.id,
      dataSaver: false,
      onCourseRevisionChanged: jest.fn(),
      playbackPreferencesReady: true,
      refs,
      scheduleDelayedAction: jest.fn(),
      serverSession: true,
      setConnectionNote: jest.fn(),
      setCourse,
      setManifestRefreshNonce: jest.fn(),
    };
    let refresh!: ReturnType<typeof usePlaybackManifest>;
    const Probe = () => {
      refresh = usePlaybackManifest(options);
      return null;
    };
    let renderer!: ReactTestRenderer.ReactTestRenderer;
    await ReactTestRenderer.act(() => {
      renderer = ReactTestRenderer.create(<Probe />);
    });
    try {
      const previousRefresh = refresh;
      refs.ownerGeneration.current += 1;
      await ReactTestRenderer.act(() => renderer.update(<Probe />));

      await ReactTestRenderer.act(async () => {
        await previousRefresh(reel);
      });
      expect(opened).not.toHaveBeenCalled();

      await ReactTestRenderer.act(async () => {
        await Promise.all([refresh(reel), refresh(reel)]);
      });
      expect(opened).toHaveBeenCalledTimes(1);
      const applyManifest = setCourse.mock.calls[0][0];
      expect(applyManifest(course).modules[0].reels[0].playbackSessionId).toBe(
        'replacement-session',
      );
      refs.ownerGeneration.current += 1;
      expect(applyManifest(course)).toBe(course);
    } finally {
      opened.mockReset();
      await ReactTestRenderer.act(() => renderer.unmount());
    }
  });

  it.each([null, 17])(
    'does not save the target position on exit before the decoder reaches it (last measured: %s)',
    async measured => {
      jest.mocked(persistLocalPlaybackPosition).mockClear();
      jest.mocked(reportPlaybackSessionEvent).mockClear();
      const activeReel = {...reel, playbackSessionId: 'playback-session-1'};
      const onSessionClosed = jest.fn();
      const mounted = {current: true};
      const ownerGeneration = {current: 0};
      let runtime!: ReturnType<typeof useReelsPlaybackRuntime>;
      const Player = () => {
        runtime = useReelsPlaybackRuntime({
          courseId: 'course-1',
          currentReel: activeReel,
          getPlaybackSpeed: () => 1,
          isScreenFocused: true,
          mounted,
          onSessionClosed,
          ownerGeneration,
          scopeKey: 'learner-1:course-1',
        });
        return null;
      };
      let renderer!: ReactTestRenderer.ReactTestRenderer;
      await ReactTestRenderer.act(() => {
        renderer = ReactTestRenderer.create(<Player />);
      });
      try {
        const observedAtMs = Date.now();
        if (measured !== null) runtime.observeProgress(activeReel, measured);
        jest.setSystemTime(observedAtMs + 1000);
        runtime.handlePlaybackEvent(activeReel, {
          eventType: 'stop',
          positionSeconds: measured === null ? 0 : 43,
          recoveryCount: 0,
          endReason: 'lesson_changed',
        });

        expect(onSessionClosed).toHaveBeenCalledTimes(1);
        if (measured === null) {
          expect(persistLocalPlaybackPosition).not.toHaveBeenCalled();
          expect(reportPlaybackSessionEvent).not.toHaveBeenCalled();
        } else {
          expect(persistLocalPlaybackPosition).toHaveBeenCalledWith(
            'course-1',
            activeReel.id,
            measured,
            undefined,
            observedAtMs,
          );
          expect(reportPlaybackSessionEvent).toHaveBeenCalledWith(
            expect.objectContaining({
              eventType: 'stop',
              playbackSessionId: activeReel.playbackSessionId,
              observedAtMs,
              positionSeconds: measured,
            }),
          );
        }
      } finally {
        await ReactTestRenderer.act(() => renderer.unmount());
      }
    },
  );

  it.each([undefined, 'playback-session-1'])(
    'saves the measured position immediately when the learner pauses (%s)',
    async playbackSessionId => {
      jest.mocked(persistLocalPlaybackPosition).mockClear();
      jest.mocked(reportPlaybackSessionEvent).mockClear();
      const activeReel = {...reel, playbackSessionId};
      const mounted = {current: true};
      const ownerGeneration = {current: 0};
      const onSessionClosed = jest.fn();
      const Player = () => {
        const runtime = useReelsPlaybackRuntime({
          courseId: 'course-1',
          currentReel: activeReel,
          getPlaybackSpeed: () => 1,
          isScreenFocused: true,
          mounted,
          onSessionClosed,
          ownerGeneration,
          scopeKey: 'learner-1:course-1',
        });
        return (
          <VideoComponent
            data={activeReel}
            width={390}
            height={844}
            isVisible
            onProgress={seconds => runtime.observeProgress(activeReel, seconds)}
            onPlaybackEvent={event =>
              runtime.handlePlaybackEvent(activeReel, event)
            }
          />
        );
      };
      let renderer!: ReactTestRenderer.ReactTestRenderer;
      await ReactTestRenderer.act(() => {
        renderer = ReactTestRenderer.create(<Player />);
      });
      try {
        await reportIosVideoCapture(renderer);
        const player = renderer.root.findAllByProps({
          testID: 'native-video',
        })[0];
        const observedAtMs = Date.now();
        await ReactTestRenderer.act(() => {
          player.props.onLoad({duration: 60});
          player.props.onProgress({currentTime: 13, seekableDuration: 60});
        });
        jest.setSystemTime(observedAtMs + 1000);
        await ReactTestRenderer.act(() => {
          const pause = renderer.root.findAllByProps({
            accessibilityLabel: 'إيقاف الفيديو',
          })[0];
          pause.props.onAccessibilityAction({
            nativeEvent: {actionName: 'activate'},
          });
        });

        expect(player.props.paused).toBe(true);
        expect(persistLocalPlaybackPosition).toHaveBeenCalledTimes(1);
        expect(persistLocalPlaybackPosition).toHaveBeenCalledWith(
          'course-1',
          activeReel.id,
          13,
          undefined,
          observedAtMs,
        );
        expect(onSessionClosed).not.toHaveBeenCalled();
        if (playbackSessionId) {
          expect(reportPlaybackSessionEvent).toHaveBeenCalledWith(
            expect.objectContaining({
              eventType: 'pause',
              playbackSessionId,
              positionSeconds: 13,
              observedAtMs,
            }),
          );
        } else {
          expect(reportPlaybackSessionEvent).not.toHaveBeenCalled();
        }
      } finally {
        await ReactTestRenderer.act(() => renderer.unmount());
      }
    },
  );

  it.each([null, 17])(
    'closes a replaced manifest using only its own measured playhead (%s)',
    async measured => {
      jest.mocked(persistLocalPlaybackPosition).mockClear();
      jest.mocked(reportPlaybackSessionEvent).mockClear();
      jest.mocked(openPlaybackSession).mockResolvedValueOnce({
        playbackSessionId: 'new-session',
        sourceUrl: 'https://cdn.example.com/renewed.m3u8',
        protocol: 'hls',
        availableQualities: ['auto'],
        qualitySources: {},
        mediaStatus: 'ready',
      });
      const activeReel = {...reel, playbackSessionId: 'old-session'};
      const course: CourseLearningData = {
        id: 'course-1',
        title: 'كورس',
        totalReels: 1,
        accessType: 'paid',
        attachments: [],
        modules: [
          {
            id: 'module-1',
            title: 'وحدة',
            order: 1,
            isLocked: false,
            reels: [activeReel],
          },
        ],
      };
      const mounted = {current: true};
      const ownerGeneration = {current: 0};
      const setCourse = jest.fn();
      const onSessionClosed = jest.fn();
      let runtime!: ReturnType<typeof useReelsPlaybackRuntime>;
      let refresh!: ReturnType<typeof usePlaybackManifest>;
      const Harness = () => {
        runtime = useReelsPlaybackRuntime({
          courseId: course.id,
          currentReel: activeReel,
          getPlaybackSpeed: () => 1,
          isScreenFocused: true,
          mounted,
          onSessionClosed,
          ownerGeneration,
          scopeKey: 'learner-1:course-1',
        });
        refresh = usePlaybackManifest({
          closeReplacedSession: runtime.closeReplacedSession,
          courseId: course.id,
          dataSaver: false,
          onCourseRevisionChanged: jest.fn(),
          playbackPreferencesReady: true,
          refs: {
            activeReel: runtime.activeReel,
            course: {current: course},
            flights: {current: createSingleFlight<void>()},
            mounted,
            ownerGeneration,
            playbackActive: {current: true},
            retries: {current: {}},
            revisionReloadPending: {current: false},
            versions: {current: {}},
          },
          scheduleDelayedAction: jest.fn(),
          serverSession: true,
          setConnectionNote: jest.fn(),
          setCourse,
          setManifestRefreshNonce: jest.fn(),
        });
        return null;
      };
      let renderer!: ReactTestRenderer.ReactTestRenderer;
      await ReactTestRenderer.act(() => {
        renderer = ReactTestRenderer.create(<Harness />);
      });
      try {
        const observedAtMs = Date.now();
        if (measured !== null) runtime.observeProgress(activeReel, measured);
        runtime.positions.current[`${course.id}:${activeReel.id}`] = 43;
        jest.advanceTimersByTime(500);
        await ReactTestRenderer.act(async () =>
          refresh(activeReel, 'old-session'),
        );

        const updatedCourse = setCourse.mock.calls[0][0](course);
        expect(updatedCourse.modules[0].reels[0].playbackSessionId).toBe(
          'new-session',
        );
        expect(onSessionClosed).not.toHaveBeenCalled();
        if (measured === null) {
          expect(reportPlaybackSessionEvent).not.toHaveBeenCalled();
          expect(persistLocalPlaybackPosition).not.toHaveBeenCalled();
        } else {
          expect(persistLocalPlaybackPosition).toHaveBeenCalledWith(
            course.id,
            activeReel.id,
            measured,
            undefined,
            observedAtMs,
          );
          expect(reportPlaybackSessionEvent).toHaveBeenCalledWith(
            expect.objectContaining({
              playbackSessionId: 'old-session',
              eventType: 'stop',
              endReason: 'replaced',
              positionSeconds: measured,
              observedAtMs,
            }),
          );
        }
      } finally {
        await ReactTestRenderer.act(() => renderer.unmount());
      }
    },
  );

  it('shows initial preparation without claiming recovery before a stall occurs', async () => {
    const onRefreshSource = jest.fn();
    let renderer!: ReactTestRenderer.ReactTestRenderer;
    await ReactTestRenderer.act(() => {
      renderer = ReactTestRenderer.create(
        <VideoComponent
          data={reel}
          width={390}
          height={844}
          isVisible
          onRefreshSource={onRefreshSource}
        />,
      );
    });
    expect(
      renderer.root.findAllByProps({testID: 'video-buffering'}).length,
    ).toBeGreaterThan(0);
    expect(
      renderer.root.findAllByProps({children: 'جارٍ تجهيز الفيديو'}),
    ).toHaveLength(0);
    expect(
      renderer.root.findAllByProps({children: 'جارٍ استعادة المقطع'}),
    ).toHaveLength(0);
    expect(renderer.root.findAllByProps({testID: 'native-video'})).toHaveLength(
      0,
    );
    await reportIosVideoCapture(renderer);
    const player = renderer.root.findAllByProps({testID: 'native-video'})[0];
    await ReactTestRenderer.act(() => jest.advanceTimersByTime(11_999));
    expect(onRefreshSource).not.toHaveBeenCalled();
    expect(renderer.root.findAllByProps({testID: 'native-video'})[0]).toBe(
      player,
    );
    await ReactTestRenderer.act(() => player.props.onLoad({duration: 60}));
    expect(
      renderer.root.findAllByProps({testID: 'video-buffering'}),
    ).toHaveLength(0);
    await ReactTestRenderer.act(() => renderer.unmount());
  });

  it('keeps the same paused decoder when a dialog takes window focus', async () => {
    let renderer!: ReactTestRenderer.ReactTestRenderer;
    const renderVideo = () => (
      <VideoComponent data={reel} width={390} height={844} isVisible />
    );
    await ReactTestRenderer.act(() => {
      renderer = ReactTestRenderer.create(renderVideo());
    });
    await reportIosVideoCapture(renderer);
    const player = renderer.root.findAllByProps({testID: 'native-video'})[0];
    expect(player.props.bufferConfig).toMatchObject({
      bufferForPlaybackMs: 600,
      bufferForPlaybackAfterRebufferMs: 2500,
      maxBufferMs: 10000,
      maxHeapAllocationPercent: 0.12,
    });
    await ReactTestRenderer.act(() => player.props.onLoad({duration: 60}));
    mockWindowFocused = false;
    await ReactTestRenderer.act(() => renderer.update(renderVideo()));
    const obscured = renderer.root.findAllByProps({testID: 'native-video'})[0];
    expect(obscured).toBe(player);
    expect(obscured.props.paused).toBe(true);
    expect(obscured.props.muted).toBe(true);
    mockWindowFocused = true;
    await ReactTestRenderer.act(() => renderer.update(renderVideo()));
    expect(renderer.root.findAllByProps({testID: 'native-video'})[0]).toBe(
      player,
    );
    await ReactTestRenderer.act(() => renderer.unmount());
  });

  it('promotes the preloaded reel without replacing its native source or buffer policy', async () => {
    let renderer!: ReactTestRenderer.ReactTestRenderer;
    const renderVideo = (visible: boolean, blocked = false) => (
      <VideoComponent
        data={reel}
        width={390}
        height={844}
        isVisible={visible}
        playbackBlocked={blocked}
      />
    );
    await ReactTestRenderer.act(() => {
      renderer = ReactTestRenderer.create(renderVideo(false));
    });
    await reportIosVideoCapture(renderer);
    const player = renderer.root.findAllByProps({testID: 'native-video'})[0];
    const bufferConfig = player.props.bufferConfig;
    const source = player.props.source;
    await ReactTestRenderer.act(() => player.props.onLoad({duration: 60}));
    await ReactTestRenderer.act(() => renderer.update(renderVideo(true)));
    const active = renderer.root.findAllByProps({testID: 'native-video'})[0];
    expect(active).toBe(player);
    expect(active.props.bufferConfig).toBe(bufferConfig);
    expect(active.props.source).toBe(source);
    expect(active.props.paused).toBe(false);
    await ReactTestRenderer.act(() => renderer.update(renderVideo(true, true)));
    expect(player.props.bufferConfig).toBe(bufferConfig);
    expect(player.props.paused).toBe(true);
    await ReactTestRenderer.act(() => renderer.unmount());
  });

  it('preloads the requested quality instead of switching tracks when it becomes visible', async () => {
    let renderer!: ReactTestRenderer.ReactTestRenderer;
    const renderVideo = (visible: boolean) => (
      <VideoComponent
        data={reel}
        width={390}
        height={844}
        isVisible={visible}
        selectedQuality="720p"
      />
    );
    await ReactTestRenderer.act(() => {
      renderer = ReactTestRenderer.create(renderVideo(false));
    });
    await reportIosVideoCapture(renderer);
    const player = renderer.root.findAllByProps({testID: 'native-video'})[0];
    const track = player.props.selectedVideoTrack;
    await ReactTestRenderer.act(() => renderer.update(renderVideo(true)));
    expect(player.props.selectedVideoTrack).toBe(track);
    expect(player.props.selectedVideoTrack).toEqual({
      type: 'resolution',
      value: 720,
    });
    await ReactTestRenderer.act(() => renderer.unmount());
  });

  it.each([true, false])(
    'only cancels recovery when the native timeline advances (advances: %s)',
    async advances => {
      let renderer!: ReactTestRenderer.ReactTestRenderer;
      await ReactTestRenderer.act(() => {
        renderer = ReactTestRenderer.create(
          <VideoComponent data={reel} width={390} height={844} isVisible />,
        );
      });
      await reportIosVideoCapture(renderer);
      const native = () =>
        renderer.root.findAllByProps({testID: 'native-video'})[0];
      await ReactTestRenderer.act(() => native().props.onLoad({duration: 60}));
      await ReactTestRenderer.act(() =>
        native().props.onProgress({currentTime: 7, seekableDuration: 60}),
      );
      await ReactTestRenderer.act(() =>
        native().props.onError({error: {errorString: 'temporary failure'}}),
      );
      const before = native();
      await ReactTestRenderer.act(() =>
        native().props.onProgress({
          currentTime: advances ? 8 : 7,
          seekableDuration: 60,
        }),
      );
      await ReactTestRenderer.act(() => jest.advanceTimersByTime(120));
      if (advances) expect(native()).toBe(before);
      else expect(native()).not.toBe(before);
      await ReactTestRenderer.act(() => renderer.unmount());
    },
  );

  it('closes a visible playback owner when FlatList removes its row', async () => {
    const onPlaybackEvent = jest.fn();
    let renderer: ReactTestRenderer.ReactTestRenderer;
    await ReactTestRenderer.act(() => {
      renderer = ReactTestRenderer.create(
        <VideoComponent
          data={reel}
          width={390}
          height={844}
          isVisible
          onPlaybackEvent={onPlaybackEvent}
        />,
      );
    });

    await ReactTestRenderer.act(() => renderer!.unmount());

    expect(onPlaybackEvent).toHaveBeenCalledTimes(1);
    expect(onPlaybackEvent).toHaveBeenCalledWith(
      expect.objectContaining({
        eventType: 'stop',
        endReason: 'lesson_changed',
      }),
    );
  });

  it('closes the previous playback owner when a virtualized row is reused', async () => {
    const oldOwner = jest.fn();
    const newOwner = jest.fn();
    const nextReel: CourseReel = {
      ...reel,
      id: 'reel-2',
      lessonId: 'lesson-2',
      videoUrl: 'https://cdn.example.com/lesson-2.m3u8',
    };
    let renderer: ReactTestRenderer.ReactTestRenderer;
    await ReactTestRenderer.act(() => {
      renderer = ReactTestRenderer.create(
        <VideoComponent
          data={reel}
          width={390}
          height={844}
          isVisible
          onPlaybackEvent={oldOwner}
        />,
      );
    });

    await ReactTestRenderer.act(() => {
      renderer!.update(
        <VideoComponent
          data={nextReel}
          width={390}
          height={844}
          isVisible
          onPlaybackEvent={newOwner}
        />,
      );
    });

    expect(oldOwner).toHaveBeenCalledWith(
      expect.objectContaining({
        eventType: 'stop',
        endReason: 'lesson_changed',
      }),
    );
    expect(newOwner).not.toHaveBeenCalled();
    await ReactTestRenderer.act(() => renderer!.unmount());
  });

  it('detaches the native decoder in background without unmounting the reel state', async () => {
    const props = {
      data: reel,
      width: 390,
      height: 844,
      isVisible: true,
    };
    let renderer!: ReactTestRenderer.ReactTestRenderer;
    await ReactTestRenderer.act(() => {
      renderer = ReactTestRenderer.create(<VideoComponent {...props} />);
    });
    try {
      await reportIosVideoCapture(renderer);
      expect(
        renderer!.root.findAllByProps({testID: 'native-video'}).length,
      ).toBeGreaterThan(0);

      mockAppActive = false;
      await ReactTestRenderer.act(() => {
        renderer!.update(<VideoComponent {...props} />);
      });
      expect(
        renderer!.root.findAllByProps({testID: 'native-video'}),
      ).toHaveLength(0);

      mockAppActive = true;
      await ReactTestRenderer.act(() => {
        renderer!.update(<VideoComponent {...props} />);
      });
      expect(
        renderer!.root.findAllByProps({testID: 'native-video'}).length,
      ).toBeGreaterThan(0);
    } finally {
      await ReactTestRenderer.act(() => renderer!.unmount());
    }
  });

  it('ignores callbacks from the decoder detached before returning to the same lesson', async () => {
    const props = {
      data: reel,
      width: 390,
      height: 844,
      isVisible: true,
      onComplete: jest.fn(),
      onProgress: jest.fn(),
      onContentFrameChange: jest.fn(),
    };
    let renderer!: ReactTestRenderer.ReactTestRenderer;
    await ReactTestRenderer.act(() => {
      renderer = ReactTestRenderer.create(<VideoComponent {...props} />);
    });
    try {
      await reportIosVideoCapture(renderer);
      const native = () =>
        renderer.root.findByProps({testID: 'native-video'}).props;
      const retired = native();
      mockAppActive = false;
      await ReactTestRenderer.act(() => {
        renderer.update(<VideoComponent {...props} />);
      });
      mockAppActive = true;
      await ReactTestRenderer.act(() => {
        renderer.update(<VideoComponent {...props} />);
      });

      const load = {
        currentTime: 0,
        duration: 40,
        naturalSize: {width: 1080, height: 1920},
        textTracks: [],
      };
      const progress = {
        currentTime: 12,
        seekableDuration: 40,
        playableDuration: 25,
      };
      await ReactTestRenderer.act(() => native().onLoad(load));
      props.onContentFrameChange.mockClear();
      await ReactTestRenderer.act(() => {
        retired.onLoad({...load, naturalSize: {width: 1920, height: 1080}});
        retired.onProgress(progress);
        retired.onEnd();
        retired.onAudioBecomingNoisy();
      });
      expect(props.onProgress).not.toHaveBeenCalled();
      expect(props.onComplete).not.toHaveBeenCalled();
      expect(props.onContentFrameChange).not.toHaveBeenCalled();
      expect(native().paused).toBe(false);

      await ReactTestRenderer.act(() => native().onProgress(progress));
      expect(props.onProgress).toHaveBeenCalledWith(12, 40);
      await ReactTestRenderer.act(() => native().onEnd());
      expect(props.onComplete).toHaveBeenCalledTimes(1);
    } finally {
      await ReactTestRenderer.act(() => renderer.unmount());
    }
  });

  it('does not carry a transient audio-focus pause back to an old row', async () => {
    let renderer!: ReactTestRenderer.ReactTestRenderer;
    await ReactTestRenderer.act(() => {
      renderer = ReactTestRenderer.create(
        <VideoComponent data={reel} width={390} height={844} isVisible />,
      );
    });

    await reportIosVideoCapture(renderer);
    const player = renderer!.root.findByProps({testID: 'native-video'});
    await ReactTestRenderer.act(() => {
      player.props.onAudioFocusChanged({hasAudioFocus: false});
    });
    expect(
      renderer!.root.findByProps({testID: 'native-video'}).props.paused,
    ).toBe(true);

    await ReactTestRenderer.act(() => {
      renderer!.update(
        <VideoComponent
          data={reel}
          width={390}
          height={844}
          isVisible={false}
        />,
      );
    });
    await ReactTestRenderer.act(() => {
      renderer!.update(
        <VideoComponent data={reel} width={390} height={844} isVisible />,
      );
    });

    expect(
      renderer!.root.findByProps({testID: 'native-video'}).props.paused,
    ).toBe(false);
    await ReactTestRenderer.act(() => renderer!.unmount());
  });

  it('preloads the next signed source and never retains decoders behind another screen', () => {
    const renderer = fs.readFileSync(
      path.resolve(__dirname, '../src/screens/reels/useReelsFeedRenderer.tsx'),
      'utf8',
    );

    const manifestOwner = fs.readFileSync(
      path.resolve(__dirname, '../src/screens/reels/useReelsManifestOwner.ts'),
      'utf8',
    );
    expect(manifestOwner).toMatch(
      /for \(const nextItem of \[\s*feedItems\[currentIndex \+ 1\],\s*feedItems\[currentIndex - 1\],\s*\]\)/,
    );
    expect(manifestOwner).toContain(
      'if (!canPreloadAdjacentSource || serverSession !== true) return;',
    );
    expect(manifestOwner).toContain(
      "if (nextItem?.type !== 'reel' || nextItem.reel.isLocked) continue;",
    );
    expect(manifestOwner).toContain(
      'void requestPlaybackManifest(nextItem.reel, sessionId, !sessionClosed);',
    );
    expect(renderer).toMatch(
      /shouldMountVideo=\{\s*screenFocused\s*&&\s*!nativePreloadPending\s*&&\s*Boolean\(reel\?\.videoUrl\.trim\(\)\)\s*&&\s*!signedSourceExpired\s*&&/,
    );
    expect(renderer).toContain('preloadNext && !nativePreloadMode');
  });

  it('does not hold the first manifest behind remote profile reconciliation', () => {
    const preferences = fs.readFileSync(
      path.resolve(__dirname, '../src/screens/reels/usePlaybackPreferences.ts'),
      'utf8',
    );
    const readyFromDevice = preferences.indexOf(
      'setPlaybackPreferencesReady(true)',
    );
    const remoteProfile = preferences.indexOf('await getProfile(boundary)');

    expect(readyFromDevice).toBeGreaterThan(0);
    expect(remoteProfile).toBeGreaterThan(readyFromDevice);
    expect(preferences).toContain("savedQuality === 'توفير البيانات'");
  });

  it('activates only a settled page and moves the pager to a same-course resume target', async () => {
    const feedItems = ['one', 'two'].map(key => ({
      type: 'reel' as const,
      key,
      moduleId: reel.moduleId,
      reel: {...reel, id: key},
    }));
    const ownerGeneration = {current: 0};
    let position!: ReturnType<typeof useReelsPosition>;
    const Harness = () => {
      position = useReelsPosition({
        feedItems,
        ownerGeneration,
        scopeKey: 'owner',
      });
      return null;
    };
    let tree!: ReactTestRenderer.ReactTestRenderer;
    await ReactTestRenderer.act(() => {
      tree = ReactTestRenderer.create(<Harness />);
    });
    const scrollTo = jest.fn();
    position.pagerRef.current = {
      scrollTo,
    };
    await ReactTestRenderer.act(() => {
      position.onLayout({
        nativeEvent: {layout: {x: 0, y: 0, width: 360, height: 640}},
      } as Parameters<typeof position.onLayout>[0]);
      position.onPagingStarted();
    });
    expect(position.paging).toBe(true);
    expect(position.currentIndex).toBe(0);
    await ReactTestRenderer.act(() => position.onPagingSettled(1));
    expect(position.currentIndex).toBe(1);
    expect(position.paging).toBe(false);
    await ReactTestRenderer.act(() =>
      position.requestInitialPosition({key: 'one'}),
    );
    expect(scrollTo).toHaveBeenCalledWith({index: 0, animated: false});
    expect(position.currentIndex).toBe(0);
    const stale = position.onPagingSettled;
    ownerGeneration.current++;
    await ReactTestRenderer.act(() => stale(1));
    expect(position.currentIndex).toBe(0);
    await ReactTestRenderer.act(() => tree.unmount());
  });

  it('keeps position, saved state, and playback runtime behind one owner each', () => {
    const controller = fs.readFileSync(
      path.resolve(__dirname, '../src/screens/reels/useReelsController.tsx'),
      'utf8',
    );
    const runtime = fs.readFileSync(
      path.resolve(
        __dirname,
        '../src/screens/reels/useReelsPlaybackRuntime.ts',
      ),
      'utf8',
    );
    const lifecycle = fs.readFileSync(
      path.resolve(__dirname, '../src/screens/reels/useReelsLifecycle.ts'),
      'utf8',
    );
    const manifest = fs.readFileSync(
      path.resolve(__dirname, '../src/screens/reels/usePlaybackManifest.ts'),
      'utf8',
    );
    const courseState = fs.readFileSync(
      path.resolve(__dirname, '../src/screens/reels/useReelsCourseState.ts'),
      'utf8',
    );
    const courseLoader = fs.readFileSync(
      path.resolve(__dirname, '../src/screens/reels/useReelsCourseLoader.ts'),
      'utf8',
    );
    const videoController = fs.readFileSync(
      path.resolve(
        __dirname,
        '../src/components/VideoPlayer/video/useVideoController.tsx',
      ),
      'utf8',
    );
    const videoEvents = fs.readFileSync(
      path.resolve(
        __dirname,
        '../src/components/VideoPlayer/video/eventHandlers.ts',
      ),
      'utf8',
    );
    const playbackRecovery = fs.readFileSync(
      path.resolve(
        __dirname,
        '../src/components/VideoPlayer/video/usePlaybackRecovery.ts',
      ),
      'utf8',
    );

    expect(controller).toContain('useReelsPosition({');
    expect(controller).toContain('useReelsSavedLessons({');
    expect(controller).toContain('useReelsPlaybackRuntime({');
    expect(controller).not.toContain('setCurrentIndex(');
    expect(controller).not.toContain('scrollOffsetRef');
    expect(controller).not.toContain('savePendingRef');
    expect(controller).not.toContain('persistLocalPlaybackPosition');
    expect(controller).toContain('useReelsManifestOwner({');
    expect(controller).not.toContain('scheduledManifestRefreshesRef');
    expect(courseState).toContain('loadedCourseRef.current = next;');
    expect(courseLoader).toContain('requestInitialPosition({');
    expect(courseLoader).not.toContain('pendingInitialIndex.current');

    const localResume = runtime.indexOf('persistLocalPlaybackPosition(');
    const optionalTelemetry = runtime.indexOf(
      'if (!reel.playbackSessionId) return;',
    );
    expect(localResume).toBeGreaterThan(0);
    expect(optionalTelemetry).toBeGreaterThan(localResume);
    expect(runtime).toContain('const reportBackground = useCallback(');
    expect(lifecycle).not.toContain('reportPlaybackSessionEvent');
    expect(lifecycle).not.toContain("reportActiveSession(refs, 'stop'");
    expect(manifest).toContain('MAX_AUTOMATIC_MANIFEST_RETRIES = 3');
    expect(playbackRecovery).toContain('longBufferTimer.current = timer;');
    expect(videoEvents).not.toContain('setTimeout(');
    const manifestReplacement = videoController.slice(
      videoController.indexOf(
        '// A fresh server manifest is a new authoritative source generation.',
      ),
      videoController.indexOf(
        'if (preferredQualityRef.current === selectedQuality) return;',
      ),
    );
    expect(manifestReplacement).not.toContain(
      'recoveryAttemptsRef.current = 0',
    );
    expect(manifestReplacement).not.toContain(
      'sameSourceRetryUsedRef.current = false',
    );
    expect(playbackRecovery).toContain(
      'const markPlaybackHealthy = useCallback',
    );
  });
});
