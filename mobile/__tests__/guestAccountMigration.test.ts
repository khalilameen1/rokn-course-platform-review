import AsyncStorage from '@react-native-async-storage/async-storage';
import {
  resumeCompleteGuestAccountMigration,
  stageGuestAccountMigration,
} from '../src/services/guestAccountMigration';
import {hasSeenAttachmentPrompt, markAttachmentPromptSeen} from '../src/services/attachmentPrompt';
import {getSearchHistory} from '../src/services/searchHistory';

jest.mock('../src/services/accountStorage', () => ({
  AsyncKeys: {USER_DATA: 'USER_DATA'},
  getItem: async () => ({token: 'session'}),
  extractApiToken: (user: {token: string}) => user.token,
  captureAccountSessionBoundary: async () => ({scope: 'learner', epoch: 1}),
  assertAccountSessionBoundary: jest.fn(),
  accountScopedStorageKey: async (key: string) => `${key}:learner`,
}));
jest.mock('../src/components/VideoPlayer/courseLearningApi', () => ({
  migrateGuestLearningState: async () => true,
}));
jest.mock('../src/services/productFeedback', () => ({
  migrateGuestProductFeedback: async () => true,
}));

it('keeps classified searches and the last 50 distinct events after sign-in', async () => {
  const events = Array.from({length: 52}, (_, i) => ({id: String(i)}));
  const guestSearch = {label: 'تصوير', classificationId: '1'};
  const accountSearch = {label: 'تصميم', classificationId: '2'};
  await AsyncStorage.multiSet([
    ['@rokn/product-events/v1:guest', JSON.stringify(events.slice(0, 30))],
    ['@rokn/product-events/v1:learner', JSON.stringify(events.slice(29))],
    ['@rokn/search-history/v1:guest', JSON.stringify([guestSearch])],
    ['@rokn/search-history/v1:learner', JSON.stringify([accountSearch])],
  ]);
  await stageGuestAccountMigration('guest');
  expect(await resumeCompleteGuestAccountMigration()).toBe(true);
  expect(await getSearchHistory()).toEqual([accountSearch, guestSearch]);
  expect(JSON.parse((await AsyncStorage.getItem('@rokn/product-events/v1:learner'))!))
    .toEqual(events.slice(2));
  expect(await AsyncStorage.getItem('@rokn/product-events/v1:guest')).toBeNull();
});

it('keeps account preferences and moves guest-only preferences and attachment receipts', async () => {
  await AsyncStorage.clear();
  const guest = {scope: 'guest', epoch: 1};
  const account = {scope: 'learner', epoch: 1};
  await markAttachmentPromptSeen('course/1', 'module:2', guest);
  await AsyncStorage.multiSet([
    ['@rokn/home-scroll/v1:guest', '235'],
    ['@rokn/home-scroll/v1:learner', '40'],
    ['PREF_WATCH_HISTORY:guest', 'true'],
    ['PREF_WATCH_HISTORY:learner', 'false'],
    ['PREF_NOTIFICATIONS:guest', 'false'],
    ['@rokn/course-player/v3:guest', '{}'],
  ]);
  await stageGuestAccountMigration(guest.scope);
  expect(await resumeCompleteGuestAccountMigration()).toBe(true);
  expect(await hasSeenAttachmentPrompt('course/1', 'module:2', account)).toBe(true);
  expect(await hasSeenAttachmentPrompt('course/1', 'module:2', guest)).toBe(false);
  expect(await AsyncStorage.getItem('@rokn/home-scroll/v1:learner')).toBe('40');
  expect(await AsyncStorage.getItem('PREF_WATCH_HISTORY:learner')).toBe('false');
  expect(await AsyncStorage.getItem('PREF_NOTIFICATIONS:learner')).toBe('false');
  expect(await AsyncStorage.getItem('@rokn/course-player/v3:guest')).toBeNull();
});
