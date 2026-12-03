import React, {useEffect, useMemo, useState} from 'react';
import {Pressable, StyleSheet, Text, View} from 'react-native';
import OutlineProjectCard from '../../OutlineProjectCard';
import Svg, {Path} from 'react-native-svg';
import {
  formatArabicNumber,
  formatAuthoredDisplayText,
} from '../../../constants/arabicFormatting';
import {
  Palette,
  Radius,
  Type,
  rtlRowStyle,
  textDirection,
} from '../../../constants/designSystem';
import {Fonts} from '../../../constants/styleConstants';
import {
  courseLearningGateState,
  learningGateTextForStep,
  orderedModuleSteps,
  courseOutlineSteps,
} from '../courseLearning/sequence';
import type {CourseLearningModule} from '../types';

const LockIcon = () => (
  <Svg width={15} height={15} viewBox="0 0 18 18">
    <Path
      d="M5.2 8V5.8a3.8 3.8 0 0 1 7.6 0V8m-8.5 0h9.4c.7 0 1.3.6 1.3 1.3v5c0 .8-.6 1.4-1.3 1.4H4.3c-.7 0-1.3-.6-1.3-1.3v-5C3 8.6 3.6 8 4.3 8Z"
      fill="none"
      stroke="rgba(255,255,255,.52)"
      strokeWidth={1.4}
      strokeLinecap="round"
    />
  </Svg>
);

const IndexChevron = ({open}: {open: boolean}) => (
  <Svg width={16} height={16} viewBox="0 0 20 20">
    <Path
      d={open ? 'm4 12 6-6 6 6' : 'm4 8 6 6 6-6'}
      fill="none"
      stroke="rgba(255,255,255,.62)"
      strokeWidth={1.8}
      strokeLinecap="round"
      strokeLinejoin="round"
    />
  </Svg>
);

const countLabel = (n: number, one: string, two: string, many: string) =>
  n === 0
    ? ''
    : n === 1
    ? one + ' واحد'
    : n === 2
    ? two
    : formatArabicNumber(n) +
      ' ' +
      (n % 100 >= 3 && n % 100 <= 10 ? many : one);
