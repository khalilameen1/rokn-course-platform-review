import React from 'react';
import {Pressable} from 'react-native';
import ArrowRight from 'lucide-react-native/icons/arrow-right';

export function ChatBackButton({
  label,
  onPress,
}: {
  label: string;
  onPress: () => void;
}) {
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={label}
      onPress={onPress}
      style={{
        minWidth: 48,
        minHeight: 48,
        alignSelf: 'flex-start',
        alignItems: 'center',
        justifyContent: 'center',
      }}>
      <ArrowRight accessible={false} size={24} color="#e9edef" />
    </Pressable>
  );
}
