import {useCallback, useEffect, useMemo, useState} from 'react';
import {Gesture} from 'react-native-gesture-handler';
import {clamp, useAnimatedStyle, useSharedValue} from 'react-native-reanimated';
import {scheduleOnRN} from 'react-native-worklets';

export const MAX_VIDEO_ZOOM = 3;
const ZOOM_SNAP_BACK = 1.05;

export const clampVideoPan = (scale: number, offset: number, extent: number) => {
  'worklet';
  const limit = Math.max(0, (extent * (scale - 1)) / 2);
  return clamp(offset, -limit, limit);
};

export const useVideoZoom = ({
  active,
  height,
  width,
}: {
  active: boolean;
  height: number;
  width: number;
}) => {
  const scale = useSharedValue(1);
  const x = useSharedValue(0);
  const y = useSharedValue(0);
  const anchor = useSharedValue({scale: 1, x: 0, y: 0});
  const panStart = useSharedValue({x: 0, y: 0});
  const pinching = useSharedValue(false);
  const [zoomed, setZoomed] = useState(false);

  const reset = useCallback(() => {
    x.value = 0;
    y.value = 0;
    scale.value = 1;
    setZoomed(false);
  }, [scale, x, y]);

  useEffect(() => {
    if (!active) reset();
  }, [active, reset]);

  const gesture = useMemo(() => {
    const pinch = Gesture.Pinch()
      .enabled(active)
      .onStart(event => {
        pinching.value = true;
        anchor.value = {
          scale: scale.value,
          x: (event.focalX - width / 2 - x.value) / scale.value,
          y: (event.focalY - height / 2 - y.value) / scale.value,
        };
      })
      .onUpdate(event => {
        const next = clamp(anchor.value.scale * event.scale, 1, MAX_VIDEO_ZOOM);
        scale.value = next;
        x.value = clampVideoPan(next, event.focalX - width / 2 - anchor.value.x * next, width);
        y.value = clampVideoPan(next, event.focalY - height / 2 - anchor.value.y * next, height);
      })
      .onFinalize(() => {
        if (!pinching.value) return;
        pinching.value = false;
        if (scale.value < ZOOM_SNAP_BACK) {
          scale.value = 1;
          x.value = 0;
          y.value = 0;
        }
        scheduleOnRN(setZoomed, scale.value > 1);
      });
    const pan = Gesture.Pan()
      .enabled(active)
      .minPointers(2)
      .averageTouches(true)
      .onStart(() => {
        panStart.value = {x: x.value, y: y.value};
      })
      .onUpdate(event => {
        if (event.numberOfPointers < 2 || pinching.value || scale.value <= 1) return;
        x.value = clampVideoPan(scale.value, panStart.value.x + event.translationX, width);
        y.value = clampVideoPan(scale.value, panStart.value.y + event.translationY, height);
      });
    return Gesture.Simultaneous(pinch, pan);
  }, [active, anchor, height, panStart, pinching, scale, width, x, y]);

  const style = useAnimatedStyle(() => ({
    transform: [{translateX: x.value}, {translateY: y.value}, {scale: scale.value}],
  }));

  return {gesture, reset, style, zoomed};
};
