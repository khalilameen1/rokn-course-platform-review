import React from 'react';
import QrCode from 'lucide-react-native/icons/qr-code';
import {Palette} from '../../constants/designSystem';

/** Action icon only; the shareable code is rendered by QRCode. */
export const QRIcon = ({color = Palette.text}: {color?: string}) => (
  <QrCode
    accessible={false}
    accessibilityElementsHidden
    importantForAccessibility="no-hide-descendants"
    size={24}
    color={color}
    strokeWidth={1.8}
  />
);
