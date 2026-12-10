import React from 'react';
import {ScrollView, Text} from 'react-native';
import TestRenderer, {act} from 'react-test-renderer';
import BottomSheet, {BottomSheetScrollView} from '@gorhom/bottom-sheet';
import {RadioButton} from 'react-native-paper';
import {ActionSheet} from '../src/components/ui/ActionSheet';
import {SettingsChoiceModal} from '../src/components/settings/SettingsChoiceModal';

let mockDimensions = {width: 360, height: 640, scale: 2, fontScale: 1};
jest.mock('@gorhom/bottom-sheet', () => ({
  __esModule: true,
  ...require('@gorhom/bottom-sheet/mock'),
  BottomSheetScrollView: function SheetScroll(props: object) {
    return require('react').createElement(
      require('react-native').ScrollView,
      props,
    );
  },
}));
jest.mock('react-native/Libraries/Utilities/useWindowDimensions', () => ({
  __esModule: true,
  default: () => mockDimensions,
}));
jest.mock('../src/hooks/useReducedMotion', () => ({
  useReducedMotion: () => true,
}));
jest.mock('react-native-safe-area-context', () => ({
  useSafeAreaInsets: () => ({top: 24, bottom: 24, left: 0, right: 0}),
}));

// Native scroll geometry still needs a device check. These tests exercise the
// actual consumer actions and shared scroll owner through configuration changes.
describe('action sheet content ownership', () => {
  let renderer: TestRenderer.ReactTestRenderer;
  afterEach(() => {
    act(() => renderer?.unmount());
    mockDimensions = {width: 360, height: 640, scale: 2, fontScale: 1};
  });

  it('retains the selected quality and exposes every choice through one sheet scroll owner', () => {
    const onSelect = jest.fn();
    const onClose = jest.fn();
    const render = (quality: string) => (
      <SettingsChoiceModal
        choice="quality"
        bottomInset={24}
        quality={quality}
        reminderHour={18}
        onSelect={onSelect}
        onClose={onClose}
      />
    );
    act(() => {
      renderer = TestRenderer.create(render('auto'));
    });
    const options = renderer.root
      .findAllByType(RadioButton.Item)
      .map(row => row.props.value);
    const last = options[options.length - 1];
    act(() =>
      renderer.root.findByType(RadioButton.Group).props.onValueChange(last),
    );
    expect(onSelect).toHaveBeenCalledWith(last);
    for (const [width, height, fontScale] of [
      [320, 480, 2],
      [640, 320, 2],
      [820, 1180, 1],
    ]) {
      mockDimensions = {width, height, fontScale, scale: 2};
      act(() => renderer.update(render(last)));
      const scroll = renderer.root.findByType(BottomSheetScrollView);
      expect(
        scroll.findAllByType(RadioButton.Item).map(row => row.props.value),
      ).toEqual(options);
      expect(scroll.findByType(RadioButton.Group).props.value).toBe(last);
      expect(
        renderer.root.findByType(BottomSheet).props.maxDynamicContentSize,
      ).toBe(height * 0.92);
      expect(scroll.props.scrollEnabled).not.toBe(false);
    }
    const close = renderer.root.findAll(
      node =>
        node.props.accessibilityLabel === 'إغلاق' &&
        typeof node.props.onPress === 'function',
    )[0];
    act(() => close.props.onPress());
    expect(onClose).toHaveBeenCalledTimes(1);
  });

  it('keeps fixed-height content in charge of its own scrolling', () => {
    act(() => {
      renderer = TestRenderer.create(
        <ActionSheet visible heightPercent={68} onClose={jest.fn()}>
          <ScrollView>
            <Text>محتوى الشهادة</Text>
          </ScrollView>
        </ActionSheet>,
      );
    });
    expect(renderer.root.findAllByType(BottomSheetScrollView)).toHaveLength(0);
    expect(renderer.root.findAllByType(ScrollView)).toHaveLength(1);
    expect(
      renderer.root.findByType(BottomSheet).props.enableDynamicSizing,
    ).toBe(false);
  });

  it('retains the busy dismissal lock for dynamic content', () => {
    const onClose = jest.fn();
    act(() => {
      renderer = TestRenderer.create(
        <ActionSheet visible closeDisabled onClose={onClose}>
          <Text>جارٍ التأكيد</Text>
        </ActionSheet>,
      );
    });
    const backdrop = renderer.root.findAll(
      node =>
        node.props.accessibilityLabel === 'إغلاق' &&
        typeof node.props.onPress === 'function',
    )[0];
    expect(backdrop.props.disabled).toBe(true);
    act(() => backdrop.props.onPress());
    expect(onClose).not.toHaveBeenCalled();
  });
});
