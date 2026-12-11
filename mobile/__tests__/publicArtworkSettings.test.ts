import AsyncStorage from '@react-native-async-storage/async-storage';
import {roknApiUrl} from '../src/constants/apiBaseUrl';
import {getPublicAppSettings} from '../src/services/publicAppSettings';
import {queryClient} from '../src/services/query/queryClient';
import {publicQueryKeys} from '../src/services/query/queryKeys';
import {
  attachQueryPersistence,
  PUBLIC_QUERY_CACHE_KEY,
  type QueryPersistence,
} from '../src/services/query/queryPersistence';
import {publicQuerySnapshot} from './helpers/publicQuerySnapshot';

const mockGet = jest.fn();
jest.mock('../src/constants/api', () => ({
  publicRequest: {get: (...args: unknown[]) => mockGet(...args)},
}));
const key = publicQueryKeys.appSettings(roknApiUrl);
const seed = (value: unknown) =>
  AsyncStorage.setItem(PUBLIC_QUERY_CACHE_KEY, publicQuerySnapshot(key, value));
let persistence: QueryPersistence;
describe('Public artwork settings', () => {
  beforeEach(async () => {
    mockGet.mockReset();
    await AsyncStorage.clear();
    persistence = attachQueryPersistence(queryClient, {throttleTime: 0});
  });
  afterEach(async () => {
    await persistence.restorePublic();
    persistence.dispose();
    await new Promise(resolve => setTimeout(resolve, 15));
    queryClient.clear();
    jest.restoreAllMocks();
  });
  it('normalizes known artwork URLs and ignores unsafe or unknown fields', async () => {
    mockGet.mockResolvedValue({
      data: {
        data: {
          revision: 'new',
          artwork: {
            coin: 'https://rokn.test/coin.png',
            // eslint-disable-next-line no-script-url -- adversarial URL fixture
            coin_stack: 'javascript:alert(1)',
            badge_junior: 'https://user:secret@rokn.test/a.png',
            badge_mid: 'https://rokn.test/mid.png',
            unknown: 'https://rokn.test/extra.png',
          },
        },
      },
    });
    const result = await getPublicAppSettings();
    expect(result.artwork).toEqual({
      coin: 'https://rokn.test/coin.png',
      coin_stack: undefined,
      badge_junior: undefined,
      badge_mid: 'https://rokn.test/mid.png',
      badge_senior: undefined,
    });
    expect(queryClient.getQueryData(key)).toMatchObject({settings: result});
  });
  it('can use a recent cached dashboard image while offline', async () => {
    await seed({
      savedAt: Date.now() - 120000,
      settings: {artwork: {coin: 'https://rokn.test/cached.png'}},
    });
    mockGet.mockRejectedValue(new Error('offline'));
    expect((await getPublicAppSettings()).artwork?.coin).toBe(
      'https://rokn.test/cached.png',
    );
  });

  it('keeps default identities only for the matching safe artwork source', async () => {
    mockGet.mockResolvedValue({
      data: {
        data: {
          artwork: {
            coin: 'https://rokn.test/coin.png',
            coin_stack: 'https://rokn.test/default-stack.png',
            badge_mid: 'https://rokn.test/mid.png',
          },
          artwork_defaults: {
            coin: 'https://rokn.test/old-coin.png',
            coin_stack: 'https://rokn.test/default-stack.png',
            badge_mid: 'http://rokn.test/mid.png',
            unknown: 'https://rokn.test/extra.png',
          },
        },
      },
    });
    expect((await getPublicAppSettings()).artwork_defaults).toEqual({
      coin: undefined,
      coin_stack: 'https://rokn.test/default-stack.png',
      badge_junior: undefined,
      badge_mid: undefined,
      badge_senior: undefined,
    });
  });

  it('retains validated default identity with a cached offline snapshot', async () => {
    const stack = 'https://rokn.test/default-stack.png';
    await seed({
      savedAt: Date.now() - 120000,
      settings: {
        artwork: {coin_stack: stack},
        artwork_defaults: {coin_stack: stack},
      },
    });
    mockGet.mockRejectedValue(new Error('offline'));
    expect((await getPublicAppSettings()).artwork_defaults?.coin_stack).toBe(
      stack,
    );
  });

  it('returns fetched settings even when device storage is unavailable', async () => {
    jest
      .spyOn(AsyncStorage, 'getItem')
      .mockRejectedValue(new Error('storage unavailable'));
    jest
      .spyOn(AsyncStorage, 'setItem')
      .mockRejectedValue(new Error('storage unavailable'));
    mockGet.mockResolvedValue({data: {data: {revision: 'online'}}});
    await expect(getPublicAppSettings()).resolves.toMatchObject({
      revision: 'online',
    });
  });

  it('honors invalidation before the previous freshness interval ends', async () => {
    mockGet
      .mockResolvedValueOnce({data: {data: {revision: 'prior'}}})
      .mockResolvedValueOnce({data: {data: {revision: 'published'}}});
    await expect(getPublicAppSettings()).resolves.toMatchObject({
      revision: 'prior',
    });
    await queryClient.invalidateQueries({queryKey: key, exact: true});
    await expect(getPublicAppSettings()).resolves.toMatchObject({
      revision: 'published',
    });
  });
});
