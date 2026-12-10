import AsyncStorage from '@react-native-async-storage/async-storage';
import {
  resumeCompleteGuestAccountMigration,
  stageGuestAccountMigration,
} from '../src/services/guestAccountMigration';
import {hasSeenAttachmentPrompt} from '../src/services/attachmentPrompt';
import {getSearchHistory} from '../src/services/searchHistory';

jest.mock('../src/services/accountStorage', () => ({
  AsyncKeys: {USER_DATA: 'USER_DATA'},
  getItem: async () => ({token: 'session'}),
  extractApiToken: (user: {token: string}) => user.token,
  captureAccountSessionBoundary: async () => ({scope: 'learner', epoch: 1}),
  assertAccountSessionBoundary: jest.fn(),
  accountScopedStorageKey: async (key: string) => `${key}:learner`,
}));
jest.mock('../src/services/courseLearningApi', () => ({
  migrateGuestLearningState: async () => true,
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
  expect(
    JSON.parse(
      (await AsyncStorage.getItem('@rokn/product-events/v1:learner'))!,
    ),
  ).toEqual(events.slice(2));
  expect(
    await AsyncStorage.getItem('@rokn/product-events/v1:guest'),
  ).toBeNull();
});

it('keeps account preferences and moves guest-only preferences and attachment receipts', async () => {
  await AsyncStorage.clear();
  const guest = {scope: 'guest', epoch: 1};
  const account = {scope: 'learner', epoch: 1};
  const receiptKey = 'course-attachment-prompt-seen:v1:guest:course%2F1:course';
  const retiredKey =
    'course-attachment-prompt-seen:v1:guest:course%2F2:module%3A2';
  await AsyncStorage.multiSet([
    [receiptKey, '1'],
    [retiredKey, '1'],
  ]);
  await AsyncStorage.multiSet([
    ['@rokn/home-scroll/v1:guest', '235'],
    ['PREF_WATCH_HISTORY:guest', 'true'],
    ['PREF_WATCH_HISTORY:learner', 'false'],
    ['PREF_NOTIFICATIONS:guest', 'false'],
    ['@rokn/course-player/v3:guest', '{}'],
  ]);
  await stageGuestAccountMigration(guest.scope);
  expect(await resumeCompleteGuestAccountMigration()).toBe(true);
  expect(await hasSeenAttachmentPrompt('course/1', account)).toBe(true);
  expect(await hasSeenAttachmentPrompt('course/1', guest)).toBe(false);
  expect(
    await AsyncStorage.getItem(retiredKey.replace(':guest:', ':learner:')),
  ).toBeNull();
  expect(await AsyncStorage.getItem('@rokn/home-scroll/v1:learner')).toBeNull();
  expect(await AsyncStorage.getItem('PREF_WATCH_HISTORY:learner')).toBe(
    'false',
  );
  expect(await AsyncStorage.getItem('PREF_NOTIFICATIONS:learner')).toBe(
    'false',
  );
  expect(await AsyncStorage.getItem('@rokn/course-player/v3:guest')).toBeNull();
});
