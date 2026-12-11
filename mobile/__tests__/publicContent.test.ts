const mockGet = jest.fn();
import AsyncStorage from '@react-native-async-storage/async-storage';
import {roknApiUrl} from '../src/constants/apiBaseUrl';
import {queryClient} from '../src/services/query/queryClient';
import {publicQueryKeys} from '../src/services/query/queryKeys';
import {
  attachQueryPersistence,
  PUBLIC_QUERY_CACHE_KEY,
  type QueryPersistence,
} from '../src/services/query/queryPersistence';
import {publicQuerySnapshot} from './helpers/publicQuerySnapshot';

jest.mock('../src/constants/api', () => ({
  publicRequest: {get: (...args: unknown[]) => mockGet(...args)},
}));
jest.mock('../src/utils/serverClock', () => ({
  serverNowMs: () => 1_000_000,
  isServerTimestampFresh: (saved: number, ttl: number) =>
    saved <= 1_000_000 && 1_000_000 - saved <= ttl,
}));

import {
  bundledPublicContent,
  getPublicContent,
  type PublicContentPage,
} from '../src/services/publicContent';

const key = (page: PublicContentPage) =>
  publicQueryKeys.contentPage(roknApiUrl, page);
const seed = (page: PublicContentPage, value: unknown) =>
  AsyncStorage.setItem(
    PUBLIC_QUERY_CACHE_KEY,
    publicQuerySnapshot(key(page), value),
  );
let persistence: QueryPersistence;

describe('shared public documents', () => {
  it('explains when questions and projects are sent in the offline policy', () => {
    const privacy = bundledPublicContent('privacy');
    const body = privacy.sections.flatMap(section => section.body).join('\n');
    expect(body).toContain('نرسل سؤالك عند الضغط على إرسال');
    expect(body).toContain(
      'فتح الشات أو قراءة تقرير محفوظ لا يرسل طلبًا جديدًا',
    );
    expect(body).toContain('إلى خدمة بحث خارجية');
    expect(privacy.last_updated).toContain('٢٧ نوفمبر ٢٠٢٦');
  });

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

  it('uses application content from the API instead of an older screen constant', async () => {
    const content = {
      ...bundledPublicContent('privacy'),
      intro_text: 'نص السيرفر الحالي',
    };
    mockGet.mockResolvedValue({data: {data: {source: 'application', content}}});
    expect(await getPublicContent('privacy')).toMatchObject(content);
    expect(mockGet).toHaveBeenCalledWith('content/pages/privacy', {
      skipAuthorization: true,
      headers: {'Accept-Language': 'ar'},
    });
    expect(queryClient.getQueryData(key('privacy'))).toMatchObject({
      document: content,
    });
  });

  it('shows a dashboard document without mixing in a stale intro or date', async () => {
    mockGet.mockResolvedValue({
      data: {
        data: {
          source: 'dashboard',
          title: 'سياسة الخصوصية',
          managed_body: 'نص منشور\n2 < 5 and 7 > 3 &copy;',
        },
      },
    });
    expect(await getPublicContent('privacy')).toMatchObject({
      intro_text: '',
      last_updated: '',
      closing: '',
      sections: [{title: '', body: ['نص منشور', '2 < 5 and 7 > 3 &copy;']}],
    });
  });

  it('replaces a cached dashboard body when the server returns to application content', async () => {
    await seed('terms', {
      document: {...bundledPublicContent('terms'), intro_text: 'نص قديم'},
      savedAt: 900_000,
    });
    mockGet.mockResolvedValue({
      data: {
        data: {source: 'application', content: bundledPublicContent('terms')},
      },
    });
    expect(await getPublicContent('terms')).toMatchObject(
      bundledPublicContent('terms'),
    );
    expect(queryClient.getQueryData(key('terms'))).toMatchObject({
      document: bundledPublicContent('terms'),
    });
  });

  it('displays the saved policy before a delayed refresh completes', async () => {
    const saved = {
      ...bundledPublicContent('privacy'),
      intro_text: 'النص المحفوظ',
    };
    await seed('privacy', {document: saved, savedAt: 900_000});
    let finish!: (response: unknown) => void;
    mockGet.mockReturnValue(
      new Promise(resolve => {
        finish = resolve;
      }),
    );
    let show!: (value: unknown) => void;
    const firstVisible = new Promise(resolve => {
      show = resolve;
    });
    const refresh = getPublicContent('privacy', snapshot => {
      if (snapshot.intro_text === saved.intro_text) show(snapshot);
    });
    expect(await firstVisible).toEqual(saved);
    finish({data: {source: 'dashboard', managed_body: 'النص الأحدث'}});
    expect((await refresh).sections[0].body).toEqual(['النص الأحدث']);
  });

  it('keeps a fresh cached document without fetching again', async () => {
    const document = {
      ...bundledPublicContent('about'),
      intro_text: '2 < 5 and 7 > 3 &copy;',
    };
    await seed('about', {document, savedAt: 990_000});
    await persistence.restorePublic();
    expect(await getPublicContent('about')).toEqual(document);
    expect(mockGet).not.toHaveBeenCalled();
  });

  it('keeps usable recent content offline', async () => {
    mockGet.mockRejectedValue(new Error('offline'));
    await seed('privacy', {
      document: {...bundledPublicContent('privacy'), intro_text: 'منشور حديث'},
      savedAt: 900_000,
    });
    expect((await getPublicContent('privacy')).intro_text).toBe('منشور حديث');
  });

  it('does not restore expired or malformed content offline', async () => {
    mockGet.mockRejectedValue(new Error('offline'));
    await seed('privacy', {
      document: {...bundledPublicContent('privacy'), intro_text: 'منتهي'},
      savedAt: -100_000_000,
    });
    expect(await getPublicContent('privacy')).toEqual(
      bundledPublicContent('privacy'),
    );
    queryClient.removeQueries({queryKey: key('privacy')});
    persistence.dispose();
    await new Promise(resolve => setTimeout(resolve, 15));
    persistence = attachQueryPersistence(queryClient, {throttleTime: 0});
    await seed('privacy', {
      document: {title: 'بيانات تالفة'},
      savedAt: 900_000,
    });
    expect(await getPublicContent('privacy')).toEqual(
      bundledPublicContent('privacy'),
    );
  });

  it('still returns the server document if local storage fails', async () => {
    jest.spyOn(AsyncStorage, 'getItem').mockRejectedValue(new Error('storage'));
    jest.spyOn(AsyncStorage, 'setItem').mockRejectedValue(new Error('storage'));
    const content = {...bundledPublicContent('returns'), intro_text: 'نص جديد'};
    mockGet.mockResolvedValue({data: {data: {source: 'application', content}}});
    expect(await getPublicContent('returns')).toMatchObject(content);
  });
});
