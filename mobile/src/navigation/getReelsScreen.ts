// React Native provides idle callbacks at runtime but omits them from its TS globals.
declare function requestIdleCallback(callback: () => void): number;
declare function cancelIdleCallback(id: number): void;

export const getReelsScreen = (): typeof import('../screens/Reels').default =>
  require('../screens/Reels').default;

export const preloadReelsScreenWhenIdle = (onIdle?: () => void) => {
  if (typeof requestIdleCallback !== 'function') return;
  const idle = requestIdleCallback(() => {
    getReelsScreen();
    onIdle?.();
  });
  return () => cancelIdleCallback(idle);
};
