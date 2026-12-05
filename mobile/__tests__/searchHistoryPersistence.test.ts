import {captureAccountSessionBoundary} from '../src/services/accountStorage';
import AsyncStorage from '@react-native-async-storage/async-storage';
import {
  getSearchHistory,
  mergeGuestSearchHistory,
  rememberSearch,
} from '../src/services/searchHistory';

jest.mock('../src/services/accountStorage', () => ({
  captureAccountSessionBoundary: async () => ({scope: 'learner', epoch: 1}),
  assertAccountSessionBoundary: jest.fn(),
  accountScopedStorageKey: async (key: string) => `${key}:learner`,
}));

it('reopens a saved category with its ID and keeps earlier plain searches readable', async () => {
  await AsyncStorage.setItem(
    '@rokn/search-history/v1:learner',
    JSON.stringify(['مونتاج']),
  );
  const category = {label: 'تصميم', classificationId: '7'};
  await rememberSearch(category);
  expect(await getSearchHistory()).toEqual([category, {label: 'مونتاج'}]);

  await rememberSearch({label: 'تصميم'});
  expect(await getSearchHistory()).toEqual([
    {label: 'تصميم'},
    {label: 'مونتاج'},
  ]);
});

it('merges guest and account searches by category and can resume after a failed write', async () => {
  const accountKey = '@rokn/search-history/v1:learner';
  const guestKey = '@rokn/search-history/v1:guest';
  const first = {label: 'تصميم', classificationId: '1'};
  const second = {label: 'تصميم', classificationId: '2'};
  await AsyncStorage.setItem(accountKey, JSON.stringify([first]));
  await AsyncStorage.setItem(
    guestKey,
    JSON.stringify([second, first, 'مونتاج']),
  );
  const boundary = await captureAccountSessionBoundary();
  jest
    .spyOn(AsyncStorage, 'setItem')
    .mockRejectedValueOnce(new Error('storage full'));
  await expect(mergeGuestSearchHistory('guest', boundary)).rejects.toThrow(
    'storage full',
  );
  expect(await AsyncStorage.getItem(guestKey)).toBeTruthy();
  await mergeGuestSearchHistory('guest', boundary);
  await mergeGuestSearchHistory('guest', boundary);
  expect(await getSearchHistory()).toEqual([first, second, {label: 'مونتاج'}]);
  expect(await AsyncStorage.getItem(guestKey)).toBeNull();
  await rememberSearch(second);
  expect(await getSearchHistory()).toEqual([second, first, {label: 'مونتاج'}]);
});
