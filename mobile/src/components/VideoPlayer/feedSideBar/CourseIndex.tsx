import React, {useEffect, useMemo, useState} from 'react';
import {Text, View} from 'react-native';
import {BottomSheetSectionList} from '@gorhom/bottom-sheet';
import type {CourseLearningData} from '../types';
import {
  courseLearningProgress,
  orderedModuleSteps,
  courseOutlineSteps,
} from '../courseLearning/sequence';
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
      sections={sections}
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
          <View style={styles.progressTrack}>
            <View
              style={[
                styles.progressFill,
                {
                  width: `${Math.min(
                    100,
                    (progress.completed / Math.max(1, progress.total)) * 100,
                  )}%`,
                },
              ]}
            />
          </View>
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
