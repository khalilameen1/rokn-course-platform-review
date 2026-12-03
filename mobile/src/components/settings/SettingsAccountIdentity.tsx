import React from 'react';
import {StyleSheet, Text, View, Pressable} from 'react-native';
import {formatAuthoredDisplayText} from '../../constants/arabicFormatting';
import {
  Palette,
  Spacing,
  Type,
  rtlRowStyle,
  textDirection,
} from '../../constants/designSystem';
import {CopyButton} from '../ui/CopyButton';

type Props = {onEdit?: () => void; id: string; name: string};

export const SettingsAccountIdentity = ({id, name, onEdit}: Props) => {
  return (
    <View style={styles.container}>
      <Pressable
        onPress={onEdit}
        accessibilityRole="button"
        accessibilityLabel="تعديل بيانات الحساب"
        style={{
          ...rtlRowStyle,
          alignItems: 'center',
          justifyContent: 'space-between',
          gap: 12,
          minHeight: 48,
        }}>
        <Text style={[styles.name, {flex: 1}]}>
          {formatAuthoredDisplayText(name)}
        </Text>
        <Text style={{...Type.caption, color: Palette.primaryText}}>تعديل</Text>
      </Pressable>
      <View style={styles.identityRow}>
        <Text style={{...Type.caption, color: Palette.textMuted}}>
          رقم الحساب
        </Text>
        <Text selectable style={styles.identity}>
          {id}
        </Text>
        <CopyButton value={id} accessibilityLabel="نسخ رقم الحساب" />
      </View>
    </View>
  );
};

const styles = StyleSheet.create({
  container: {paddingTop: Spacing.sm, paddingBottom: Spacing.sm},
  name: {...Type.title, ...textDirection, color: Palette.text},
  identityRow: {
    ...rtlRowStyle,
    flexWrap: 'wrap',
    alignItems: 'center',
    gap: Spacing.xs,
    marginTop: Spacing.xxs,
  },
  identity: {
    ...Type.caption,
    direction: 'ltr',
    writingDirection: 'ltr',
    textAlign: 'left',
    color: Palette.textMuted,
    flexShrink: 1,
  },
});
