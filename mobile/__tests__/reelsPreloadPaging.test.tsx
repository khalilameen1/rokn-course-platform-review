import React from 'react';
import TestRenderer, {act} from 'react-test-renderer';

const mockNoop = () => undefined;
const mockRef = <T,>(current: T) => ({current});
const mockOpenPlaybackSession = jest.fn(() => new Promise(() => {}));
const mockReplace = jest.fn();
const mockSetCourse = jest.fn();
let mockPaging = false;
let mockIndex = 0;
const mockReels = [1, 2].map(index => ({
  id: `reel-${index}`,
  lessonId: `lesson-${index}`,
  sectionId: `section-${index}`,
  sectionOrder: index,
  moduleId: 'module-1',
  title: 'مقطع',
  caption: '',
  videoUrl: `https://cdn.example/reel-${index}.m3u8`,
  isLocked: false,
  isPreview: false,
  isCompleted: false,
  reelNumber: index,
}));
const mockCourse = {
  id: 'course-1',
  title: 'كورس',
  totalReels: 2,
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
  setCourse: mockSetCourse,
  setCourseRevisionRefreshing: mockNoop,
  setLearningMapRetryIndex: mockNoop,
  setLoadError: mockNoop,
  setLoading: mockNoop,
  setServerSession: mockNoop,
};
const mockRuntime = {
  playbackStarted: false,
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
}));
jest.mock('../src/navigation/rootNavigation', () => ({
  registerVisibleReel: jest.fn(() => () => {}),
  goBackOrHome: jest.fn(),
  openGuestLogin: jest.fn(),
}));
jest.mock('../src/services/courseLearningApi', () => ({
  openPlaybackSession: () => mockOpenPlaybackSession(),
  reportPlaybackSessionEvent: jest.fn(),
  submitProjectAttempt: jest.fn(),
}));
jest.mock('../src/screens/reels/useReelsCourseState', () => ({
  useReelsCourseState: () => mockCourseState,
}));
jest.mock('../src/screens/reels/usePlaybackPreferences', () => ({
  usePlaybackPreferences: () => ({
    autoplay: true,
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
    feedLengthRef: mockRef(2),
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
jest.mock('../src/screens/reels/useReelsCourseLoader', () => ({
  useReelsCourseLoader: () => mockNoop,
}));
jest.mock('../src/screens/reels/useReelsCourseRevision', () => ({
  useReelsCourseRevision: () => mockNoop,
}));
jest.mock('../src/screens/reels/useProjectReview', () => ({
  useProjectReview: () => ({
    refreshProjectState: mockNoop,
    watchProjectUntilResolved: mockNoop,
    applyReviewResolution: mockNoop,
  }),
}));
jest.mock('../src/screens/reels/useReelsProgress', () => ({
  useReelsProgress: () => ({
    completeAndAdvance: mockNoop,
    persistProgress: mockNoop,
  }),
}));
jest.mock('../src/components/VideoPlayer/FeedRow', () => {
  const ReactModule = require('react');
  const {View} = require('react-native');
  return {
    __esModule: true,
    default: (props: {
      shouldMountVideo: boolean;
      playbackBlocked: boolean;
      item: {key: string};
    }) =>
      props.shouldMountVideo
        ? ReactModule.createElement(View, {
            testID: props.item.key,
            playbackBlocked: props.playbackBlocked,
          })
        : null,
  };
});

jest.mock('../src/screens/reels/ReelsPager', () => ({
  __esModule: true,
  default: () => null,
}));
jest.mock('../src/components/VideoPlayer/CourseChatOverlay', () => () => null);
jest.mock(
  '../src/components/ui/NotificationPermissionPrimer',
  () => () => null,
);

import ReelsPager from '../src/screens/reels/ReelsPager';
import ReelsSurface from '../src/screens/reels/ReelsSurface';
import {useReelsController} from '../src/screens/reels/useReelsController';
import {ReelsFeedContext} from '../src/screens/reels/useReelsFeedRenderer';

it('returns to course details once when playback reports that the subscription ended', async () => {
  mockPaging = false;
  mockIndex = 0;
  mockSetCourse.mockClear();
  mockReplace.mockClear();
  mockOpenPlaybackSession.mockClear();
  for (const reel of mockReels) {
    mockOpenPlaybackSession.mockRejectedValueOnce({
      status: 403,
      data: {code: 'course_purchase_required', lesson_id: reel.lessonId},
    });
  }
  const Harness = () => {
    useReelsController();
    return null;
  };
  let renderer!: TestRenderer.ReactTestRenderer;
  await act(async () => {
    renderer = TestRenderer.create(<Harness />);
  });
  try {
    expect(mockOpenPlaybackSession).toHaveBeenCalledTimes(2);
    expect(mockReplace).toHaveBeenCalledTimes(1);
    expect(mockReplace).toHaveBeenCalledWith('CourseDetails', {
      courseId: 'course-1',
    });
    expect(mockSetCourse.mock.calls).toEqual([[null]]);
  } finally {
    await act(() => renderer.unmount());
  }
});

it('blocks paging while a reel overlay is open and enables it again after dismissal', async () => {
  let controller!: ReturnType<typeof useReelsController>;
  function Harness() {
    controller = useReelsController();
    return <ReelsSurface {...controller} />;
  }
  let tree!: TestRenderer.ReactTestRenderer;
  await act(() => {
    tree = TestRenderer.create(<Harness />);
  });
  const pager = () => tree.root.findByType(ReelsPager);
  expect(pager().props.enabled).toBe(true);
  const overlay =
    controller.feedState.actions.current.onContentOverlayVisibilityChange;
  await act(() => overlay('lesson', true));
  expect(pager().props.enabled).toBe(false);
  await act(() => overlay('lesson', false));
  expect(pager().props.enabled).toBe(true);
  await act(() => tree.unmount());
});

it('keeps the preloaded next row mounted through paging while playback stays blocked', async () => {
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
  const nextKey = controller.feedItems[1].key;
  expect(renderer.root.findAllByProps({testID: nextKey})).toHaveLength(0);
  mockRuntime.playbackStarted = true;
  await act(() => renderer.update(<Harness />));
  const preloaded = renderer.root.findByProps({testID: nextKey});

  mockPaging = true;
  await act(() => renderer.update(<Harness />));
  expect(renderer.root.findAllByProps({testID: nextKey})).toContain(preloaded);
  expect(renderer.root.findByProps({testID: nextKey})).toBe(preloaded);
  expect(preloaded.props.playbackBlocked).toBe(true);

  mockIndex = 1;
  await act(() => renderer.update(<Harness />));
  expect(renderer.root.findByProps({testID: nextKey})).toBe(preloaded);
  mockPaging = false;
  await act(() => renderer.update(<Harness />));
  expect(renderer.root.findByProps({testID: nextKey})).toBe(preloaded);
  expect(preloaded.props.playbackBlocked).toBe(false);
  await act(() => renderer.unmount());
});
