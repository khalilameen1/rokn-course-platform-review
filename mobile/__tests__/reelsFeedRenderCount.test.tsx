import React from 'react';
import TestRenderer, {act} from 'react-test-renderer';
import type {VideoComponentProps} from '../src/components/VideoPlayer/VideoComponent';
import type {CourseLearningData} from '../src/components/VideoPlayer/types';

const mockNoop = () => undefined;
const mockRef = <T,>(current: T) => ({current});
let mockPaging = false;
let mockIndex = 0;
let mockCourseAccessLost: (() => void) | undefined;
const mockReplace = jest.fn();
const mockRequestPlaybackManifest = jest.fn();
const mockPersistReelProgress = jest.fn();
const mockRefreshProjectState = jest.fn();
const mockWatchProjectUntilResolved = jest.fn();
const mockReels = [1, 2, 3].map(index => ({
  id: `reel-${index}`,
  lessonId: `lesson-${index}`,
  sectionId: `section-${index}`,
  sectionOrder: index,
  moduleId: 'module-1',
  title: 'مقطع',
  caption: '',
  videoUrl: `https://cdn.example/reel-${index}.m3u8`,
  isLocked: false,
  isPreview: true,
  isCompleted: false,
  reelNumber: index,
}));
const mockCourse = {
  id: 'course-1',
  title: 'كورس',
  totalReels: 3,
  accessType: 'paid',
  attachments: [],
  modules: [
    {
      id: 'module-1',
      title: 'وحدة',
      order: 1,
      isLocked: false,
      reels: mockReels,
    },
  ],
};
const mockCourseState = {
  accountViewGenerationRef: mockRef(0),
  course: mockCourse,
  loading: false,
  loadError: '',
  connectionNote: '',
  courseRevisionPendingRef: mockRef(false),
  courseRevisionRefreshing: false,
  courseRevisionReloadRef: mockRef(null),
  learningMapRetryIndex: null,
  loadAbortRef: mockRef(null),
  loadRequestRef: mockRef(0),
  loadedCourseOwnerRef: mockRef('user:course-1'),
  loadedCourseRef: mockRef(mockCourse),
  serverSession: true,
  setConnectionNote: mockNoop,
  setCourse: (_value: React.SetStateAction<CourseLearningData | null>) =>
    undefined,
  setCourseRevisionRefreshing: mockNoop,
  setLearningMapRetryIndex: mockNoop,
  setLoadError: mockNoop,
  setLoading: mockNoop,
  setServerSession: mockNoop,
};
const mockRuntime = {
  playbackStarted: true,
  activeReel: mockRef(mockReels[0]),
  closedSessions: mockRef(new Set()),
  completionSent: mockRef(new Set()),
  durations: mockRef({}),
  positions: mockRef({}),
  runtime: mockRef({}),
  lastPersisted: mockRef({}),
  handlePlaybackEvent: mockNoop,
  handlePlaybackMetrics: mockNoop,
  observeProgress: mockNoop,
  reportBackground: mockNoop,
};

