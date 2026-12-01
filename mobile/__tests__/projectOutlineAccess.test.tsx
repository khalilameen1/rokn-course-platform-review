import React from 'react';
import {Text} from 'react-native';
import TestRenderer, {act} from 'react-test-renderer';
import Lessons from '../src/screens/CourseDetails/Lessons';
import OutlineProjectCard from '../src/components/OutlineProjectCard';
import {
  courseOutlineSteps,
  orderedModuleSteps,
} from '../src/components/VideoPlayer/courseLearning/sequence';
import {mapCoursePayload} from '../src/components/VideoPlayer/courseLearning/mapping';

jest.mock('../src/components/FullTrackUpgradeSheet', () => () => null);

it.each([
  [false, false, 'اشتراكك لا يشمل الشهادة'],
  [true, false, 'تفتح بعد إكمال الكورس'],
  [true, true, 'شهادتك جاهزة'],
] as const)(
  'renders the paid certificate entitlement %s and readiness %s',
  async (included, ready, expected) => {
    const noop = jest.fn();
    let tree!: TestRenderer.ReactTestRenderer;
    await act(async () => {
      tree = TestRenderer.create(
        <Lessons
          course={{
            id: '1',
            title: 'كورس',
            accessType: 'paid',
            certificateIncluded: included,
            certificateAvailable: ready,
            modules: [],
            totalReels: 0,
            attachments: [],
          }}
          loading={false}
          loadError=""
          openFullTrackUpgrade={false}
          onFullTrackUpgradeHandled={noop}
          onOpenCertificates={noop}
          onRetry={noop}
        />,
      );
    });
    const labels = tree.root.findAllByType(Text).map(text => text.props.children);
    expect(labels).toContain(expected);
    await act(async () => tree.unmount());
  },
);

it('keeps the project brief in catalogue order and outside watch-only progression', () => {
  const sections = [1, 3].map(id => ({
    id,
    type: 'lesson',
    order: id,
    title: 'لقطة',
    content_id: id,
    content: {id},
    is_locked: false,
    is_preview: false,
    lock_reason: null,
  }));
  const course = mapCoursePayload({
    data: {
      id: 42,
      modules: [{id: 7, title: 'مونتاج', order: 1, sections}],
      project_briefs: [
        {
          id: 2,
          title: 'اعمل إعلان',
          requirements: 'اختار ٣ لقطات',
          module_id: 7,
          module_order: 1,
          order: 2,
        },
      ],
    },
  });
  expect(course).not.toBeNull();
  const module = course!.modules[0];
  expect(courseOutlineSteps(module).map(({step}) => step.type)).toEqual([
    'reel',
    'brief',
    'reel',
  ]);
  expect(orderedModuleSteps(module).map(step => step.type)).toEqual([
    'reel',
    'reel',
  ]);
});

it('opens the authored brief freely and requests submission only on the second action', async () => {
  const submit = jest.fn();
  let tree!: TestRenderer.ReactTestRenderer;
  await act(async () => {
    tree = TestRenderer.create(
      <OutlineProjectCard
        title="إعلان القهوة"
        requirements="اختار ٣ لقطات"
        onSubmit={submit}
      />,
    );
  });
  await act(async () =>
    tree.root.findByProps({accessibilityLabel: 'إعلان القهوة'}).props.onPress(),
  );
  expect(
    tree.root
      .findAllByType(Text)
      .some(t => t.props.children === 'اختار ٣ لقطات'),
  ).toBe(true);
  expect(submit).not.toHaveBeenCalled();
  await act(async () =>
    tree.root
      .findAllByProps({accessibilityRole: 'button'})
      .find(t => t.props.onPress === submit)!
      .props.onPress(),
  );
  expect(submit).toHaveBeenCalledTimes(1);
  await act(async () => tree.unmount());
});