const CourseIndexModule = ({
  module,
  currentFeedKey,
  onSelect,
  onBriefSubmit,
}: {
  module: CourseLearningModule;
  currentFeedKey: string;
  onBriefSubmit: () => void;
  onSelect: (key: string) => void;
}) => {
  const orderedSteps = useMemo(() => orderedModuleSteps(module), [module]);
  const containsCurrentItem = orderedSteps.some(step =>
    step.type === 'reel'
      ? currentFeedKey === `reel-${step.reel.id}`
      : currentFeedKey === `project-${step.project.id}`,
  );

  const [expanded, setExpanded] = useState(containsCurrentItem);
  useEffect(() => {
    if (containsCurrentItem) setExpanded(true);
  }, [containsCurrentItem]);

  return (
    <View style={[styles.moduleCard, module.isLocked && styles.lockedModule]}>
      <Pressable
        accessibilityRole="button"
        accessibilityState={{expanded}}
        onPress={() => setExpanded(value => !value)}
        style={styles.moduleHeader}>
        <View style={styles.moduleHeading}>
          <Text style={styles.moduleTitle}>
            {formatAuthoredDisplayText(module.title)}
          </Text>
          <Text style={styles.moduleMeta}>
            {[
              countLabel(module.reels.length, 'مقطع', 'مقطعين', 'مقاطع'),
              countLabel(
                (module.projects?.length || 0) +
                  (module.projectBriefs?.length || 0),
                'مشروع',
                'مشروعين',
                'مشاريع',
              ),
            ]
              .filter(Boolean)
              .join(' · ')}
          </Text>
        </View>
        <View style={styles.moduleHeaderActions}>
          {module.isLocked && <LockIcon />}
          <IndexChevron open={expanded} />
        </View>
      </Pressable>
      {expanded && (
        <View style={styles.reelsList}>
          {courseOutlineSteps(module).map(({step, index: stepIndex}) => {
            if (step.type === 'brief')
              return (
                <OutlineProjectCard
                  key={'brief-' + step.brief.id}
                  title={step.brief.title}
                  requirements={step.brief.requirements}
                  onSubmit={onBriefSubmit}
                />
              );
            const gateState = courseLearningGateState(
              module,
              orderedSteps,
              stepIndex,
            );
            const unavailable =
              gateState === 'locked_purchase' || gateState === 'locked_project';
            if (step.type === 'reel') {
              const reel = step.reel;
              const key = `reel-${reel.id}`;
              const active = !unavailable && currentFeedKey === key;
              return (
                <Pressable
                  key={key}
                  accessibilityRole="button"
                  accessibilityState={{disabled: unavailable, selected: active}}
                  accessibilityValue={
                    reel.isCompleted ? {text: 'مكتمل'} : undefined
                  }
                  disabled={unavailable}
                  style={[
                    styles.reelRow,
                    unavailable && styles.lockedReelRow,
                    active && styles.activeReelRow,
                  ]}
                  onPress={() => onSelect(key)}>
                  <View
                    style={[
                      styles.reelNumber,
                      active && styles.activeReelNumber,
                    ]}>
                    <Text style={styles.reelNumberText}>
                      {formatArabicNumber(reel.reelNumber)}
                    </Text>
                  </View>
                  <View style={styles.reelCopy}>
                    <Text style={styles.reelTitle}>
                      {formatAuthoredDisplayText(reel.title)}
                    </Text>
                    {active && (
                      <Text
                        style={[
                          styles.lockHint,
                          {color: Palette.primaryTintSelected},
                        ]}>
                        المقطع الحالي
                      </Text>
                    )}
                    {unavailable && (
                      <Text style={styles.lockHint}>
                        {learningGateTextForStep(
                          module,
                          orderedSteps,
                          stepIndex,
                        )}
                      </Text>
                    )}
                  </View>
                  {reel.isCompleted && (
                    <Svg
                      accessible={false}
                      accessibilityElementsHidden
                      importantForAccessibility="no-hide-descendants"
                      width={16}
                      height={16}
                      viewBox="0 0 24 24">
                      <Path
                        d="m5 12 4 4L19 6"
                        fill="none"
                        stroke={Palette.success}
                        strokeWidth={2.2}
                        strokeLinecap="round"
                        strokeLinejoin="round"
                      />
                    </Svg>
                  )}
                  {unavailable && <LockIcon />}
                </Pressable>
              );
            }
            const project = step.project;
            return (
              <OutlineProjectCard
                key={project.id}
                title={project.title}
                requirements={project.requirements}
                disabled={unavailable}
                status={
                  currentFeedKey === 'project-' + project.id && !unavailable
                    ? [
                        'المشروع الحالي',
                        project.status === 'passed'
                          ? 'تم العبور'
                          : project.status === 'evaluating'
                          ? 'قيد المراجعة'
                          : project.status === 'needs_changes'
                          ? 'يحتاج إلى تعديل'
                          : '',
                      ]
                        .filter(Boolean)
                        .join(' · ')
                    : unavailable
                    ? learningGateTextForStep(module, orderedSteps, stepIndex)
                    : project.status === 'passed'
                    ? 'تم العبور'
                    : project.status === 'evaluating'
                    ? 'قيد المراجعة'
                    : project.status === 'needs_changes'
                    ? 'يحتاج إلى تعديل'
                    : undefined
                }
                actionLabel={
                  project.status === 'draft' ? 'تسليم المشروع' : 'فتح المشروع'
                }
                onSubmit={() => onSelect('project-' + project.id)}
              />
            );
          })}
        </View>
      )}
    </View>
  );
};

export default CourseIndexModule;

const styles = StyleSheet.create({
  moduleCard: {
    paddingBottom: 6,
    borderBottomWidth: StyleSheet.hairlineWidth,
    borderBottomColor: Palette.lineSoft,
  },
  lockedModule: {opacity: 1},
  moduleHeader: {
    minHeight: 60,
    paddingVertical: 11,
    ...rtlRowStyle,
    alignItems: 'center',
    justifyContent: 'space-between',
    gap: 12,
  },
  moduleHeading: {flex: 1, minWidth: 0},
  moduleHeaderActions: {
    ...rtlRowStyle,
    alignItems: 'center',
    gap: 9,
    flexShrink: 0,
  },
  moduleTitle: {
    ...Type.bodyStrong,
    ...textDirection,
    color: Palette.text,
  },
  moduleMeta: {
    ...Type.caption,
    ...textDirection,
    color: Palette.textMuted,
    marginTop: 3,
  },
  reelsList: {gap: 4},
  reelRow: {
    minHeight: 54,
    borderRadius: Radius.md,
    paddingHorizontal: 10,
    paddingVertical: 8,
    ...rtlRowStyle,
    alignItems: 'center',
    gap: 10,
  },
  lockedReelRow: {opacity: 1},
  activeReelRow: {backgroundColor: Palette.surfacePressed},
  reelNumber: {
    minWidth: 36,
    minHeight: 36,
    borderRadius: Radius.sm,
    paddingHorizontal: 6,
    paddingVertical: 4,
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: Palette.surface,
  },
  activeReelNumber: {backgroundColor: Palette.primary},
  reelNumberText: {
    ...Type.caption,
    fontFamily: Fonts.semiBold,
    color: Palette.text,
    fontVariant: ['tabular-nums'],
  },
  reelTitle: {
    ...Type.body,
    ...textDirection,
    color: Palette.text,
  },
  lockHint: {
    ...Type.caption,
    ...textDirection,
    color: Palette.textMuted,
    marginTop: 4,
  },
  reelCopy: {flex: 1, minWidth: 0},
});
