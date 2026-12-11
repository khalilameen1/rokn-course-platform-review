import {ProgressBar} from 'react-native-paper';
import React, {useEffect, useMemo, useRef, useState} from 'react';
import {Text, View} from 'react-native';
import {
  BottomSheetSectionList,
  type BottomSheetSectionListMethods,
} from '@gorhom/bottom-sheet';
import type {CourseLearningData} from '../types';
import {
  courseLearningProgress,
  orderedModuleSteps,
  courseOutlineSteps,
} from '../courseLearning/sequence';
import {Palette} from '../../../constants/designSystem';
import {formatArabicNumber} from '../../../constants/arabicFormatting';
import {ModuleHeader, ModuleStep} from './CourseIndexModule';
import {feedSideBarStyles as styles} from './styles';

type OutlineItem = ReturnType<typeof courseOutlineSteps>[number];
const stepKey = ({step}: OutlineItem) => {
  switch (step.type) {
    case 'reel':
      return 'reel-' + step.reel.id;
    case 'project':
      return 'project-' + step.project.id;
    case 'brief':
      return 'brief-' + step.brief.id;
  }
};
const SectionEnd = () => <View style={styles.indexSectionEnd} />;
const StepGap = () => <View style={styles.indexStepGap} />;

export default function CourseIndex({
  course,
  currentFeedKey,
  onSelect,
  onBriefSubmit,
}: {
  course: CourseLearningData;
  currentFeedKey: string;
  onSelect: (key: string) => void;
  onBriefSubmit: () => void;
}) {
  const {modules} = course;
  const progress = useMemo(() => courseLearningProgress(modules), [modules]);
  const outlines = useMemo(
    () =>
      modules.map(module => {
        const orderedSteps = orderedModuleSteps(module);
        return {
          key: module.id,
          module,
          orderedSteps,
          outline: courseOutlineSteps(module, orderedSteps),
        };
      }),
    [modules],
  );
  const currentModule = outlines.find(({outline}) =>
    outline.some(item => stepKey(item) === currentFeedKey),
  )?.key;
  const [expanded, setExpanded] = useState(
    () => new Set(currentModule ? [currentModule] : []),
  );
  useEffect(() => {
    if (currentModule)
      setExpanded(previous =>
        previous.has(currentModule)
          ? previous
          : new Set(previous).add(currentModule),
      );
  }, [currentModule]);
  const sections = useMemo(
    () =>
      outlines.map(section => ({
        ...section,
        data: expanded.has(section.key) ? section.outline : [],
      })),
    [outlines, expanded],
  );
  type Section = (typeof sections)[number];
  const list = useRef<BottomSheetSectionListMethods>(null);
  const retry = useRef<ReturnType<typeof setTimeout> | null>(null);
  const attempts = useRef(0);
  const positioned = useRef('');
  const sectionIndex = sections.findIndex(
    section => section.key === currentModule,
  );
  const itemIndex =
    sections[sectionIndex]?.data.findIndex(
      item => stepKey(item) === currentFeedKey,
    ) ?? -1;
  const reveal = React.useCallback(() => {
    if (!list.current || itemIndex < 0 || positioned.current === currentFeedKey)
      return;
    positioned.current = currentFeedKey;
    // RN counts the section header as its first virtual cell.
    list.current.scrollToLocation({
      sectionIndex,
      itemIndex: itemIndex + 1,
      viewPosition: 0.5,
      animated: false,
    });
  }, [currentFeedKey, itemIndex, sectionIndex]);

  useEffect(() => {
    attempts.current = 0;
    const frame = requestAnimationFrame(reveal);
    return () => {
      cancelAnimationFrame(frame);
      if (retry.current) clearTimeout(retry.current);
    };
  }, [reveal]);
  function toggle(key: string) {
    setExpanded(previous => {
      const next = new Set(previous);
      if (next.has(key)) next.delete(key);
      else next.add(key);
      return next;
    });
  }
  return (
    <BottomSheetSectionList
      ref={list}
      sections={sections}
      onContentSizeChange={reveal}
      onScrollBeginDrag={() => {
        positioned.current = currentFeedKey;
        if (retry.current) clearTimeout(retry.current);
      }}
      onScrollToIndexFailed={({
        index,
        averageItemLength,
      }: {
        index: number;
        averageItemLength: number;
      }) => {
        if (++attempts.current > 5) return;
        positioned.current = '';
        const responder = list.current?.getScrollResponder();
        if (
          responder &&
          'scrollTo' in responder &&
          typeof responder.scrollTo === 'function'
        ) {
          responder.scrollTo({y: index * averageItemLength, animated: false});
        }
        if (retry.current) clearTimeout(retry.current);
        retry.current = setTimeout(reveal, 80);
      }}
      keyExtractor={stepKey}
      accessibilityViewIsModal
      showsVerticalScrollIndicator={false}
      stickySectionHeadersEnabled={false}
      contentContainerStyle={styles.sheetContent}
      initialNumToRender={12}
      windowSize={5}
      ItemSeparatorComponent={StepGap}
      renderSectionFooter={SectionEnd}
      ListHeaderComponent={
        <>
          <View style={styles.sheetHeader}>
            <View style={styles.sheetHeaderCopy}>
              <Text style={styles.sheetEyebrow}>فهرس الكورس</Text>
              <Text accessibilityRole="header" style={styles.sheetTitle}>
                {course.title}
              </Text>
            </View>
            <View style={styles.progressPill}>
              <Text style={styles.progressText}>
                {formatArabicNumber(progress.completed)}/
                {formatArabicNumber(progress.total)}
              </Text>
            </View>
          </View>
          <ProgressBar
            accessibilityLabel="تقدم الكورس"
            progress={Math.min(
              1,
              progress.completed / Math.max(1, progress.total),
            )}
            color={Palette.textMuted}
            style={styles.progressTrack}
          />
        </>
      }
      renderSectionHeader={({section}: {section: Section}) => (
        <ModuleHeader
          module={section.module}
          expanded={expanded.has(section.key)}
          onToggle={() => toggle(section.key)}
        />
      )}
      renderItem={({item, section}: {item: OutlineItem; section: Section}) => (
        <ModuleStep
          item={item}
          module={section.module}
          orderedSteps={section.orderedSteps}
          currentFeedKey={currentFeedKey}
          onBriefSubmit={onBriefSubmit}
          onSelect={onSelect}
        />
      )}
    />
  );
}
