import React from 'react';
import TestRenderer, {act} from 'react-test-renderer';
import {ScrollView, Text} from 'react-native';
import * as ReactNative from 'react-native';
import FeedFooter from '../src/components/VideoPlayer/FeedFooter';
import SearchAssist from '../src/components/search/SearchAssist';
import CoursesSection from '../src/components/view/CoursesSection';
import type {Course} from '../src/types/Course';
import {PortfolioProjectGrid} from '../src/screens/Profile/gallery/PortfolioProjectGrid';
import type {CourseReel} from '../src/components/VideoPlayer/types';
import type {Project} from '../src/screens/Profile/gallery/portfolioModel';
import {cleanUnicodeText} from '../src/utils/unicodeText';
import {CourseShelf} from '../src/screens/myCorner/CourseShelf';
import type {LearningCourse} from '../src/services/roknApi';

jest.mock('react-native-linear-gradient', () => 'LinearGradient');

const authoredTitle = 'ريلز 2026';
const authoredCode = 'const label = "ريلز";\nconst limit = 3;';

const renderText = (
  element: React.ReactElement,
  verify: (renderer: TestRenderer.ReactTestRenderer, texts: unknown[]) => void,
) => {
  let renderer!: TestRenderer.ReactTestRenderer;
  try {
    act(() => {
      renderer = TestRenderer.create(element);
    });
    verify(
      renderer,
      renderer.root
        .findAllByType(Text)
        .map(node =>
          typeof node.props.children === 'string'
            ? cleanUnicodeText(node.props.children)
            : node.props.children,
        ),
    );
  } finally {
    act(() => renderer?.unmount());
  }
};

describe('authored text is not localized as interface copy', () => {
  it('keeps authored course names while separating details from resume actions', () => {
    const course: LearningCourse = {
      id: '52',
      title: authoredTitle,
      progress: 20,
      started: true,
      completed: false,
      completedSections: 1,
      totalSections: 5,
      category: 'freelance',
      accessType: 'paid',
      chatAvailable: true,
      certificateAvailable: false,
      nextSectionId: '71',
      nextSectionTitle: 'مشروع العبور',
      nextSectionType: 'project',
    };

    const onResume = jest.fn();
    renderText(
      <CourseShelf
        error=""
        largeText={false}
        learningOwnershipFresh
        onResume={onResume}
        onRetry={jest.fn()}
        orderedCourses={[course]}
      />,
      (renderer, texts) => {
        expect(texts).toContain(authoredTitle);
        const buttons = renderer.root.findAll(
          node =>
            node.props.accessibilityRole === 'button' &&
            typeof node.props.onPress === 'function',
        );
        const resume = buttons.find(
          node =>
            cleanUnicodeText(node.props.accessibilityLabel) ===
            `استكمل ${authoredTitle}`,
        );
        expect(resume).toBeDefined();
        act(() => resume!.props.onPress());
        expect(onResume).toHaveBeenCalledTimes(1);
        expect(onResume).toHaveBeenCalledWith({
          courseId: '52',
          projectId: '71',
        });
      },
    );
  });

  it('preserves an authored home row heading through the shared section component', () => {
    const course = {id: 'course-1', title: 'Blender', image: 1} as Course;
    renderText(
      <CoursesSection
        title={authoredTitle}
        data={[course]}
        onCoursePress={jest.fn()}
      />,
      (_renderer, texts) => expect(texts).toContain(authoredTitle),
    );
  });

  it('preserves lesson title and code caption while localizing the reel counter', () => {
    const reel = {
      id: 'lesson-1',
      title: authoredTitle,
      caption: authoredCode + '\u202e',
      reelNumber: 3,
    } as CourseReel;
    renderText(
      <FeedFooter data={reel} totalReels={10} />,
      (_renderer, texts) => {
        expect(texts).toContain(authoredTitle);
        expect(texts).toContain(authoredCode);
        expect(texts).toContainEqual(['٣', ' من ١٠']);
      },
    );
  });

  it('opens every line of a long reel description at large font scale and returns to the reel', () => {
    const dimensions = jest
      .spyOn(ReactNative, 'useWindowDimensions')
      .mockReturnValue({
        height: 560,
        width: 320,
        scale: 2,
        fontScale: 2,
      });
    const caption = Array.from({length: 18}, (_, i) => 'شرح الخطوة ' + i).join(
      '\n',
    );
    try {
      renderText(
        <FeedFooter
          data={
            {id: 'long', reelNumber: 1, title: 'درس', caption} as CourseReel
          }
        />,
        renderer => {
          const root = renderer.root;
          const measure = root
            .findAllByType(Text)
            .find(node => node.props.onTextLayout)!;
          act(() =>
            measure.props.onTextLayout({
              nativeEvent: {lines: caption.split('\n')},
            }),
          );
          const button = (label: string) =>
            root.findByProps({accessibilityLabel: label});
          act(() => button('عرض وصف الريل كاملًا').props.onPress());
          const description = root.findByType(ScrollView).findByType(Text);
          expect(cleanUnicodeText(description.props.children)).toBe(caption);
          expect(description.props.numberOfLines).toBeUndefined();
          expect(description.props.allowFontScaling).not.toBe(false);
          act(() => button('إغلاق الوصف').props.onPress());
          expect(root.findAllByType(ScrollView)).toHaveLength(0);
        },
      );
    } finally {
      dimensions.mockRestore();
    }
  });

  it('preserves the learner portfolio title and summary beneath direction-only formatting', () => {
    const project: Project = {
      id: 'portfolio-1',
      title: authoredTitle,
      summary: authoredCode + '\u0000',
      cover: 1,
      tools: [],
      source: 'remote',
      media: [],
      shareReady: false,
    };
    renderText(
      <PortfolioProjectGrid
        projects={[project]}
        fontScale={1}
        gap={8}
        onCoverError={jest.fn()}
        onCoverLoad={jest.fn()}
        onOpen={jest.fn()}
      />,
      (_renderer, texts) => {
        expect(texts).toContain(authoredTitle);
        expect(texts).toContain(authoredCode);
      },
    );
  });

  it('shows the same authored search query that selecting the history chip submits', () => {
    const onSelect = jest.fn();
    renderText(
      <SearchAssist
        recent={[{label: authoredTitle, classificationId: '7'}]}
        suggestions={[]}
        visible
        onClearRecent={jest.fn()}
        onSelect={onSelect}
      />,
      (renderer, texts) => {
        expect(texts).toContain(authoredTitle);
        const chip = renderer.root.findByProps({
          accessibilityLabel: `ابحث عن ${authoredTitle}`,
        });
        act(() => chip.props.onPress());
        expect(onSelect).toHaveBeenCalledWith(authoredTitle, '7');
      },
    );
  });
});
