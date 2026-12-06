// The OS delivers links and push responses on separate listeners.
let source: 'link' | 'notification' | 'restoredNotification' | undefined;
let cancelNotification: (() => void) | undefined;

let externalTapSequence = 0;
export const externalNavigationVersion = () => externalTapSequence;

export const latestExternalTap = () => source;

export const recordLinkTap = () => {
  externalTapSequence += 1;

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
  if (!restored) externalTapSequence += 1;

  source = restored ? 'restoredNotification' : 'notification';
  cancelNotification = onLink;
};
