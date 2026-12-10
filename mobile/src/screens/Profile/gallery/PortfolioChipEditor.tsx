import {BottomSheetTextInput} from '@gorhom/bottom-sheet';
import React from 'react';
import {Chip} from 'react-native-paper';
import {Pressable, Text, View} from 'react-native';

import {Palette} from '../../../constants/designSystem';
import {formatAuthoredDisplayText} from '../../../constants/arabicFormatting';
import {galleryStyles as styles} from './galleryStyles';

export const PortfolioChipEditor = ({
  addLabel,
  chips,
  disabled,
  input,
  label,
  onAdd,
  onChangeInput,
  onRemove,
  placeholder,
}: {
  addLabel: string;
  chips: string[];
  disabled: boolean;
  input: string;
  label: string;
  onAdd: () => void;
  onChangeInput: (value: string) => void;
  onRemove: (chip: string) => void;
  placeholder: string;
}) => (
  <View>
    <Text style={styles.fieldLabel}>{label}</Text>
    <View style={styles.chipInputRow}>
      <BottomSheetTextInput
        accessibilityLabel={label}
        editable={!disabled}
        onChangeText={onChangeInput}
        onSubmitEditing={onAdd}
        placeholder={placeholder}
        placeholderTextColor={Palette.textFaint}
        returnKeyType="done"
        style={[styles.input, styles.chipInput]}
        value={input}
      />
      <Pressable
        accessibilityLabel={addLabel}
        accessibilityRole="button"
        accessibilityState={{disabled: disabled || !input.trim()}}
        disabled={disabled || !input.trim()}
        onPress={onAdd}
        style={({pressed}) => [
          styles.chipAddButton,
          (disabled || !input.trim()) && styles.detailActionDisabled,
          pressed && styles.detailActionPressed,
        ]}>
        <Text style={styles.detailSecondaryLabel}>ضيف</Text>
      </Pressable>
    </View>
    {!!chips.length && (
      <View style={styles.skillsRow}>
        {chips.map(chip => (
          <Chip
            key={chip}
            mode="outlined"
            disabled={disabled}
            closeIconAccessibilityLabel={`إزالة ${chip}`}
            onClose={() => onRemove(chip)}
            onPress={() => onRemove(chip)}
            accessibilityLabel={`إزالة ${chip}`}
            style={styles.editableChip}
            textStyle={styles.editableChipLabel}>
            {formatAuthoredDisplayText(chip)}
          </Chip>
        ))}
      </View>
    )}
  </View>
);
