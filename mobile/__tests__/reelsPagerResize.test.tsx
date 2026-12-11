import React from 'react';
import TestRenderer, {act} from 'react-test-renderer';
import {
  Gesture,
  GestureDetector,
  PointerType,
  State,
} from 'react-native-gesture-handler';
import type {
  GestureStateChangeEvent,
  PanGestureHandlerEventPayload,
} from 'react-native-gesture-handler';
import type {CourseFeedItem} from '../src/components/VideoPlayer/types';
import ReelsPager from '../src/screens/reels/ReelsPager';
import {useReelsPosition} from '../src/screens/reels/useReelsPosition';
import {flushPendingPlaybackPositions} from '../src/services/courseLearningApi';

let mockFinishTiming: ((finished: boolean) => void) | undefined;
jest.mock('react-native-reanimated', () => {
  const actualMock = jest.requireActual('react-native-reanimated/mock');
  const {useRef} = jest.requireActual<typeof React>('react');
  return {
    ...actualMock,
    useSharedValue: <T,>(value: T) => useRef({value}).current,
    withTiming: (
      target: number,
      _: unknown,
      finish: (finished: boolean) => void,
    ) => {
      mockFinishTiming = finish;
      return target;
    },
    cancelAnimation: () => {
      const finish = mockFinishTiming;
      mockFinishTiming = undefined;
      finish?.(false);
    },
  };
});
jest.mock('react-native-worklets', () => ({
  ...jest.requireActual('react-native-worklets/src/mock'),
  scheduleOnUI: (action: (...args: unknown[]) => void, ...args: unknown[]) =>
    action(...args),
  scheduleOnRN: (action: (...args: unknown[]) => void, ...args: unknown[]) =>
    action(...args),
}));
jest.mock('../src/services/courseLearningApi', () => ({
  flushPendingPlaybackPositions: jest.fn(async () => undefined),
}));

const feedItems: CourseFeedItem[] = [1, 2].map(index => ({
  key: 'reel-' + index,
  type: 'reel',
  moduleId: 'module-1',
  reel: {
    id: 'reel-' + index,
    lessonId: 'lesson-' + index,
    sectionId: 'section-' + index,
    moduleId: 'module-1',
    title: 'مقطع',
    caption: '',
    videoUrl: '',
    availableQualities: ['auto'],
    isPreview: false,
    isLocked: false,
    isCompleted: false,
    reelNumber: index,
  },
}));

let renderer: TestRenderer.ReactTestRenderer | undefined;
const mount = async () => {
  let position!: ReturnType<typeof useReelsPosition>;
  const publish = jest.fn((index: number) => position.onPagingSettled(index));
  const Harness = ({
    height,
    items,
  }: {
    height: number;
    items: CourseFeedItem[];
  }) => {
    position = useReelsPosition({
      feedItems: items,
      ownerGeneration: React.useRef(0),
      scopeKey: 'learner-1:course-1',
    });

    return (
      <ReelsPager
        ref={position.pagerRef}
        data={items}
        renderItem={() => null}
        height={height}
        initialIndex={0}
        enabled
        onStart={position.onPagingStarted}
        onSettle={publish}
      />
    );
  };

  await act(async () => {
    renderer = TestRenderer.create(<Harness height={844} items={feedItems} />);
  });
  return {
    position: () => position,
    resize: (height: number, items = feedItems) =>
      act(async () =>
        renderer?.update(<Harness height={height} items={items} />),
      ),
    publish,
    pan: () =>
      renderer!.root.findByType(GestureDetector).props.gesture as ReturnType<
        typeof Gesture.Pan
      >,
  };
};

beforeEach(() => {
  jest.useFakeTimers();
  jest.clearAllMocks();
  mockFinishTiming = undefined;
});
afterEach(async () => {
  await act(async () => renderer?.unmount());
  renderer = undefined;
  jest.useRealTimers();
});

it('commits an accepted page transition once when resizing cancels its animation', async () => {
  const pager = await mount();
  await act(async () => {
    pager.position().pagerRef.current?.scrollTo({index: 1, animated: true});
  });
  expect(mockFinishTiming).toBeDefined();
  expect(pager.position().currentIndex).toBe(0);

  await pager.resize(428);
  expect(mockFinishTiming).toBeUndefined();
  expect(pager.position().currentIndex).toBe(1);
  expect(flushPendingPlaybackPositions).toHaveBeenCalledTimes(1);
  expect(pager.publish.mock.calls).toEqual([[1]]);

  await pager.resize(844);
  expect(pager.position().currentIndex).toBe(1);
  expect(pager.publish.mock.calls).toEqual([[1]]);
  expect(flushPendingPlaybackPositions).toHaveBeenCalledTimes(1);
});

it('keeps the current reel when a drag is interrupted and publishes no nonexistent page', async () => {
  const pager = await mount();
  const oldPan = pager.pan().handlers;
  const start = {id: 1, x: 20, y: 700, absoluteX: 20, absoluteY: 700};
  const active: GestureStateChangeEvent<PanGestureHandlerEventPayload> = {
    ...start,
    handlerTag: 1,
    numberOfPointers: 1,
    pointerType: PointerType.TOUCH,
    oldState: State.BEGAN,
    state: State.ACTIVE,
    translationX: 0,
    translationY: 0,
    velocityX: 0,
    velocityY: 0,
  };
  const stateManager = {
    handlerTag: 1,
    begin: jest.fn(),
    activate: jest.fn(),
    fail: jest.fn(),
    end: jest.fn(),
  };
  await act(async () => {
    oldPan.onTouchesDown?.(
      {
        handlerTag: 1,
        changedTouches: [start],
        allTouches: [start],
        pointerType: PointerType.TOUCH,
        numberOfTouches: 1,
        eventType: 1,
        state: State.BEGAN,
      },
      stateManager,
    );
    oldPan.onStart?.(active);
    oldPan.onUpdate?.({...active, absoluteY: 180, translationY: -520});
  });
  expect(pager.position().paging).toBe(true);

  await pager.resize(428);
  expect(pager.position().paging).toBe(false);
  expect(pager.position().currentIndex).toBe(0);
  await act(async () => {
    oldPan.onFinalize?.(
      {...active, state: State.END, oldState: State.ACTIVE, absoluteY: 100},
      true,
    );
  });
  await pager.resize(700, []);
  expect(pager.publish.mock.calls).toEqual([[0]]);
  expect(flushPendingPlaybackPositions).not.toHaveBeenCalled();
});
