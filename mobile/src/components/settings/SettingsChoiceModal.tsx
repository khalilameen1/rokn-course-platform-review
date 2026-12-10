import {RadioButton} from 'react-native-paper';
import {reminderTimeChoices} from '../../config/learningReminder';
import {toArabicDigits} from '../../constants/arabicFormatting';
import {resolutions} from '../../config/playbackQuality';
import React from 'react';
import {Pressable, ScrollView, StyleSheet, Text, View} from 'react-native';
import {
  Palette,
  Radius,
  Spacing,
  Type,
  rtlRowStyle,
  textDirection,
} from '../../constants/designSystem';
import {ActionSheet} from '../ui/ActionSheet';
import {useSafeAreaInsets} from 'react-native-safe-area-context';

export type SettingsChoice = 'quality' | 'reminderTime' | null;

type Props = {
  bottomInset: number;
  choice: SettingsChoice;
  onClose: () => void;
  onSelect: (key: string) => void;
  quality: string;
  reminderHour: number;
};

const choicesFor = (choice: SettingsChoice) => {
  if (choice === 'reminderTime') {
    return reminderTimeChoices;
  }
  return [
    {key: 'auto', label: 'تلقائي'},
    {key: 'data_saver', label: 'توفير البيانات'},
    ...[...resolutions].reverse().map(key => ({
      key,
      label: `${toArabicDigits(key.slice(0, -1))} بكسل`,
    })),
  ];
};

export const SettingsChoiceModal = ({
  bottomInset,
  choice,
  onClose,
  onSelect,
  quality,
  reminderHour,
}: Props) => {
  const insets = useSafeAreaInsets();
  const selectedKey =
    choice === 'reminderTime' ? String(reminderHour) : quality;
  const title =
    choice === 'reminderTime' ? 'وقت التذكير' : 'جودة الفيديو الافتراضية';

  return (
    <ActionSheet
      visible={Boolean(choice)}
      onClose={onClose}
      closeLabel="إغلاق النافذة">
      <View
        accessibilityViewIsModal
        style={[
          styles.sheet,
          {
            paddingBottom: Math.max(Spacing.xl, bottomInset + Spacing.md),
            paddingLeft: Math.max(Spacing.xl, insets.left + Spacing.md),
            paddingRight: Math.max(Spacing.xl, insets.right + Spacing.md),
          },
        ]}>
        <ScrollView
          bounces={false}
          contentContainerStyle={styles.content}
          showsVerticalScrollIndicator={false}>
          <View
            style={{
              ...rtlRowStyle,
              alignItems: 'center',
              justifyContent: 'space-between',
              marginBottom: 8,
            }}>
            <Text
              accessibilityRole="header"
              style={[
                styles.title,
                {flex: 1, marginBottom: 0, textAlign: 'right'},
              ]}>
              {title}
            </Text>
            <Pressable
              accessibilityRole="button"
              accessibilityLabel="إغلاق"
              onPress={onClose}
              style={{
                minWidth: 48,
                minHeight: 48,
                justifyContent: 'center',
                alignItems: 'center',
              }}>
              <Text style={{fontSize: 24, color: Palette.textMuted}}>×</Text>
            </Pressable>
          </View>
          <RadioButton.Group value={selectedKey} onValueChange={onSelect}>
            {choicesFor(choice).map(option => (
              <RadioButton.Item
                key={option.key}
                value={option.key}
                label={option.label}
                mode="android"
                color={Palette.primary}
                uncheckedColor={Palette.textFaint}
                style={[
                  styles.row,
                  option.key === selectedKey && styles.rowSelected,
                ]}
                labelStyle={[
                  styles.label,
                  option.key === selectedKey && styles.labelSelected,
                ]}
              />
            ))}
          </RadioButton.Group>
        </ScrollView>
      </View>
    </ActionSheet>
  );
};

const styles = StyleSheet.create({
  overlay: {
    flex: 1,
    backgroundColor: Palette.overlay,
    justifyContent: 'flex-end',
    alignItems: 'center',
  },
  sheet: {
    width: '100%',
    maxWidth: 620,
    maxHeight: '100%',
    backgroundColor: Palette.canvasSoft,
    borderTopLeftRadius: Radius.xl,
    borderTopRightRadius: Radius.xl,
    padding: Spacing.xl,
    borderWidth: 1,
    borderColor: Palette.lineSoft,
    overflow: 'hidden',
  },
  content: {paddingBottom: Spacing.xs},
  title: {
    ...Type.title,
    ...textDirection,
    color: Palette.text,
    marginBottom: Spacing.md,
  },
  row: {
    minHeight: 50,
    paddingHorizontal: Spacing.sm,
    paddingVertical: Spacing.xs,
    borderBottomWidth: StyleSheet.hairlineWidth,
    borderBottomColor: Palette.lineSoft,
    borderRadius: Radius.sm,
  },
  rowSelected: {backgroundColor: Palette.primarySoft},
  label: {
    ...Type.bodyStrong,
    ...textDirection,
    color: Palette.text,
    flex: 1,
    minWidth: 0,
  },
  labelSelected: {color: Palette.primaryTintSelected},
  closeButton: {
    minHeight: 48,
    alignItems: 'center',
    justifyContent: 'center',
    marginTop: Spacing.md,
  },
  closeLabel: {...Type.bodyStrong, ...textDirection, color: Palette.textMuted},
});
