import React from 'react';
import TestRenderer, {act} from 'react-test-renderer';
import type {
  CourseFeedItem,
  CourseLearningData,
  CourseReel,
} from '../src/components/VideoPlayer/types';

const mockRequestManifest = jest.fn();
let mockSetManifestNotice: (message: string) => void;
jest.mock('../src/screens/reels/usePlaybackManifest', () => ({
  usePlaybackManifest: ({setConnectionNote}: {setConnectionNote: (message: string) => void}) => {
    mockSetManifestNotice = setConnectionNote;
    return mockRequestManifest;
  },
}));

import {buildAccessibleFeed} from '../src/screens/reels/presentation';
import {useReelsManifestOwner} from '../src/screens/reels/useReelsManifestOwner';

const reels: CourseReel[] = [1, 2, 3].map(index => ({
  id: `reel-${index}`,
  lessonId: `lesson-${index}`,
  sectionId: `section-${index}`,
  moduleId: 'module-1',
  title: 'مقطع',
  caption: '',
  videoUrl: '',
  availableQualities: ['auto'],
  isPreview: false,
  isLocked: false,
  isCompleted: false,
  reelNumber: index,
}));
const course: CourseLearningData = {
  id: 'course-1',
  title: 'كورس',
  totalReels: reels.length,
  accessType: 'paid',
  attachments: [],
  modules: [{id: 'module-1', title: 'وحدة', order: 1, isLocked: false, reels}],
};
const feedItems: CourseFeedItem[] = reels.map(reel => ({
  key: `reel-${reel.id}`,
  type: 'reel',
  moduleId: reel.moduleId,
  reel,
}));
type Params = Parameters<typeof useReelsManifestOwner>[0];
const createParams = (): Params => ({
  activeReel: {current: reels[0]},
  appIsActive: true,
  closeReplacedSession: jest.fn(),
  course,
  courseRef: {current: course},
  currentIndex: 0,
  currentReel: reels[0],
  dataSaver: false,
  feedItems,
  interactionLocked: false,
  isScreenFocused: true,
  mounted: {current: true},
  onCourseRevisionChanged: jest.fn(),
  ownerGeneration: {current: 1},
  playbackPreferencesReady: true,
  revisionReloadPending: {current: false},
  scheduleDelayedAction: jest.fn(),
  scopeKey: 'user-1:course-1',
  serverSession: true,
  setCourse: jest.fn(),
  sessionsClosed: {current: new Set()},
});
const Harness = ({params}: {params: Params}) => {
  useReelsManifestOwner(params);
  return null;
};

