import React from 'react';
import renderer, {act} from 'react-test-renderer';
import CourseIndex from '../src/components/VideoPlayer/feedSideBar/CourseIndex';
import {ModuleStep} from '../src/components/VideoPlayer/feedSideBar/CourseIndexModule';
import type {
  CourseLearningData,
  CourseReel,
} from '../src/components/VideoPlayer/types';

jest.mock('@gorhom/bottom-sheet', () => ({
  BottomSheetSectionList: require('react-native').SectionList,
}));

it('windows a long module and preserves selection and locked lessons after reopening', async () => {
  const reels = Array.from(
    {length: 60},
    (_, index) =>
      ({
        id: String(index + 1),
        reelNumber: index + 1,
        title: 'درس ' + (index + 1),
        moduleId: 'm',
        sectionOrder: index + 1,
        isLocked: index === 2,
      } as CourseReel),
  );
  const course = {
    title: 'الكورس',
    modules: [{id: 'm', title: 'الوحدة', reels, projects: []}],
  } as unknown as CourseLearningData;
  const select = jest.fn();
  let tree!: renderer.ReactTestRenderer;
  await act(async () => {
    tree = renderer.create(
      <CourseIndex
        course={course}
        currentFeedKey="reel-1"
        onSelect={select}
        onBriefSubmit={jest.fn()}
      />,
    );
  });
  const steps = () => tree.root.findAllByType(ModuleStep);
  const header = () =>
    tree.root.findAll(
      node =>
        typeof node.props.onPress === 'function' &&
        typeof node.props.accessibilityState?.expanded === 'boolean',
    )[0];
  expect(steps().length).toBeGreaterThanOrEqual(3);
  expect(steps().length).toBeLessThan(60);
  const button = (index: number) =>
    steps()[index].findAll(
      node =>
        typeof node.props.onPress === 'function' &&
        node.props.accessibilityState?.selected !== undefined,
    )[0];
  expect(button(0).props.accessibilityState.selected).toBe(true);
  expect(button(2).props.disabled).toBe(true);
  await act(async () => button(1).props.onPress());
  expect(select).toHaveBeenCalledWith('reel-2');
  await act(async () => header().props.onPress());
  expect(steps()).toHaveLength(0);
  await act(async () => header().props.onPress());
  expect(button(0).props.accessibilityState.selected).toBe(true);
  await act(async () => tree.unmount());
});
