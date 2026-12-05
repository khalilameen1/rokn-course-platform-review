import {PlatformPressable} from '@react-navigation/elements';
import {
  BottomTabBar,
  type BottomTabBarProps,
} from '@react-navigation/bottom-tabs';
import React, {FC} from 'react';
import {StyleSheet, Text, View, useWindowDimensions} from 'react-native';

import {useTranslation} from 'react-i18next';
import {
  Colors,
  Fonts,
  PixelPerfect,
  SharedStyles,
} from '../constants/styleConstants';

import {FullNameIcon, HomeIcon, MyCornerIcon, RewardsIcon} from '../assets/SVG';
import {Accessibility, Palette, Spacing, Type} from '../constants/designSystem';
import {formatArabicDisplayText} from '../constants/arabicFormatting';
import type {RootTabName} from '../navigation/types';

const ICON_SIZE = PixelPerfect(24);

/** Label key and icon of each tab, in the approved RTL tab-bar order. */
const TAB_ITEMS: Record<
  RootTabName,
  {label: string; icon: (color: string) => React.ReactNode}
> = {
  Home: {
    label: 'Home',
    icon: color => (
      <HomeIcon width={ICON_SIZE} height={ICON_SIZE} stroke={color} />
    ),
  },
  MyCorner: {
    label: 'My Corner',
    icon: color => (
      <MyCornerIcon width={ICON_SIZE} height={ICON_SIZE} fill={color} />
    ),
  },
  Wallet: {
    label: 'Wallet',
    icon: color => (
      <RewardsIcon width={ICON_SIZE} height={ICON_SIZE} stroke={color} />
    ),
  },
  Profile: {
    label: 'Me',
    icon: color => (
      <FullNameIcon width={ICON_SIZE} height={ICON_SIZE} stroke={color} />
    ),
  },
};

const TabBar: FC<BottomTabBarProps> = props => {
  const {t} = useTranslation();
  const {fontScale} = useWindowDimensions();
  const minHeight = Math.max(
    Accessibility.minTouchTarget,
    PixelPerfect(58),
    PixelPerfect(30) +
      (Type.caption.lineHeight ?? 16) * fontScale +
      2 * Spacing.xs,
  );
  const descriptors = {...props.descriptors};
  for (const route of props.state.routes) {
    const descriptor = props.descriptors[route.key];
    const item = TAB_ITEMS[route.name as RootTabName];
    const label = String(t(item.label));
    descriptors[route.key] = {
      ...descriptor,
      options: {
        ...descriptor.options,
        tabBarAccessibilityLabel: label,
        tabBarButton: button => (
          <PlatformPressable
            {...button}
            role="tab"
            accessibilityRole="tab"
            accessibilityLabel={label}
            accessibilityState={{selected: Boolean(button['aria-selected'])}}
          />
        ),
        tabBarLabelPosition: 'below-icon',
        tabBarActiveTintColor: Palette.primaryText,
        tabBarInactiveTintColor: Palette.textMuted,
        tabBarIcon: ({color}) => item.icon(color),
        tabBarLabel: ({color}) => (
          <Text numberOfLines={2} style={[styles.tabName, {color}]}>
            {formatArabicDisplayText(label)}
          </Text>
        ),
        tabBarIconStyle: styles.tabSpace,
        tabBarStyle: [styles.bar, {height: minHeight + props.insets.bottom}],
      },
    };
  }
  return (
    <View style={styles.frame}>
      <BottomTabBar {...props} descriptors={descriptors} />
    </View>
  );
};

export default TabBar;
const styles = StyleSheet.create({
  frame: {backgroundColor: Palette.canvasSoft},
  bar: {
    direction: 'rtl',
    backgroundColor: Palette.canvasSoft,
    borderTopColor: Palette.lineSoft,
    borderTopWidth: StyleSheet.hairlineWidth,
    width: '100%',
    maxWidth: 720,
    alignSelf: 'center',
  },
  tabName: {
    ...Type.caption,
    fontFamily: Fonts.medium,
    color: Colors.white,
    width: '100%',
    textAlign: 'center',
    includeFontPadding: false,
  },
  tabSpace: {
    ...SharedStyles.centred,
    width: PixelPerfect(32),
    height: PixelPerfect(30),
    flexShrink: 0,
  },
});