jest.mock('@react-navigation/native', () => ({
  useIsFocused: () => true,
  useRoute: () => ({params: {courseId: 'course-1'}}),
  useNavigation: () => ({replace: mockReplace}),
}));
jest.mock('react-redux', () => ({useSelector: () => ({id: 1})}));
jest.mock('react-native-safe-area-context', () => ({
  useSafeAreaInsets: () => ({top: 0, bottom: 0, left: 0, right: 0}),
}));
jest.mock('../src/services/accountStorage', () => ({
  sessionIdentityKey: () => 'user-1',
  captureAccountSessionBoundary: async () => ({
    scope: 'learner-scope-1',
    epoch: 1,
  }),
}));
jest.mock('../src/navigation/rootNavigation', () => ({
  registerVisibleReel: jest.fn(() => () => {}),
  goBackOrHome: jest.fn(),
  openGuestLogin: jest.fn(),
}));
jest.mock('../src/services/courseLearningApi', () => ({
  submitProjectAttempt: jest.fn(),
}));
jest.mock('../src/screens/reels/useReelsCourseState', () => ({
  useReelsCourseState: () => mockCourseState,
}));
jest.mock('../src/screens/reels/usePlaybackPreferences', () => ({
  usePlaybackPreferences: () => ({
    changePlaybackSpeed: mockNoop,
    changeQuality: mockNoop,
    dataSaver: false,
    getPlaybackSpeed: () => 1,
    playbackPreferencesReady: true,
    playbackSpeed: 1,
    selectedQuality: 'auto',
  }),
}));
jest.mock('../src/screens/reels/useReminderNudge', () => ({
  useReminderNudge: () => ({
    closeReminderNudge: mockNoop,
    enableRemindersFromNudge: mockNoop,
    maybeOfferReminders: mockNoop,
    reminderNudgeVisible: false,
  }),
}));
jest.mock('../src/screens/reels/useReelsSavedLessons', () => ({
  useReelsSavedLessons: () => ({
    savedLessons: new Set(),
    savingLessons: new Set(),
    setSavedLessons: mockNoop,
    toggleSaved: mockNoop,
  }),
}));
jest.mock('../src/screens/reels/useReelsPosition', () => ({
  useReelsPosition: () => ({
    currentIndex: mockIndex,
    currentIndexRef: mockRef(mockIndex),
    feedLengthRef: mockRef(3),
    layout: {width: 390, height: 844},
    pagerRef: mockRef(null),
    onLayout: mockNoop,
    onPagingCancelled: mockNoop,
    onPagingSettled: mockNoop,
    onPagingStarted: mockNoop,
    paging: mockPaging,
    requestInitialPosition: mockNoop,
    scrollToIndex: mockNoop,
    scrollToKey: mockNoop,
  }),
}));
jest.mock('../src/screens/reels/useReelsPlaybackRuntime', () => ({
  useReelsPlaybackRuntime: () => mockRuntime,
}));
jest.mock('../src/screens/reels/useReelsLifecycle', () => ({
  useReelsLifecycle: () => true,
}));
jest.mock('../src/screens/reels/useReelsManifestOwner', () => ({
  useReelsManifestOwner: ({
    onCourseAccessLost,
  }: {
    onCourseAccessLost?: () => void;
  }) => {
    mockCourseAccessLost = onCourseAccessLost;
    return {
      refreshSources: mockNoop,
      invalidateManifests: mockNoop,
      requestPlaybackManifest: mockRequestPlaybackManifest,
      canPreloadAdjacentVideo: true,
    };
  },
}));
jest.mock('../src/screens/reels/useReelsCourseLoader', () => ({
  useReelsCourseLoader: () => mockNoop,
}));
jest.mock('../src/screens/reels/useReelsCourseRevision', () => ({
  useReelsCourseRevision: () => mockNoop,
}));
jest.mock('../src/screens/reels/useProjectReview', () => ({
  useProjectReview: () => ({
    refreshProjectState: mockRefreshProjectState,
    watchProjectUntilResolved: mockWatchProjectUntilResolved,
    applyReviewResolution: mockNoop,
  }),
}));
jest.mock('../src/screens/reels/useReelsProgress', () => ({
  useReelsProgress: () => ({
    completeAndAdvance: mockNoop,
    persistProgress: mockPersistReelProgress,
  }),
}));
const mockVideoRenders: Record<string, number> = {};
type RecordedVideoProps = Pick<
  VideoComponentProps,
  'isVisible' | 'playbackBlocked' | 'controlsHidden' | 'onRefreshSource' | 'onProgress'
