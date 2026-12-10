import {useWindowDimensions} from 'react-native';

/** Caption and transient save feedback share one position above the seek bar. */
export const useReelOverlayLayout = (bottomInset = 0) => {
  const {height, fontScale} = useWindowDimensions();
  const compact = height < 620 || fontScale > 1.25;
  return {compact, bottom: (compact ? 34 : 48) + bottomInset};
};
