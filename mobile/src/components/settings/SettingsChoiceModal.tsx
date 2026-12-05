import {toArabicDigits} from '../../constants/arabicFormatting';
import {resolutions} from '../../config/playbackQuality';
import React from 'react';
import {
  Modal,
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';
import {
  Palette,
  Radius,
  Spacing,
  Type,
  rtlRowStyle,
  textDirection,
} from '../../constants/designSystem';
import {useReducedMotion} from '../../hooks/useReducedMotion';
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
    return [
      {key: '10', label: '١٠ صباحًا'},
      {key: '15', label: '٣ بعد الظهر'},
      {key: '20', label: '٨ مساءً'},
    ];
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
  const reducedMotion = useReducedMotion();
  const insets = useSafeAreaInsets();
  const selectedKey =
    choice === 'reminderTime' ? String(reminderHour) : quality;
  const title =
    choice === 'reminderTime' ? 'وقت التذكير' : 'جودة الفيديو الافتراضية';

  return (
    <Modal
      animationType={reducedMotion ? 'none' : 'fade'}
      onRequestClose={onClose}
      statusBarTranslucent
      transparent
      visible={Boolean(choice)}>
      <View style={styles.overlay}>
        <Pressable
          accessibilityLabel="إغلاق النافذة"
          accessibilityRole="button"
          onPress={onClose}
          style={StyleSheet.absoluteFill}
        />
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
            <View accessibilityRole="radiogroup">
              {choicesFor(choice).map(option => {
                const selected = option.key === selectedKey;
                return (
                  <Pressable
                    accessibilityLabel={option.label}
                    accessibilityRole="radio"
                    accessibilityState={{checked: selected}}
                    key={option.key}
                    onPress={() => onSelect(option.key)}
                    style={[styles.row, selected && styles.rowSelected]}>
                    <Text
                      style={[styles.label, selected && styles.labelSelected]}>
                      {option.label}
                    </Text>
                    <View
                      style={[styles.radio, selected && styles.radioSelected]}>
                      {selected && <View style={styles.radioDot} />}
                    </View>
                  </Pressable>
                );
              })}
            </View>
          </ScrollView>
        </View>
      </View>
    </Modal>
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
    maxHeight: '90%',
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
    ...rtlRowStyle,
    alignItems: 'center',
    justifyContent: 'space-between',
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
  radio: {
    width: 22,
    height: 22,
    borderRadius: 11,
    borderWidth: 1.5,
    borderColor: Palette.textFaint,
    alignItems: 'center',
    justifyContent: 'center',
    flexShrink: 0,
    marginStart: Spacing.sm,
  },
  radioSelected: {borderColor: Palette.primary},
  radioDot: {
    width: 10,
    height: 10,
    borderRadius: 5,
    backgroundColor: Palette.primary,
  },
  closeButton: {
    minHeight: 48,
    alignItems: 'center',
    justifyContent: 'center',
    marginTop: Spacing.md,
  },
  closeLabel: {...Type.bodyStrong, ...textDirection, color: Palette.textMuted},
});