>;
const mockVideoProps: Record<string, RecordedVideoProps> = {};
const mockChromeRenders: Record<string, number> = {};
jest.mock('../src/components/VideoPlayer/VideoComponent', () => ({
  __esModule: true,
  default: (props: RecordedVideoProps & {data: {id: string}}) => {
    mockVideoRenders[props.data.id] =
      (mockVideoRenders[props.data.id] || 0) + 1;
    mockVideoProps[props.data.id] = props;
    return null;
  },
}));
jest.mock('../src/components/VideoPlayer/FeedSideBar', () => ({
  __esModule: true,
  default: (props: {currentReel: {id: string}}) => {
    const id = props.currentReel.id;
    mockChromeRenders[id] = (mockChromeRenders[id] || 0) + 1;
    return null;
  },
}));
jest.mock('../src/components/VideoPlayer/FeedHeader', () => ({
  __esModule: true,
  default: () => null,
}));
jest.mock('../src/components/VideoPlayer/FeedFooter', () => ({
  __esModule: true,
  default: () => null,
}));
jest.mock('../src/components/VideoPlayer/ProjectTransition', () => ({
  __esModule: true,
  default: () => null,
}));

import {useReelsController} from '../src/screens/reels/useReelsController';
import {submitProjectAttempt} from '../src/services/courseLearningApi';
import {ReelsFeedContext} from '../src/screens/reels/useReelsFeedRenderer';
import {requestAccountQueryScope} from '../src/services/query/accountQueryScope';
import {queryClient} from '../src/services/query/queryClient';
import {accountQueryKeys} from '../src/services/query/queryKeys';

// Reference: React docs, "Skipping re-rendering when props are unchanged"
// (memo) and "Separating events from effects". A swipe may re-render only
// the rows whose own visibility/blocking/mount state changed.
it('re-renders only the rows whose state changes across one swipe', async () => {
  mockPaging = false;
  mockIndex = 0;
  let controller!: ReturnType<typeof useReelsController>;
  function Harness() {
    controller = useReelsController();
    return (
      <ReelsFeedContext.Provider value={controller.feedState}>
        {controller.feedItems.map((item, index) => (
          <React.Fragment key={item.key}>
            {controller.renderItem({item, index})}
          </React.Fragment>
        ))}
      </ReelsFeedContext.Provider>
    );
  }
  let renderer!: TestRenderer.ReactTestRenderer;
  await act(() => {
    renderer = TestRenderer.create(<Harness />);
  });
  const renderItem = controller.renderItem;
  const snapshot = () => ({
    video: {...mockVideoRenders},
    chrome: {...mockChromeRenders},
  });
  expect(snapshot().video).toEqual({'reel-1': 1, 'reel-2': 1});

  // Unrelated controller re-render (progress tick, connection note, ...).
  let before = snapshot();
  await act(() => renderer.update(<Harness />));
  expect(snapshot()).toEqual(before);
  expect(controller.renderItem).toBe(renderItem);

  // Drag starts: only the visible row pauses; the preloaded neighbour stays.
  before = snapshot();
  mockPaging = true;
  await act(() => renderer.update(<Harness />));
  expect(mockVideoRenders['reel-1']).toBe(before.video['reel-1'] + 1);
  expect(mockVideoRenders['reel-2']).toBe(before.video['reel-2']);
  expect(mockVideoProps['reel-1'].playbackBlocked).toBe(true);

  // Page settles on the next reel while the drag is still blocking playback.
  before = snapshot();
  mockIndex = 1;
  await act(() => renderer.update(<Harness />));
  expect(mockVideoRenders['reel-2']).toBe(before.video['reel-2'] + 1);
  expect(mockVideoRenders['reel-3']).toBe(1);
  expect(mockVideoProps['reel-2']).toMatchObject({
    isVisible: true,
    playbackBlocked: true,
  });

  // Playback unblocks: only the new visible row renders again.
  before = snapshot();
  mockPaging = false;
  await act(() => renderer.update(<Harness />));
  expect(mockVideoRenders['reel-2']).toBe(before.video['reel-2'] + 1);
  expect(mockVideoRenders['reel-3']).toBe(before.video['reel-3']);
  expect(mockVideoRenders['reel-1']).toBe(before.video['reel-1']);
  expect(mockVideoProps['reel-2'].playbackBlocked).toBe(false);
  expect(mockChromeRenders['reel-3']).toBeUndefined();
  // Opening chat must pause the current reel AND remove its controls. A
  // keyboard resize can expose the Activity underneath the native Dialog.
  const chromeBeforeChat = {...mockChromeRenders};
  await act(() => controller.feedState.actions.current.setChatVisible(true));
  expect(mockVideoProps['reel-2']).toMatchObject({
    playbackBlocked: true,
    controlsHidden: true,
  });
  expect(mockChromeRenders).toEqual(chromeBeforeChat);
  await act(() => controller.closeChat());
  expect(mockVideoProps['reel-2']).toMatchObject({
    playbackBlocked: false,
    controlsHidden: false,
  });
  expect(mockChromeRenders['reel-2']).toBe(chromeBeforeChat['reel-2'] + 1);
  await act(() => renderer.unmount());
});

