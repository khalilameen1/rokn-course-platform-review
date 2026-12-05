import {useCallback, useRef, useState} from 'react';
import type {VideoRef} from 'react-native-video';
import {selectVideoTimeline} from './policy';

type TimelineOptions = {
  initialDuration: number;
  initialPosition: number;
  videoRef: React.RefObject<VideoRef | null>;
};

export const useVideoTimelineController = ({
  initialDuration,
  initialPosition,
  videoRef,
}: TimelineOptions) => {
  const lastPositionRef = useRef(initialPosition);
  const durationRef = useRef(initialDuration);
  const pendingSeekRef = useRef<number | null>(null);
  const pendingSeekStartedAtRef = useRef<number | null>(null);
  const [duration, setDuration] = useState(initialDuration);
  const [bufferedTime, setBufferedTime] = useState(0);
  const [currentTime, setCurrentTime] = useState(initialPosition);
  const [previewTime, setPreviewTime] = useState<number | null>(null);
  const [trackWidth, setTrackWidth] = useState(0);

  const seekTo = useCallback(
    (seconds: number) => {
      const target = Math.max(0, seconds);
      pendingSeekRef.current = target;
      pendingSeekStartedAtRef.current = Date.now();
      lastPositionRef.current = target;
      videoRef.current?.seek(target);
    },
    [videoRef],
  );

  const resetTimeline = useCallback(
    (position: number, declaredDuration: number) => {
      lastPositionRef.current = position;
      durationRef.current = declaredDuration;
      pendingSeekRef.current = null;
      pendingSeekStartedAtRef.current = null;
      setCurrentTime(position);
      setDuration(declaredDuration);
      setBufferedTime(0);
      setPreviewTime(null);
    },
    [],
  );

  const finishScrub = useCallback(
    (value: number) => {
      setPreviewTime(null);
      if (!duration || !Number.isFinite(value)) return;
      const seconds = Math.max(0, Math.min(duration, value));
      seekTo(seconds);
      setCurrentTime(seconds);
    },
    [duration, seekTo],
  );

  const timeline = selectVideoTimeline({
    bufferedTime,
    currentTime,
    duration,
    previewTime,
  });

  const seekBy = useCallback(
    (offsetSeconds: number) => {
      if (!duration) return;
      const seconds = Math.max(
        0,
        Math.min(duration, timeline.displayedTime + offsetSeconds),
      );
      finishScrub(seconds);
    },
    [duration, timeline.displayedTime, finishScrub],
  );

  return {
    currentTime,
    duration,
    durationRef,
    lastPositionRef,
    finishScrub,
    pendingSeekRef,
    pendingSeekStartedAtRef,
    previewTime,
    resetTimeline,
    seekBy,
    seekTo,
    setBufferedTime,
    setCurrentTime,
    setDuration,
    setPreviewTime,
    setTrackWidth,
    timeline,
    trackWidth,
  };
};
