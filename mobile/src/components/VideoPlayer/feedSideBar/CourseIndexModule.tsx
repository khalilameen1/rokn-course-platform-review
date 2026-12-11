import Check from 'lucide-react-native/icons/check';
import ChevronDown from 'lucide-react-native/icons/chevron-down';
import ChevronUp from 'lucide-react-native/icons/chevron-up';
import LockKeyhole from 'lucide-react-native/icons/lock-keyhole';
import React from 'react';
import {Pressable, StyleSheet, Text, View} from 'react-native';
import OutlineProjectCard from '../../OutlineProjectCard';
import {
  formatArabicCount,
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
  type CourseModuleStep,
  type courseOutlineSteps,
} from '../courseLearning/sequence';
import type {CourseLearningModule} from '../types';

const LockIcon = () => (
  <LockKeyhole size={15} color="rgba(255,255,255,.52)" strokeWidth={1.4} />
);

const IndexChevron = ({open}: {open: boolean}) => {
  const Chevron = open ? ChevronUp : ChevronDown;
  return <Chevron size={16} color="rgba(255,255,255,.62)" strokeWidth={1.8} />;
};

const countLabel = (n: number, one: string, two: string, many: string) =>
  n === 0
    ? ''
    : formatArabicCount(n, {
        one: one + ' واحد',
        two,
        few: many,
        many: one,
        other: one,
      });

export const ModuleHeader = ({
  module,
  expanded,
  onToggle,
}: {
  module: CourseLearningModule;
  expanded: boolean;
  onToggle: () => void;
}) => (
  <Pressable
    accessibilityRole="button"
    accessibilityState={{expanded}}
    onPress={onToggle}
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
);

export const ModuleStep = ({
  module,
  orderedSteps,
  item: {step, index: stepIndex},
  currentFeedKey,
  onSelect,
  onBriefSubmit,
}: {
  module: CourseLearningModule;
  orderedSteps: CourseModuleStep[];
  item: ReturnType<typeof courseOutlineSteps>[number];
  currentFeedKey: string;
  onSelect: (key: string) => void;
  onBriefSubmit: () => void;
}) => {
  if (step.type === 'brief')
    return (
      <OutlineProjectCard
        title={step.brief.title}
        requirements={step.brief.requirements}
        onSubmit={onBriefSubmit}
      />
    );
  const gateState = courseLearningGateState(module, orderedSteps, stepIndex);
  const unavailable =
    gateState === 'locked_purchase' || gateState === 'locked_project';
  if (step.type === 'reel') {
    const reel = step.reel;
    const key = `reel-${reel.id}`;
    const active = !unavailable && currentFeedKey === key;
    return (
      <Pressable
        accessibilityRole="button"
        accessibilityState={{disabled: unavailable, selected: active}}
        accessibilityValue={reel.isCompleted ? {text: 'مكتمل'} : undefined}
        disabled={unavailable}
        style={[
          styles.reelRow,
          unavailable && styles.lockedReelRow,
          active && styles.activeReelRow,
        ]}
        onPress={() => onSelect(key)}>
        <View style={[styles.reelNumber, active && styles.activeReelNumber]}>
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
              style={[styles.lockHint, {color: Palette.primaryTintSelected}]}>
              المقطع الحالي
            </Text>
          )}
          {unavailable && (
            <Text style={styles.lockHint}>
              {learningGateTextForStep(module, orderedSteps, stepIndex)}
            </Text>
          )}
        </View>
        {reel.isCompleted && (
          <Check
            accessible={false}
            accessibilityElementsHidden
            importantForAccessibility="no-hide-descendants"
            size={16}
            color={Palette.success}
            strokeWidth={2.2}
          />
        )}
        {unavailable && <LockIcon />}
      </Pressable>
    );
  }
  const project = step.project;
  return (
    <OutlineProjectCard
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
      actionLabel={project.status === 'draft' ? 'تسليم المشروع' : 'فتح المشروع'}
      onSubmit={() => onSelect('project-' + project.id)}
    />
  );
};

const styles = StyleSheet.create({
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
