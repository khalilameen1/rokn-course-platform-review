// The OS delivers links and push responses on separate listeners.
let source: 'link' | 'notification' | 'restoredNotification' | undefined;
let cancelNotification: (() => void) | undefined;

export const latestExternalTap = () => source;

export const recordLinkTap = () => {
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
  source = restored ? 'restoredNotification' : 'notification';
  cancelNotification = onLink;
};