it('rejects retained row callbacks after changing the learner view of the same course', async () => {
  mockPaging = false;
  mockIndex = 0;
  const generation = mockCourseState.accountViewGenerationRef;
  const previousGeneration = generation.current;
  const Harness = () => {
    const controller = useReelsController();
    return (
      <ReelsFeedContext.Provider value={controller.feedState}>
        {controller.renderItem({item: controller.feedItems[0], index: 0})}
      </ReelsFeedContext.Provider>
    );
  };
  let renderer!: TestRenderer.ReactTestRenderer;
  await act(() => {
    renderer = TestRenderer.create(<Harness />);
  });
  try {
    const oldRow = mockVideoProps['reel-1'];
    generation.current += 1;
    await act(() => renderer.update(<Harness />));

    await act(async () => {
      await oldRow.onRefreshSource?.();
      oldRow.onProgress?.(19, 40);
    });
    expect(mockRequestPlaybackManifest).not.toHaveBeenCalled();
    expect(mockPersistReelProgress).not.toHaveBeenCalled();

    const currentRow = mockVideoProps['reel-1'];
    await act(async () => {
      await currentRow.onRefreshSource?.();
      currentRow.onProgress?.(3, 40);
    });
    expect(mockRequestPlaybackManifest).toHaveBeenCalledTimes(1);
    expect(mockPersistReelProgress).toHaveBeenCalledWith(
      expect.objectContaining({id: 'reel-1'}),
      3,
      40,
    );
  } finally {
    await act(() => renderer.unmount());
    generation.current = previousGeneration;
    mockRequestPlaybackManifest.mockClear();
    mockPersistReelProgress.mockClear();
  }
});

