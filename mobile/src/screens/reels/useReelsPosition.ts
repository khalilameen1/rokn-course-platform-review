import {useCallback, useEffect, useRef, useState} from 'react';
import type {MutableRefObject} from 'react';
import type {LayoutChangeEvent} from 'react-native';
import type {ReelsPagerHandle} from './ReelsPager';
import {flushPendingPlaybackPositions} from '../../components/VideoPlayer/courseLearningApi';
import type {CourseFeedItem} from '../../components/VideoPlayer/types';

type Params = {
  feedItems: CourseFeedItem[];
  ownerGeneration: MutableRefObject<number>;
  scopeKey: string;
};

export const resolvePendingFeedPosition = (
  feedItems: Pick<CourseFeedItem, 'key'>[],
  request: {key: string | null; index: number | null},
): number | null => {
  if (request.key) {
    const target = feedItems.findIndex(item => item.key === request.key);
    return target >= 0 ? target : null;
  }
  if (
    request.index === null ||
    !Number.isFinite(request.index) ||
    request.index < 0 ||
    request.index >= feedItems.length
  ) {
    return null;
  }
  return Math.floor(request.index);
};

export const useReelsPosition = ({
  feedItems,
  ownerGeneration,
  scopeKey,
}: Params) => {
  const pagerRef = useRef<ReelsPagerHandle>(null);
  const pendingInitialKey = useRef<string | null>(null);
  const pendingInitialIndex = useRef<number | null>(null);
  const currentIndexRef = useRef(0);
  const feedLengthRef = useRef(0);
  const [currentIndex, setCurrentIndex] = useState(0);
  const [layout, setLayout] = useState({width: 0, height: 0});
  const [paging, setPaging] = useState(false);
  const [initialRequestRevision, setInitialRequestRevision] = useState(0);

  feedLengthRef.current = feedItems.length;

  const requestInitialPosition = useCallback(
    (request: {key?: string; index?: number}) => {
      pendingInitialKey.current = request.key || null;
      pendingInitialIndex.current =
        typeof request.index === 'number' ? request.index : null;
      setInitialRequestRevision(value => value + 1);
    },
    [],
  );

  useEffect(() => {
    pendingInitialKey.current = null;
    pendingInitialIndex.current = null;
    currentIndexRef.current = 0;
    setCurrentIndex(0);
    setPaging(false);
  }, [scopeKey]);

  useEffect(() => {
    if (!feedItems.length || !layout.height) return;
    if (!pendingInitialKey.current && pendingInitialIndex.current === null)
      return;
    const target = resolvePendingFeedPosition(feedItems, {
      key: pendingInitialKey.current,
      index: pendingInitialIndex.current,
    });
    // Course progression can request the next authored step immediately
    // before the refreshed learning map reaches this hook. Keep that target
    // pending until the matching feed revision arrives; consuming it here
    // left the learner on the completed reel and hid the project transition.
    if (target === null) return;
    pendingInitialKey.current = null;
    pendingInitialIndex.current = null;
    currentIndexRef.current = target;
    setCurrentIndex(target);
    pagerRef.current?.scrollTo({index: target, animated: false});
  }, [feedItems, initialRequestRevision, layout.height]);

  const scrollToIndex = useCallback(
    (index: number, animated = true) => {
      if (!layout.height || index < 0 || index >= feedLengthRef.current) return;
      pagerRef.current?.scrollTo({index, animated});
    },
    [layout.height],
  );

  const scrollToKey = useCallback(
    (key: string) => {
      const index = feedItems.findIndex(item => item.key === key);
      if (index >= 0) scrollToIndex(index);
    },
    [feedItems, scrollToIndex],
  );

  const renderedOwnerGeneration = ownerGeneration.current;
  const onLayout = useCallback((event: LayoutChangeEvent) => {
    const {width, height} = event.nativeEvent.layout;
    if (!width || !height) return;
    setLayout(current =>
      current.width === width && current.height === height
        ? current
        : {width, height},
    );
  }, []);

  useEffect(() => {
    if (feedItems.length && currentIndexRef.current >= feedItems.length) {
      const last = feedItems.length - 1;
      currentIndexRef.current = last;
      setCurrentIndex(last);
      pagerRef.current?.scrollTo({index: last, animated: false});
    }
  }, [feedItems.length]);

  const onPagingStarted = useCallback(() => setPaging(true), []);
  const onPagingCancelled = useCallback(() => setPaging(false), []);

  const onPagingSettled = useCallback(
    (nextIndex: number) => {
      if (ownerGeneration.current !== renderedOwnerGeneration) return;
      setPaging(false);
      if (nextIndex < 0 || nextIndex >= feedLengthRef.current) return;
      if (nextIndex !== currentIndexRef.current) {
        void flushPendingPlaybackPositions();
        currentIndexRef.current = nextIndex;
        setCurrentIndex(nextIndex);
      }
    },
    [ownerGeneration, renderedOwnerGeneration],
  );

  return {
    currentIndex,
    currentIndexRef,
    feedLengthRef,
    layout,
    pagerRef,
    onLayout,
    onPagingCancelled,
    onPagingSettled,
    onPagingStarted,
    paging,
    requestInitialPosition,
    scrollToIndex,
    scrollToKey,
  };
};
