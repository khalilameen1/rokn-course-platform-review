import eventContract from '../src/config/contracts/product_events.json';
import {cleanUnicodeText} from '../src/utils/unicodeText';
import fc from 'fast-check';
import React from 'react';
import {Text, TextInput} from 'react-native';
import TestRenderer, {act} from 'react-test-renderer';
import {withQueryClient} from './helpers/queryClient';

const mockPage = jest.fn();
const mockTrack = jest.fn(async (_event: unknown) => undefined);
let mockSessionReady = false;
const mockStatusTitles: string[] = [];
jest.mock('@react-navigation/native', () => ({
  createNavigationContainerRef: () => ({}),
  useNavigation: () => ({navigate: jest.fn()}),
  useIsFocused: () => true,
}));
jest.mock('react-redux', () => ({useSelector: () => null}));
jest.mock('react-i18next', () => ({
  useTranslation: () => ({t: (key: string) => key}),
}));
jest.mock('../src/services/accountStorage', () => ({
  sessionIdentityKey: () => 'guest',
}));
jest.mock('../src/services/roknApi', () => ({
  getPublishedCoursesPage: (...args: unknown[]) => mockPage(...args),
  subscribeToUnavailableCourses: jest.fn(() => () => undefined),
}));
jest.mock('../src/services/productAnalytics', () => ({
  trackProductEvent: (event: unknown) => mockTrack(event),
}));
jest.mock('../src/services/searchHistory', () => ({
  getSearchHistory: jest.fn(async () => []),
  clearSearchHistory: jest.fn(async () => undefined),
  rememberSearch: jest.fn(
    async (entry: {label: string; classificationId?: string}) => [entry],
  ),
}));
jest.mock('../src/hooks/useAppActiveState', () => ({
  useAppActiveState: () => true,
  useAppForegroundState: () => true,
}));
jest.mock('../src/screens/home/useCourseAccessOverlay', () => ({
  useCourseAccessOverlay: () => ({
    courses: [],
    session: false,
    refresh: jest.fn(async () => undefined),
  }),
}));
jest.mock('../src/screens/home/useHomeEngagement', () => ({
  useHomeEngagement: () => ({}),
}));
jest.mock('../src/screens/home/HomeOverlays', () => ({
  HomeOverlays: () => null,
}));
jest.mock('../src/screens/appInitializer/StartupExperience', () => ({
  useStartupExperience: () => ({sessionReady: mockSessionReady}),
  useHomeStartupHandoff: () => undefined,
}));
jest.mock('../src/assets/SVG', () => ({
  ArrowRight: () => null,
  SearchIcon: () => null,
  NotificationIcon: () => null,
}));
jest.mock('../src/components/containers/Containers', () => {
  const ReactModule = require('react');
  const {View} = require('react-native');
  const Wrapper = ({children}: {children?: React.ReactNode}) =>
    ReactModule.createElement(View, null, children);
  return {Container: Wrapper, Content: Wrapper};
});
jest.mock('../src/components/ui/PremiumUI', () => {
  const ReactModule = require('react');
  const {Text: NativeText, View, Pressable} = require('react-native');
  return {
    SectionHeading: ({
      title,
      onAction,
    }: {
      title: string;
      onAction: () => void;
    }) =>
      ReactModule.createElement(
        Pressable,
        {onPress: onAction, accessibilityLabel: title},
        ReactModule.createElement(NativeText, null, title),
      ),
    ResponsiveFrame: ({children}: {children?: React.ReactNode}) =>
      ReactModule.createElement(View, null, children),
    StatusView: ({title}: {title: string}) => {
      mockStatusTitles.push(title);
      return ReactModule.createElement(NativeText, null, title);
    },
  };
});
jest.mock('../src/components/ui/Skeleton', () => ({
  CatalogueSkeleton: () => null,
}));
jest.mock('../src/components/view/CourseCarousel', () => () => null);
jest.mock('../src/components/view/CoursesSection', () => {
  const ReactModule = require('react');
  const {Text: NativeText, View} = require('react-native');
  return ({
    data,
    title,
  }: {
    data: {id: string; title: string}[];
    title: string;
  }) =>
    ReactModule.createElement(
      View,
      null,
      ReactModule.createElement(NativeText, null, title),
      ...data.map(course =>
        ReactModule.createElement(NativeText, {key: course.id}, course.title),
      ),
    );
});