it('keeps a finished submission out of another learner’s view when the map reload finishes late', async () => {
  const generation = mockCourseState.accountViewGenerationRef;
  const initialGeneration = generation.current;
  let mapReturned!: (value: null) => void;
  mockRefreshProjectState.mockReturnValueOnce(
    new Promise<null>(resolve => {
      mapReturned = resolve;
    }),
  );
  jest.mocked(submitProjectAttempt).mockResolvedValueOnce({
    accepted: true,
    submissionStatus: 'passed',
    canContinue: true,
  });
  let replacementCourse: CourseLearningData | null = {
    ...mockCourse,
    modules: [
      {
        ...mockCourse.modules[0],
        reels: [],
        projects: [
          {
            id: '7',
            moduleId: 'module-1',
            sectionId: 'project-section',
            title: 'المشروع',
            requirements: 'نفّذ المشروع',
            status: 'draft',
            isGraduationProject: false,
            canSubmit: true,
          },
        ],
      },
    ],
  };
  const setCourse = jest
    .spyOn(mockCourseState, 'setCourse')
    .mockImplementation(update => {
      replacementCourse =
        typeof update === 'function' ? update(replacementCourse) : update;
      return undefined;
    });
  let controller!: ReturnType<typeof useReelsController>;
  const Harness = () => {
    controller = useReelsController();
    return null;
  };
  let renderer!: TestRenderer.ReactTestRenderer;
  await act(async () => {
    renderer = TestRenderer.create(<Harness />);
  });
  try {
    let submission!: ReturnType<
      typeof controller.feedState.actions.current.submitProject
    >;
    await act(async () => {
      submission = controller.feedState.actions.current.submitProject(
        '7',
        [],
        'محاولة الطالب الأول',
      );
      await Promise.resolve();
    });
    expect(submitProjectAttempt).toHaveBeenCalledWith(
      '7',
      [],
      'محاولة الطالب الأول',
    );
    expect(mockRefreshProjectState).toHaveBeenCalledWith('7');

    generation.current += 1;
    await act(async () => renderer.update(<Harness />));
    await act(async () => {
      mapReturned(null);
      expect(await submission).toMatchObject({
        accepted: true,
        submissionStatus: 'passed',
        canContinue: false,
      });
    });
    expect(replacementCourse?.modules[0].projects?.[0].status).toBe('draft');
    expect(mockWatchProjectUntilResolved).not.toHaveBeenCalled();
  } finally {
    generation.current = initialGeneration;
    mockRefreshProjectState.mockReset();
    mockWatchProjectUntilResolved.mockReset();
    setCourse.mockRestore();
    await act(async () => renderer.unmount());
  }
});

it('retires the owned details and their in-flight fetch before returning after an access denial', async () => {
  const keys = accountQueryKeys('learner-scope-1');
  const deniedKey = keys.courseDetails('course-1');
  const unrelatedKey = keys.courseDetails('course-2');
  const otherAccountKey =
    accountQueryKeys('learner-scope-2').courseDetails('course-1');
  const owned = {course: {id: 'course-1', owned: true}, learning: mockCourse};
  await act(async () => requestAccountQueryScope(queryClient, 'user-1'));
  // The cancelled fetch can run TanStack's final GC scheduling even after
  // removal. This fixture owns the entry's cleanup below.
  queryClient.setQueryDefaults(deniedKey, {gcTime: Infinity});
  queryClient.setQueryData(deniedKey, owned);
  queryClient.setQueryData(unrelatedKey, {
    course: {id: 'course-2', owned: true},
  });
  queryClient.setQueryData(otherAccountKey, owned);
  let finishRead!: (value: typeof owned) => void;
  const pendingRead = queryClient
    .fetchQuery({
      queryKey: deniedKey,
      queryFn: () =>
        new Promise<typeof owned>(resolve => {
          finishRead = resolve;
        }),
    })
    .catch(() => undefined);
  const Harness = () => {
    useReelsController();
    return null;
  };
  let renderer!: TestRenderer.ReactTestRenderer;
  await act(async () => {
    renderer = TestRenderer.create(<Harness />);
  });
  try {
    let cachedWhenNavigating: unknown;
    mockReplace.mockImplementationOnce(() => {
      cachedWhenNavigating = queryClient.getQueryData(deniedKey);
    });
    await act(async () => mockCourseAccessLost?.());
    expect(mockReplace).toHaveBeenCalledWith('CourseDetails', {
      courseId: 'course-1',
    });
    expect(cachedWhenNavigating).toBeUndefined();
    finishRead(owned);
    await pendingRead;
    expect(queryClient.getQueryData(deniedKey)).toBeUndefined();
    expect(queryClient.getQueryData(unrelatedKey)).toMatchObject({
      course: {owned: true},
    });
    expect(queryClient.getQueryData(otherAccountKey)).toBe(owned);
  } finally {
    finishRead(owned);
    await pendingRead;
    queryClient.clear();
    queryClient.setQueryDefaults(deniedKey, {});
    mockReplace.mockReset();
    await act(() => renderer.unmount());
  }
});
