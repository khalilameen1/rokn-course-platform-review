import React, {
  useCallback,
  useImperativeHandle,
  useLayoutEffect,
  useMemo,
  useRef,
} from 'react';
import type {ListRenderItem} from 'react-native';
import {FlatList, View} from 'react-native';
import {Gesture, GestureDetector, State} from 'react-native-gesture-handler';
import Animated, {
  cancelAnimation,
  scrollTo,
  useAnimatedReaction,
  useAnimatedRef,
  useSharedValue,
  withTiming,
} from 'react-native-reanimated';
import {scheduleOnRN, scheduleOnUI} from 'react-native-worklets';
import type {CourseFeedItem} from '../../components/VideoPlayer/types';

export type ReelsPagerHandle = {
  scrollTo: (request: {index: number; animated: boolean}) => void;
};

type Props = {
  ref: React.Ref<ReelsPagerHandle>;
  data: CourseFeedItem[];
  renderItem: ListRenderItem<CourseFeedItem>;
  height: number;
  initialIndex: number;
  enabled: boolean;
  onStart: () => void;
  onSettle: (index: number) => void;
};

const keyForItem = (item: CourseFeedItem) => item.key;

export default function ReelsPager({
  ref,
  data,
  renderItem,
  height,
  initialIndex,
  enabled,
  onStart,
  onSettle,
}: Props) {
  const list = useAnimatedRef<FlatList<CourseFeedItem>>();
  const firstIndex = useRef(initialIndex).current;
  const offset = useSharedValue(firstIndex * height);
  const page = useSharedValue(firstIndex);
  const touch = useSharedValue<{x: number; y: number} | null>(null);
  const dragging = useSharedValue(false);
  const dragOrigin = useSharedValue(0);
  const awaitingSettle = useSharedValue(false);
  const lastPage = data.length - 1;
  const geometry = useRef({height, lastPage});

  useAnimatedReaction(
    () => offset.value,
    value => scrollTo(list, 0, value, false),
  );

  const settle = useCallback(
    (index: number, animated: boolean) => {
      'worklet';
      if (lastPage < 0) return;
      page.value = Math.max(0, Math.min(lastPage, index));
      const target = page.value * height;
      const destination = page.value;
      if (!animated || offset.value === target) {
        cancelAnimation(offset);
        awaitingSettle.value = false;
        offset.value = target;
        scheduleOnRN(onSettle, destination);
        return;
      }
      awaitingSettle.value = true;
      offset.value = withTiming(target, {duration: 220}, finished => {
        if (finished) {
          awaitingSettle.value = false;
          scheduleOnRN(onSettle, destination);
        }
      });
    },
    [awaitingSettle, height, lastPage, offset, onSettle, page],
  );

  useImperativeHandle(
    ref,
    () => ({
      scrollTo: ({index, animated}) => scheduleOnUI(settle, index, animated),
    }),
    [settle],
  );

  useLayoutEffect(() => {
    if (
      geometry.current.height === height &&
      geometry.current.lastPage === lastPage
    )
      return;
    geometry.current = {height, lastPage};
    scheduleOnUI(() => {
      'worklet';
      const interruptedDrag = dragging.value;
      dragging.value = false;
      touch.value = null;

      if (lastPage < 0) {
        cancelAnimation(offset);
        awaitingSettle.value = false;
        page.value = 0;
        offset.value = 0;
        return;
      }

      // An accepted transition must still reach playback after its animation is canceled.
      if (awaitingSettle.value || interruptedDrag || page.value > lastPage) {
        settle(page.value, false);
        return;
      }

      offset.value = page.value * height;
    });
  }, [awaitingSettle, dragging, height, lastPage, offset, page, settle, touch]);

  const pan = useMemo(
    () =>
      Gesture.Pan()
        .enabled(enabled)
        .maxPointers(1)
        .activeOffsetY([-8, 8])
        .failOffsetX([-24, 24])
        .onTouchesDown(event => {
          const pointer = event.changedTouches[0];
          touch.value =
            event.numberOfTouches === 1 && pointer
              ? {x: pointer.absoluteX, y: pointer.absoluteY}
              : null;
        })
        .onStart(() => {
          dragging.value = true;
          cancelAnimation(offset);
          dragOrigin.value = offset.value;
          scheduleOnRN(onStart);
        })
        .onUpdate(event => {
          if (!touch.value) return;
          const position = dragOrigin.value + touch.value.y - event.absoluteY;
          offset.value = Math.max(0, Math.min(lastPage * height, position));
        })
        .onFinalize((event, success) => {
          const start = touch.value;
          const wasDragging = dragging.value;
          touch.value = null;
          dragging.value = false;
          const distance = start ? start.y - event.absoluteY : 0;
          // A coalesced swipe can reach UP before the native pan became active.
          const fullVerticalSwipe =
            event.state === State.FAILED &&
            !!start &&
            Math.abs(start.x - event.absoluteX) <= 24 &&
            Math.abs(distance) >= height / 2;
          if (!wasDragging && !fullVerticalSwipe) return;
          const originPage = Math.round(
            (wasDragging ? dragOrigin.value : offset.value) / height,
          );
          // Android can deliver a zero release velocity even on a full-height swipe.
          const advance =
            Math.abs(distance) >= height / 2 ||
            (Math.abs(distance) >= 24 &&
              -event.velocityY * Math.sign(distance) >= 450);
          settle(
            (success || fullVerticalSwipe) && advance
              ? originPage + Math.sign(distance)
              : originPage,
            true,
          );
        }),
    [
      dragOrigin,
      dragging,
      enabled,
      height,
      lastPage,
      offset,
      onStart,
      settle,
      touch,
    ],
  );

  const getItemLayout = useCallback(
    (_: ArrayLike<CourseFeedItem> | null | undefined, index: number) => ({
      index,
      length: height,
      offset: index * height,
    }),
    [height],
  );

  return (
    <GestureDetector gesture={pan}>
      <View collapsable={false} style={{height}}>
        <Animated.FlatList
          ref={list}
          data={data}
          renderItem={renderItem}
          keyExtractor={keyForItem}
          getItemLayout={getItemLayout}
          initialScrollIndex={firstIndex}
          initialNumToRender={3}
          windowSize={3}
          removeClippedSubviews={false}
          scrollEnabled={false}
          showsVerticalScrollIndicator={false}
        />
      </View>
    </GestureDetector>
  );
}
