import React from 'react';
import TestRenderer, {act} from 'react-test-renderer';
import {createTestQueryClient, withQueryClient} from './helpers/queryClient';

const mockPage = jest.fn();
jest.mock('../src/services/roknApi', () => ({
  getPublishedCoursesPage: (...args: unknown[]) => mockPage(...args),
  subscribeToUnavailableCourses: jest.fn(() => () => undefined),
}));

import {usePublishedCourseCatalogue} from '../src/screens/home/usePublishedCourseCatalogue';
import {searchHomeCatalogue} from '../src/screens/home/homeCatalogue';

type Catalogue = ReturnType<typeof usePublishedCourseCatalogue>;
type Page = Awaited<
  ReturnType<typeof import('../src/services/roknApi').getPublishedCoursesPage>
>;

const page = (id: string, currentPage = 1): Page => ({
  courses: [{id, title: id} as Page['courses'][number]],
  page: currentPage,
  hasMore: true,
  total: 90,
  revision: 12,
  reset: false,
});

const deferred = () => {
  let resolve!: (result: Page) => void;
  let reject!: (error: Error) => void;
  const promise = new Promise<Page>((yes, no) => {
    resolve = yes;
    reject = no;
  });
  return {promise, resolve, reject};
};

describe('home catalogue query ownership', () => {
  let current: Catalogue;
  let renderer: TestRenderer.ReactTestRenderer | undefined;
  let frames: {
    query: string;
    loading: boolean;
    error: string;
    ready: boolean;
  }[];
  const Harness = ({query}: {query: string}) => {
    current = usePublishedCourseCatalogue({
      active: true,
      appIsActive: true,
      searchQuery: query,
    });
    frames.push({
      query,
      loading: current.loading,
      error: current.error,
      ready: current.searchResultsReady,
    });
    return null;
  };
  const mount = async () => {
    await act(async () => {
      renderer = TestRenderer.create(
        withQueryClient(<Harness query="" />, client),
      );
    });
  };
  const change = async (query: string, runDebounce = true) => {
    await act(async () =>
      renderer!.update(withQueryClient(<Harness query={query} />, client)),
    );
    if (runDebounce) {
      await act(async () => jest.advanceTimersByTime(350));
    }
  };
  const resultIds = (query: string) =>
    searchHomeCatalogue({
      catalogue: current.browseCourses,
      remoteCourses: current.courses,
      loadedSearchQuery: current.loadedSearchQuery,
      searchQuery: query,
    }).map(course => course.id);

  let client = createTestQueryClient();
  beforeEach(() => {
    jest.useFakeTimers();
    client = createTestQueryClient();
    frames = [];
    mockPage.mockReset().mockResolvedValue(page('home'));
  });
  afterEach(async () => {
    if (renderer) await act(async () => renderer!.unmount());
    renderer = undefined;
    jest.useRealTimers();
  });

  it.each(['fulfilled', 'rejected'] as const)(
    'keeps restored search results when the abandoned query is %s',
    async outcome => {
      await mount();
      mockPage.mockResolvedValueOnce(page('design'));
      await change('تصميم');
      const abandoned = deferred();
      mockPage.mockReturnValueOnce(abandoned.promise);
      await change('برمجة');
      const signal = mockPage.mock.calls.at(-1)![0].signal as AbortSignal;

      await change('تصميم');
      expect(signal.aborted).toBe(true);
      expect(current.loading).toBe(false);
      expect(resultIds('تصميم')).toEqual(['design']);
      await act(async () => {
        if (outcome === 'fulfilled') abandoned.resolve(page('programming'));
        else abandoned.reject(new Error('offline'));
      });
      expect(resultIds('تصميم')).toEqual(['design']);
      expect(current.error).toBe('');

      mockPage.mockResolvedValueOnce(page('design-next', 2));
      await act(async () => current.loadMore());
      expect(mockPage).toHaveBeenLastCalledWith(
        expect.objectContaining({search: 'تصميم', page: 2, revision: 12}),
      );
      expect(resultIds('تصميم')).toEqual(['design', 'design-next']);
    },
  );

  it('reuses the loaded result when only the suffix beyond the search limit changes', async () => {
    const prefix = 'س'.repeat(120);
    await mount();
    mockPage.mockResolvedValueOnce(page('design'));
    await change(prefix + 'أ');
    await change(prefix + 'ب');
    expect(mockPage).toHaveBeenCalledTimes(2);
    expect(mockPage).toHaveBeenLastCalledWith(
      expect.objectContaining({search: prefix}),
    );
    expect(resultIds(prefix + 'ب')).toEqual(['design']);
  });

  it('cancels the debounce when returning to the loaded query without a new request', async () => {
    await mount();
    mockPage.mockResolvedValueOnce(page('design'));
    await change('تصميم');
    await change('برمجة', false);
    await change('تصميم');
    expect(mockPage).toHaveBeenCalledTimes(2);
    expect(current.loading).toBe(false);
    expect(resultIds('تصميم')).toEqual(['design']);
  });

  it('does not confuse an empty query with a successfully loaded home page', async () => {
    // The home read is not abandoned by a search: returning to Home waits
    // for that same read instead of treating the empty query as loaded.
    const initial = deferred();
    mockPage.mockReturnValueOnce(initial.promise);
    await mount();
    const abandoned = deferred();
    mockPage.mockReturnValueOnce(abandoned.promise);
    await change('تصميم');
    await change('');
    expect(mockPage).toHaveBeenCalledTimes(2);
    expect(current.loading).toBe(true);
    expect(current.browseCourses).toEqual([]);
    await act(async () => {
      initial.resolve(page('home'));
      abandoned.resolve(page('design'));
    });
    expect(current.loading).toBe(false);
    expect(current.browseCourses.map(course => course.id)).toEqual(['home']);
  });

  it('does not append the previous search while the next search is debouncing', async () => {
    await mount();
    mockPage.mockResolvedValueOnce(page('design'));
    await change('تصميم');
    await change('برمجة', false);
    await act(async () => current.loadMore());
    expect(mockPage).toHaveBeenCalledTimes(2);
    mockPage.mockResolvedValueOnce(page('programming'));
    await act(async () => jest.advanceTimersByTime(350));
    expect(resultIds('برمجة')).toEqual(['programming']);
  });

  it('keeps loaded search results even when the home page never loaded', async () => {
    mockPage.mockRejectedValueOnce(new Error('offline'));
    await mount();
    mockPage.mockResolvedValueOnce(page('design'));
    await change('تصميم');
    const abandoned = deferred();
    mockPage.mockReturnValueOnce(abandoned.promise);
    await change('برمجة');
    expect(resultIds('برمجة')).toEqual([]);
    await change('تصميم');
    expect(resultIds('تصميم')).toEqual(['design']);
    expect(current.loading).toBe(false);
    await act(async () => abandoned.resolve(page('programming')));
    expect(resultIds('تصميم')).toEqual(['design']);
  });

  it('retains pagination for loaded results when another search fails', async () => {
    await mount();
    mockPage.mockResolvedValueOnce(page('design'));
    await change('تصميم');
    mockPage.mockResolvedValueOnce(page('design-second', 2));
    await act(async () => current.loadMore());
    mockPage.mockRejectedValueOnce(new Error('offline'));
    await change('برمجة');
    expect(current.error).not.toBe('');
    await change('تصميم');
    expect(current.error).toBe('');
    mockPage.mockResolvedValueOnce(page('design-third', 3));
    await act(async () => current.loadMore());
    expect(mockPage).toHaveBeenLastCalledWith(
      expect.objectContaining({search: 'تصميم', page: 3, revision: 12}),
    );
    expect(resultIds('تصميم')).toEqual([
      'design',
      'design-second',
      'design-third',
    ]);
  });

  it('projects a new search as pending on its first render before the debounce effect', async () => {
    await mount();
    const replies = deferred();
    mockPage.mockReturnValueOnce(replies.promise);
    await change('تصميم', false);
    expect(frames.filter(frame => frame.query === 'تصميم')).not.toHaveLength(0);
    expect(frames.filter(frame => frame.query === 'تصميم')).toEqual(
      expect.arrayContaining([
        {query: 'تصميم', loading: true, error: '', ready: false},
      ]),
    );
    expect(
      frames
        .filter(frame => frame.query === 'تصميم')
        .every(frame => frame.loading && !frame.error && !frame.ready),
    ).toBe(true);
    expect(mockPage).toHaveBeenCalledTimes(1);
    await act(async () => jest.advanceTimersByTime(350));
    expect(current.loading).toBe(true);
    await act(async () => replies.resolve(page('design')));
    expect(current.loading).toBe(false);
    expect(current.searchResultsReady).toBe(true);
  });

  it('does not expose a preceding query failure as the next query result', async () => {
    await mount();
    mockPage.mockRejectedValueOnce(new Error('offline'));
    await change('تصميم');
    expect(current.loading).toBe(false);
    expect(current.error).not.toBe('');
    expect(current.searchResultsReady).toBe(false);
    await change('برمجة', false);
    expect(
      frames
        .filter(frame => frame.query === 'برمجة')
        .every(frame => frame.loading && !frame.error && !frame.ready),
    ).toBe(true);
    mockPage.mockResolvedValueOnce({
      ...page('unused'),
      courses: [],
      total: 0,
      hasMore: false,
    });
    await act(async () => jest.advanceTimersByTime(350));
    expect(current.searchResultsReady).toBe(true);
    expect(current.error).toBe('');
    expect(resultIds('برمجة')).toEqual([]);
  });

  it('restores completed results immediately while abandoning the other query', async () => {
    await mount();
    mockPage.mockResolvedValueOnce(page('design'));
    await change('تصميم');
    const abandoned = deferred();
    mockPage.mockReturnValueOnce(abandoned.promise);
    await change('برمجة');
    const begin = frames.length;
    await change('تصميم', false);
    expect(
      frames
        .slice(begin)
        .every(frame => !frame.loading && !frame.error && frame.ready),
    ).toBe(true);
    expect(resultIds('تصميم')).toEqual(['design']);
    await act(async () => abandoned.resolve(page('old-programming')));
    expect(resultIds('تصميم')).toEqual(['design']);
  });
});
