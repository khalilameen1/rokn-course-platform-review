import {useCallback, useMemo, useState} from 'react';
import {SelectedVideoTrackType} from 'react-native-video';
import type {CourseReel, VideoQuality} from '../types';
import {manifestRefreshDelayMs} from '../playbackTelemetry';
import {selectVideoSource} from './policy';

type VideoSourceSelectionOptions = {
  data: CourseReel;
  preferredQuality: VideoQuality;
};

export const useVideoSourceSelection = ({
  data,
  preferredQuality,
}: VideoSourceSelectionOptions) => {
  const [retryKey, setRetryKey] = useState(0);
  const [effectiveQuality, setEffectiveQuality] =
    useState<VideoQuality>(preferredQuality);

  const selection = useMemo(
    () =>
      selectVideoSource({
        effectiveQuality,
        qualitySources: data.qualitySources,
        videoUrl: data.videoUrl,
      }),
    [
      data.qualitySources,
      data.videoUrl,
      effectiveQuality,
    ],
  );

  const selectedVideoTrack = useMemo(
    () =>
      effectiveQuality === 'auto'
        ? {type: SelectedVideoTrackType.AUTO}
        : {
            type: SelectedVideoTrackType.RESOLUTION,
            value: Number(effectiveQuality.replace('p', '')),
          },
    [effectiveQuality],
  );

  const resetSource = useCallback((quality: VideoQuality) => {
    setEffectiveQuality(quality);
  }, []);

  const activateQuality = useCallback(
    (quality: VideoQuality) => setEffectiveQuality(quality),
    [],
  );
  const remountSource = useCallback(() => setRetryKey(value => value + 1), []);

  return {
    ...selection,
    activateQuality,
    effectiveQuality,
    remountSource,
    resetSource,
    retryKey,
    selectedVideoTrack,
    sourceRefreshRequired:
      Boolean(data.playbackSessionId) &&
      manifestRefreshDelayMs(data.playbackExpiresAt) === 0,
  };
};