describe('bounded adjacent-reel manifest preloading', () => {
  it.each(['media_not_ready', 'lesson_unavailable', 'module_project_not_passed'])(
    'only progression gates stop later accessible lessons after %s',
    lockReason => {
      const middle = {...reels[1], isLocked: true, lockReason};
      const current = {...course, modules: [{...course.modules[0], reels: [reels[0], middle, reels[2]]}]};
      const ids = buildAccessibleFeed(current).map(item => item.key);
      expect(ids).toEqual(lockReason === 'module_project_not_passed' ? ['reel-reel-1'] : ['reel-reel-1', 'reel-reel-3']);
    },
  );

  beforeEach(() => {
    mockRequestManifest.mockReset();
    // No response: the next request must not depend on the current response.
    mockRequestManifest.mockImplementation(() => new Promise(() => {}));
  });

  const render = async (params: Params) => {
    let renderer!: TestRenderer.ReactTestRenderer;
    await act(async () => {
      renderer = TestRenderer.create(<Harness params={params} />);
    });
    return renderer;
  };

  it('keeps the processing notice while waiting on the same reel and clears it on the next reel', () => {
    jest.useFakeTimers();
    const params = createParams();
    let notice = '';
    let renderer: TestRenderer.ReactTestRenderer | undefined;
    const Probe = ({index}: {index: number}) => {
      notice = useReelsManifestOwner({
        ...params,
        currentIndex: index,
        currentReel: reels[index],
      }).manifestNotice;
      return null;
    };
    try {
      act(() => {
        renderer = TestRenderer.create(<Probe index={0} />);
      });
      act(() => {
        mockSetManifestNotice('الفيديو قيد التجهيز');
      });
      act(() => {
        jest.advanceTimersByTime(15_000);
      });
      expect(notice).toBe('الفيديو قيد التجهيز');
      act(() => {
        renderer?.update(<Probe index={1} />);
      });
      expect(notice).toBe('');
    } finally {
      act(() => renderer?.unmount());
      jest.useRealTimers();
    }
  });

  it('requests the current and next source immediately on a cold opening, not the third', async () => {
    const renderer = await render(createParams());
    expect(mockRequestManifest.mock.calls.map(([reel]) => reel.id)).toEqual([
      'reel-1',
      'reel-2',
    ]);
    act(() => renderer.unmount());
  });

  it('renews a session once and lets it renew again after 64 newer sessions', async () => {
    jest.useFakeTimers();
    const params = {...createParams(), dataSaver: true};
    const refreshAfter = new Date(Date.now() + 1000).toISOString();
    let renderer: TestRenderer.ReactTestRenderer | undefined;
    const visit = (id: number) => {
      const session = 'session-' + id;
      const reel = {...reels[0], playbackSessionId: session, playbackRefreshAfter: refreshAfter,
        playbackExpiresAt: new Date(Date.now() + 600_000).toISOString(), videoUrl: 'https://cdn.example/video'};
      act(() => {
        const element = <Harness params={{...params, currentReel: reel}} />;
        if (renderer) renderer.update(element);
        else renderer = TestRenderer.create(element);
      });
      act(() => { jest.advanceTimersByTime(1000); });
      return mockRequestManifest.mock.calls.filter(([, expectedSession]) => expectedSession === session).length;
    };
    try {
      expect(visit(0)).toBe(1);
      expect(visit(0)).toBe(1);
      for (let id = 1; id <= 64; id++) visit(id);
      expect(visit(0)).toBe(2);
    } finally {
      act(() => renderer?.unmount());
      jest.useRealTimers();
    }
  });

  it('requests both actual neighbours when entering a middle reel', async () => {
    const params = createParams();
    params.currentIndex = 1;
    params.currentReel = reels[1];
    params.activeReel = {current: reels[1]};
    const renderer = await render(params);
    expect(mockRequestManifest.mock.calls.map(([reel]) => reel.id)).toEqual([
      'reel-2',
      'reel-3',
      'reel-1',
    ]);
    act(() => renderer.unmount());
  });

  it.each(['dataSaver', 'interactionLocked'] as const)(
    'does not preload when %s is enabled',
    async flag => {
      const params = {...createParams(), [flag]: true};
      const renderer = await render(params);
      expect(
        mockRequestManifest.mock.calls.some(([reel]) => reel.id === 'reel-2'),
      ).toBe(false);
      act(() => renderer.unmount());
    },
  );

  it.each(['appIsActive', 'isScreenFocused'] as const)(
    'does not request any source when %s is false',
    async flag => {
      const renderer = await render({...createParams(), [flag]: false});
      expect(mockRequestManifest).not.toHaveBeenCalled();
      act(() => renderer.unmount());
    },
  );

  it('does not cross a locked next reel to preload a later one', async () => {
    const params = createParams();
    params.feedItems = [
      feedItems[0],
      {...feedItems[1], reel: {...reels[1], isLocked: true}} as CourseFeedItem,
      feedItems[2],
    ];
    const renderer = await render(params);
    expect(mockRequestManifest.mock.calls.map(([reel]) => reel.id)).toEqual([
      'reel-1',
    ]);
    act(() => renderer.unmount());
  });

  it('reuses an unexpired next manifest rather than issuing another session', async () => {
    const params = createParams();
    params.feedItems = [
      feedItems[0],
      {
        ...feedItems[1],
        reel: {
          ...reels[1],
          playbackSessionId: 'next-session',
          playbackExpiresAt: new Date(Date.now() + 300_000).toISOString(),
          videoUrl: 'https://cdn.example/next.m3u8',
        },
      } as CourseFeedItem,
    ];
    const renderer = await render(params);
    expect(mockRequestManifest.mock.calls.map(([reel]) => reel.id)).toEqual([
      'reel-1',
    ]);
    act(() => renderer.unmount());
  });
});
