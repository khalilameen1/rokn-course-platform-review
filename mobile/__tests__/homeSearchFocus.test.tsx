import React from 'react';
import {TextInput} from 'react-native';
import TestRenderer, {act} from 'react-test-renderer';

const mockNavigate = jest.fn();
const mockCampaignTarget = jest.fn();
let mockOpenCampaign: (course: {id: string}) => unknown;
jest.mock('@react-navigation/native', () => ({
  useNavigation: () => ({navigate: mockNavigate}),
  useIsFocused: () => true,
}));
jest.mock('react-redux', () => ({useSelector: () => null}));
jest.mock('react-i18next', () => ({
  useTranslation: () => ({t: (key: string) => key}),
}));
jest.mock('../src/services/accountStorage', () => ({
  sessionIdentityKey: () => 'guest',
}));
jest.mock('../src/services/productAnalytics', () => ({
  trackProductEvent: jest.fn(async () => undefined),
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
jest.mock('../src/screens/home/useHomeCatalogue', () => ({
  useHomeCatalogue: () => ({
    campaignPlaybackTarget: mockCampaignTarget,
    catalogue: [],
    remoteCourses: [],
    loading: false,
    error: '',
    handleScroll: jest.fn(),
    serverSession: false,
  }),
}));
jest.mock('../src/screens/home/useHomeEngagement', () => ({
  useHomeEngagement: ({openCourse}: {openCourse: typeof mockOpenCampaign}) => {
    mockOpenCampaign = openCourse;
    return {};
  },
}));
jest.mock('../src/screens/home/HomeCatalogueFeed', () => () => null);
jest.mock('../src/screens/home/HomeOverlays', () => ({
  HomeOverlays: () => null,
}));
jest.mock('../src/components/search/SearchAssist', () => {
  const {createElement} = require('react');
  const {Text} = require('react-native');
  return ({visible}: {visible: boolean}) =>
    visible ? createElement(Text, null, 'اقتراحات البحث') : null;
});
jest.mock('../src/assets/SVG', () => ({
  ArrowRight: () => null,
  SearchIcon: () => null,
  NotificationIcon: () => null,
}));
jest.mock('../src/components/containers/Containers', () => ({
  Container: ({children}: {children: React.ReactNode}) => children,
  Content: ({children}: {children: React.ReactNode}) => children,
}));
jest.mock('../src/components/ui/PremiumUI', () => ({
  ResponsiveFrame: ({children}: {children: React.ReactNode}) => children,
}));

import Home from '../src/screens/Home';

describe('Home search focus', () => {
  let renderer: TestRenderer.ReactTestRenderer | undefined;

  beforeEach(() => jest.useFakeTimers());
  afterEach(async () => {
    await act(async () => renderer?.unmount());
    renderer = undefined;
    jest.useRealTimers();
  });

  it.each([
    [{courseId: '9', lessonId: '7', initialPositionSeconds: 12}, 'Reels'],
    [{courseId: '9'}, 'Reels'],
    [null, 'CourseDetails'],
  ] as const)(
    'opens the matching campaign destination for %j',
    async (target, route) => {
      mockCampaignTarget.mockReturnValue(target);
      mockNavigate.mockClear();
      await act(async () => {
        renderer = TestRenderer.create(<Home />);
      });
      mockOpenCampaign({id: '9'});
      mockOpenCampaign({id: '9'});
      expect(mockCampaignTarget).toHaveBeenCalledWith('9');
      expect(mockNavigate).toHaveBeenCalledTimes(1);
      expect(mockNavigate).toHaveBeenCalledWith(
        route,
        target ?? {courseId: '9'},
      );
    },
  );

  it('keeps the query when the keyboard closes and clears it when the learner exits search', async () => {
    await act(async () => {
      renderer = TestRenderer.create(<Home />);
    });
    const searchButton = () =>
      renderer!.root.find(
        node =>
          node.props.accessibilityLabel === 'البحث عن كورس' &&
          typeof node.props.onPress === 'function',
      );
    expect(renderer!.root.findAllByType(TextInput)).toHaveLength(0);

    await act(async () => searchButton().props.onPress());
    const input = renderer!.root.findByType(TextInput);
    const mountedInput = input.instance;
    expect(input.props.autoFocus).toBe(true);
    await act(async () => {
      input.props.onFocus();
      input.props.onChangeText('التصميم');
    });
    await act(async () => {
      renderer!.root.findByType(TextInput).props.onBlur?.();
    });

    const refocusedInput = renderer!.root.findByType(TextInput);
    expect(refocusedInput.instance).toBe(mountedInput);
    expect(refocusedInput.props.value).toBe('التصميم');
    await act(async () =>
      renderer!.root
        .findByProps({accessibilityLabel: 'العودة للرئيسية'})
        .props.onPress(),
    );
    expect(renderer!.root.findAllByType(TextInput)).toHaveLength(0);
    expect(JSON.stringify(renderer!.toJSON())).not.toContain('اقتراحات البحث');
  });
});