// Keep Home, its public catalogue join, search selector and feed real. Only the
// transports and unrelated account, overlays and leaf styling are controlled.
import Home from '../src/screens/Home';

type Page = Awaited<
  ReturnType<typeof import('../src/services/roknApi').getPublishedCoursesPage>
>;
const page = (id?: string): Page => ({
  courses: id ? [{id, title: id} as Page['courses'][number]] : [],
  page: 1,
  hasMore: false,
  total: id ? 1 : 0,
  revision: 12,
  reset: false,
});
const deferred = () => {
  let resolve!: (value: Page) => void;
  let reject!: (error: Error) => void;
  const promise = new Promise<Page>((done, fail) => {
    resolve = done;
    reject = fail;
  });
  return {promise, resolve, reject};
};
const zeroEvents = () =>
  mockTrack.mock.calls.filter(
    ([event]) =>
      (event as {event_name: string}).event_name === 'search_zero_results',
  );

describe('Home renders and records only settled search results', () => {
  let renderer: TestRenderer.ReactTestRenderer | undefined;
  it('does not measure the mounted Home until session restoration settles', async () => {
    mockPage.mockResolvedValue(page());
    const renderHome = () => withQueryClient(<Home />);
    try {
      await act(async () => {
        renderer = TestRenderer.create(renderHome());
      });
      expect(mockTrack).not.toHaveBeenCalledWith(
        expect.objectContaining({event_name: 'home_viewed'}),
      );
      mockSessionReady = true;
      await act(async () => {
        renderer!.update(renderHome());
      });
      await act(async () => {
        renderer!.update(renderHome());
      });
      expect(
        mockTrack.mock.calls.filter(
          ([event]) =>
            (event as {event_name: string}).event_name === 'home_viewed',
        ),
      ).toHaveLength(1);
    } finally {
      mockSessionReady = false;
    }
  });

  const input = () => renderer!.root.findByType(TextInput);
  const mount = async () => {
    await act(async () => {
      renderer = TestRenderer.create(withQueryClient(<Home />));
    });
    await act(async () => {
      renderer!.root
        .find(
          node =>
            node.props.accessibilityLabel === 'البحث عن كورس' &&
            typeof node.props.onPress === 'function',
        )
        .props.onPress();
    });
    mockStatusTitles.length = 0;
    mockTrack.mockClear();
  };
  const type = async (value: string) => {
    await act(async () => input().props.onChangeText(value));
  };
  const request = async () => {
    await act(async () => jest.advanceTimersByTime(350));
  };
  const text = () =>
    renderer!.root
      .findAllByType(Text)
      .map(node =>
        typeof node.props.children === 'string'
          ? cleanUnicodeText(node.props.children)
          : node.props.children,
      );
  beforeEach(() => {
    jest.useFakeTimers();
    jest.clearAllMocks();
    mockStatusTitles.length = 0;
    mockPage.mockReset().mockResolvedValue(page('home'));
  });
  afterEach(async () => {
    await act(async () => renderer?.unmount());
    renderer = undefined;
    jest.useRealTimers();
  });

  it('presses a real category chip then types the same label as an independent search', async () => {
    const browse = page('home');
    browse.homeRows = [{id: '17', title: 'إدارة الأعمال', order: 1}];
    mockPage
      .mockResolvedValueOnce(browse)
      .mockResolvedValueOnce(page('تسعير المنتجات'));
    await mount();
    await act(async () => input().props.onFocus());
    const chip = renderer!.root.find(
      node =>
        node.props.accessibilityLabel === 'ابحث عن إدارة الأعمال' &&
        typeof node.props.onPress === 'function',
    );
    await act(async () => chip.props.onPress());
    expect(mockPage).toHaveBeenLastCalledWith(
      expect.objectContaining({classificationId: '17'}),
    );
    await act(async () => jest.advanceTimersByTime(1));
    expect(text()).toContain('تسعير المنتجات');

    mockPage.mockResolvedValueOnce(page('نتيجة نصية'));
    await type('اداره الاعمال');
    expect(mockPage).toHaveBeenLastCalledWith(
      expect.objectContaining({
        search: 'اداره الاعمال',
        classificationId: undefined,
      }),
    );
    await act(async () => jest.advanceTimersByTime(1));
    expect(text()).toContain('نتيجة نصية');
  });

  it('opens a row beyond the first thirty courses without loading later browse pages', async () => {
    const browse = page('home');
    browse.courses = Array.from({length: 30}, (_, index) => ({
      ...browse.courses[0],
      id: String(index + 1),
    }));
    browse.hasMore = true;
    browse.total = 31;
    browse.homeRows = [{id: '29', title: 'المونتاج', order: 2}];
    mockPage
      .mockResolvedValueOnce(browse)
      .mockResolvedValueOnce(page('دورة المونتاج'));
    await act(async () => {
      renderer = TestRenderer.create(withQueryClient(<Home />));
    });
    await act(async () => jest.advanceTimersByTime(1));
    expect(mockPage).toHaveBeenCalledTimes(1);
    expect(text()).toContain('المونتاج');
    const row = renderer!.root.find(
      node =>
        node.props.accessibilityLabel === 'المونتاج' &&
        typeof node.props.onPress === 'function',
    );
    await act(async () => row.props.onPress());
    await act(async () => jest.advanceTimersByTime(1));
    expect(mockPage).toHaveBeenCalledTimes(2);
    expect(mockPage).toHaveBeenLastCalledWith(
      expect.objectContaining({page: 1, classificationId: '29'}),
    );
    expect(text()).toContain('دورة المونتاج');
    expect(text()).not.toContain('home');
  });

  it.each([true, false])(
    'does not render or record an empty search before its reply hasMatches=%s',
    async hasMatches => {
      await mount();
      const reply = deferred();
      mockPage.mockReturnValueOnce(reply.promise);
      await type('تصميم');
      expect(mockPage).toHaveBeenCalledTimes(1);
      expect(mockStatusTitles).not.toContain('مفيش نتائج للبحث ده');
      expect(zeroEvents()).toHaveLength(0);
      await request();
      expect(zeroEvents()).toHaveLength(0);
      expect(mockStatusTitles).not.toContain('مفيش نتائج للبحث ده');
      await act(async () =>
        reply.resolve(page(hasMatches ? 'design-result' : undefined)),
      );
      if (hasMatches) {
        expect(text()).toContain('design-result');
        expect(mockStatusTitles).not.toContain('مفيش نتائج للبحث ده');
        expect(zeroEvents()).toHaveLength(0);
      } else {
        expect(text()).toContain('مفيش نتائج للبحث ده');
        expect(zeroEvents()).toHaveLength(1);
        expect(zeroEvents()[0][0]).toMatchObject({
          screen_key: 'search',
          value: 5,
        });
      }
    },
  );

  it('uses the shared metadata limit for submitting and empty results without sending search text', async () => {
    const previousLimit = eventContract.search_length_max;
    eventContract.search_length_max = 4;
    try {
      await mount();
      mockPage.mockResolvedValue(page());
      await type('تصميم');
      await act(async () => input().props.onSubmitEditing());
      await request();
      const submitted = mockTrack.mock.calls.find(
        ([event]) =>
          (event as {event_name: string}).event_name === 'search_submitted',
      )?.[0];
      expect(submitted).toEqual({
        event_name: 'search_submitted',
        screen_key: 'search',
        value: 4,
      });
      expect(zeroEvents()).toHaveLength(1);
      expect(zeroEvents()[0][0]).toEqual({
        event_name: 'search_zero_results',
        screen_key: 'search',
        value: 4,
      });
      expect(JSON.stringify(mockTrack.mock.calls)).not.toContain('تصميم');
    } finally {
      eventContract.search_length_max = previousLimit;
    }
  });

  it('shows a current failure rather than counting it as no matching courses', async () => {
    await mount();
    mockPage.mockRejectedValueOnce(new Error('offline'));
    await type('تصميم');
    await request();
    expect(text()).toContain('تعذّر البحث الآن');
    expect(mockStatusTitles).not.toContain('مفيش نتائج للبحث ده');
    expect(zeroEvents()).toHaveLength(0);
    const reply = deferred();
    mockPage.mockReturnValueOnce(reply.promise);
    await type('برمجة');
    expect(text()).not.toContain('تعذّر البحث الآن');
    expect(mockStatusTitles).not.toContain('مفيش نتائج للبحث ده');
    await request();
    await act(async () => reply.resolve(page('programming-result')));
    expect(text()).toContain('programming-result');
    expect(zeroEvents()).toHaveLength(0);
  });

  it.each(
    (['old first', 'current first'] as const).flatMap(order =>
      (['empty', 'offline', 'matches'] as const).map(outcome => ({
        order,
        outcome,
      })),
    ),
  )(
    'keeps the current search when the old reply is $outcome and returns $order',
    async ({order, outcome}) => {
      await mount();
      const old = deferred();
      const current = deferred();
      mockPage.mockReturnValueOnce(old.promise);
      await type('تصميم');
      await request();
      mockPage.mockReturnValueOnce(current.promise);
      await type('برمجة');
      await request();

      let currentVisible = false;
      for (const source of order === 'old first'
        ? ['old', 'current']
        : ['current', 'old']) {
        await act(async () => {
          if (source === 'current') {
            current.resolve(page('programming-result'));
            currentVisible = true;
          } else if (outcome === 'offline') {
            old.reject(new Error('offline'));
          } else {
            old.resolve(
              page(outcome === 'matches' ? 'design-result' : undefined),
            );
          }
        });
        expect(text().includes('programming-result')).toBe(currentVisible);
        expect(text()).not.toContain('design-result');
        expect(text()).not.toContain('تعذّر البحث الآن');
        expect(mockStatusTitles).not.toContain('مفيش نتائج للبحث ده');
        expect(zeroEvents()).toHaveLength(0);
      }
    },
  );

  it('shows only the last typed search across three overlapping requests', async () => {
    const outcome = fc.constantFrom('matches', 'empty', 'offline');
    const terms = ['تصميم', 'برمجة', 'تصوير'];
    const order = fc.shuffledSubarray([0, 1, 2], {minLength: 3, maxLength: 3});
    await fc.assert(
      fc.asyncProperty(
        order,
        fc.tuple(outcome, outcome, outcome),
        async (arrivals, outcomes) => {
          await mount();
          try {
            const replies = terms.map(() => deferred());
            for (const [index, term] of terms.entries()) {
              mockPage.mockReturnValueOnce(replies[index].promise);
              await type(term);
              await request();
            }
            let latestSettled = false;
            for (const index of arrivals) {
              const result = outcomes[index];
              await act(async () => {
                if (result === 'offline')
                  replies[index].reject(new Error('offline'));
                else
                  replies[index].resolve(
                    page(
                      result === 'matches'
                        ? terms[index] + '-result'
                        : undefined,
                    ),
                  );
              });
              if (index === 2) latestSettled = true;
              const visible = text();
              expect(visible).not.toContain(terms[0] + '-result');
              expect(visible).not.toContain(terms[1] + '-result');
              expect(visible.includes(terms[2] + '-result')).toBe(
                latestSettled && outcomes[2] === 'matches',
              );
              expect(visible.includes('تعذّر البحث الآن')).toBe(
                latestSettled && outcomes[2] === 'offline',
              );
              expect(visible.includes('مفيش نتائج للبحث ده')).toBe(
                latestSettled && outcomes[2] === 'empty',
              );
              expect(zeroEvents()).toHaveLength(
                latestSettled && outcomes[2] === 'empty' ? 1 : 0,
              );
            }
          } finally {
            await act(async () => renderer?.unmount());
            renderer = undefined;
          }
        },
      ),
      {
        numRuns: 12,
        examples: [
          [
            [2, 0, 1],
            ['offline', 'matches', 'empty'],
          ],
          [
            [1, 2, 0],
            ['empty', 'offline', 'offline'],
          ],
        ],
      },
    );
  });

  it('does not recount an accepted empty result for an equivalent Arabic spelling', async () => {
    await mount();
    mockPage.mockResolvedValueOnce(page());
    await type('إدارة');
    await request();
    expect(zeroEvents()).toHaveLength(1);
    const calls = mockPage.mock.calls.length;
    await type('اداره');
    await request();
    expect(mockPage).toHaveBeenCalledTimes(calls);
    expect(zeroEvents()).toHaveLength(1);
  });
});
