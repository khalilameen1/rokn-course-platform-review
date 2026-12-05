export const WATCH_HISTORY_ENABLED_KEY = 'PREF_WATCH_HISTORY';
export const REMINDER_ENABLED_KEY = 'PREF_NOTIFICATIONS';
export const MARKETING_NOTIFICATIONS_KEY = 'PREF_MARKETING_NOTIFICATIONS';

export const PLAYER_STATE_KEY = '@rokn/course-player/v3';
export const playerStateKey = (scope: string) => `${PLAYER_STATE_KEY}:${scope}`;
export const homeScrollKey = (scope: string) => `@rokn/home-scroll/v1:${scope}`;
