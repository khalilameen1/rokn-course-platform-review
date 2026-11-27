import AsyncStorage from '@react-native-async-storage/async-storage';
import {getSearchHistory, rememberSearch} from '../src/services/searchHistory';

jest.mock('../src/services/accountStorage', () => ({
  captureAccountSessionBoundary: async () => ({scope: 'learner', epoch: 1}),
  assertAccountSessionBoundary: jest.fn(),
  accountScopedStorageKey: async (key: string) => key,
}));

it('reopens a saved category with its ID and keeps earlier plain searches readable', async () => {
  await AsyncStorage.setItem('@rokn/search-history/v1', JSON.stringify(['مونتاج']));
  const category = {label: 'تصميم', classificationId: '7'};
  await rememberSearch(category);
  expect(await getSearchHistory()).toEqual([category, {label: 'مونتاج'}]);

  await rememberSearch({label: 'تصميم'});
  expect(await getSearchHistory()).toEqual([{label: 'تصميم'}, {label: 'مونتاج'}]);
});
