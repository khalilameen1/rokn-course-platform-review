import React, {useMemo} from 'react';
import {View, type StyleProp, type ViewStyle} from 'react-native';
import {create} from 'qrcode';
import QrSymbol from 'react-native-qrcode-svg';

export default function QRCode({
  value,
  size = 156,
  color = '#07101D',
  backgroundColor = '#FFFFFF',
  accessibilityLabel = 'رمز QR للتحقق من الشهادة',
  style,
}: {
  value: string;
  size?: number;
  color?: string;
  backgroundColor?: string;
  accessibilityLabel?: string;
  style?: StyleProp<ViewStyle>;
}) {
  const quietZone = useMemo(() => {
    const modules = create(value, {errorCorrectionLevel: 'H'}).modules.size;
    return (size * 4) / modules;
  }, [size, value]);

  return (
    <View
      accessible
      accessibilityRole="image"
      accessibilityLabel={accessibilityLabel}
      style={style}>
      <QrSymbol
        value={value}
        ecl="H"
        color={color}
        backgroundColor={backgroundColor}
        size={size}
        quietZone={quietZone}
      />
    </View>
  );
}
