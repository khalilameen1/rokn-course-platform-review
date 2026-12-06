// The OS delivers links and push responses on separate listeners.
let source: 'link' | 'notification' | undefined;
let cancelNotification: (() => void) | undefined;

export const latestExternalTap = () => source;

export const recordLinkTap = () => {
  source = 'link';
  cancelNotification?.();
  cancelNotification = undefined;
};

export const recordNotificationTap = (onLink: () => void) => {
  source = 'notification';
  cancelNotification = onLink;
};
