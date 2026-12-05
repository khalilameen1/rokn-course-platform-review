import AsyncStorage from '@react-native-async-storage/async-storage';
import {
  resumeCompleteGuestAccountMigration,
  stageGuestAccountMigration,
} from '../src/services/guestAccountMigration';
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
