import React from 'react';
import Copy from 'lucide-react-native/icons/copy';
import Check from 'lucide-react-native/icons/check';
import {Palette} from '../../constants/designSystem';

export const CopyIcon = ({
  copied = false,
  color = Palette.textMuted,
}: {copied?: boolean; color?: string}) => {
  const Glyph = copied ? Check : Copy;
  return (
    <Glyph
      accessible={false}
      accessibilityElementsHidden
      importantForAccessibility="no-hide-descendants"
      size={19}
      color={color}
      strokeWidth={1.8}
    />
  );
};
