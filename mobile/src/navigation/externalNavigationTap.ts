import {serverNowMs} from '../utils/serverClock';

// The OS delivers links and push responses on separate listeners.
let source: 'link' | 'notification' | 'restoredNotification' | undefined;
let cancelNotification: (() => void) | undefined;

let externalTapSequence = 0;
let tappedAt: number | undefined;
export const externalNavigationVersion = () => externalTapSequence;
export const externalNavigationTapSince = (version: number) =>
  version === externalTapSequence ? undefined : tappedAt;

const advanceTap = () => {
  externalTapSequence += 1;
  tappedAt = serverNowMs();
};

export const latestExternalTap = () => source;

export const recordLinkTap = () => {
  advanceTap();

  source = 'link';
  cancelNotification?.();
  cancelNotification = undefined;
};

export const recordLaunchLink = () => {
  if (source === 'notification' || source === 'link') return false;
  recordLinkTap();
  return true;
};

export const recordNotificationTap = (onLink: () => void, restored = false) => {
  if (!restored) advanceTap();

  source = restored ? 'restoredNotification' : 'notification';
  cancelNotification = onLink;
};
