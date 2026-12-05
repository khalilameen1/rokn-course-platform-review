import React, {useEffect, useRef, useState} from 'react';
import {Snackbar} from 'react-native-paper';
import {
  AccessibilityInfo,
  Platform,
  Pressable,
  StyleSheet,
  Text,
  View,
  type StyleProp,
  type ViewStyle,
} from 'react-native';
import {
  Accessibility,
  Palette,
  Radius,
  Spacing,
  Type,
  rtlRowStyle,
  textDirection,
} from '../../constants/designSystem';
import {useReducedMotion} from '../../hooks/useReducedMotion';

export const SNACKBAR_DURATION_MS = 4_000;
const PAPER_EXIT_MS = 100;

type Props = {
  message: string;
  actionLabel: string;
  actionHint?: string;
  onAction: () => void;
  /** Called once the bar has timed out and left the screen. */
  onDismiss: () => void;
  duration?: number;
  style?: StyleProp<ViewStyle>;
};

/**
 * A short confirmation with one action, as in Instagram's "Saved" bar and the
 * Material snackbar. The host keeps a single slot and gives each message a new
 * key, so bars replace each other instead of stacking.
 */
export const ActionSnackbar = ({
  message,
  actionLabel,
  actionHint,
  onAction,
  onDismiss,
  duration = SNACKBAR_DURATION_MS,
  style,
}: Props) => {
  const reducedMotion = useReducedMotion();
  const [visible, setVisible] = useState(true);
  const dismiss = useRef(onDismiss);
  dismiss.current = onDismiss;
  useEffect(() => {
    if (Platform.OS === 'ios') AccessibilityInfo.announceForAccessibility(message);
  }, [message]);
  useEffect(() => {
    if (!reducedMotion || !visible) return;
    const timer = setTimeout(() => setVisible(false), duration);
    return () => clearTimeout(timer);
  }, [duration, reducedMotion, visible]);
  useEffect(() => {
    if (visible) return;
    if (reducedMotion) {
      dismiss.current();
      return;
    }
    const timer = setTimeout(() => dismiss.current(), PAPER_EXIT_MS);
    return () => clearTimeout(timer);
  }, [visible, reducedMotion]);

  return (
    <Snackbar
      visible={visible}
      duration={reducedMotion ? Infinity : Math.max(0, duration - 200)}
      onDismiss={() => setVisible(false)}
      theme={{animation: {scale: reducedMotion ? 0 : 1}}}
      elevation={0}
      contentStyle={{marginHorizontal: 0, marginVertical: 0}}
      style={styles.surface}
      wrapperStyle={[styles.wrapper, style]}>
      <View style={styles.bar}>
        <Text maxFontSizeMultiplier={1.3} numberOfLines={2} style={styles.message}>
          {message}
        </Text>
        <Pressable
          accessibilityHint={actionHint}
          accessibilityLabel={actionLabel}
          accessibilityRole="button"
          hitSlop={4}
          onPress={onAction}
          style={({pressed}) => [styles.action, pressed && styles.pressed]}>
          <Text maxFontSizeMultiplier={1.3} style={styles.actionText}>
            {actionLabel}
          </Text>
        </Pressable>
      </View>
    </Snackbar>
  );
};

const styles = StyleSheet.create({
  wrapper: {width: 'auto', paddingHorizontal: 0, paddingVertical: 0},
  surface: {backgroundColor: Palette.surfaceRaised, margin: 0, borderRadius: Radius.md},
  bar: {
    ...rtlRowStyle,
    alignItems: 'center',
    gap: Spacing.xs,
    minHeight: Accessibility.minTouchTarget,
    paddingStart: Spacing.md,
    paddingEnd: Spacing.xxs,
    borderRadius: Radius.md,
    backgroundColor: Palette.surfaceRaised,
    borderWidth: StyleSheet.hairlineWidth,
    borderColor: Palette.line,
  },
  message: {
    ...Type.bodyStrong,
    ...textDirection,
    flex: 1,
    minWidth: 0,
    color: Palette.text,
  },
  action: {
    minWidth: Accessibility.minTouchTarget,
    minHeight: Accessibility.minTouchTarget,
    paddingHorizontal: Spacing.sm,
    alignItems: 'center',
    justifyContent: 'center',
    borderRadius: Radius.sm,
  },
  actionText: {
    ...Type.bodyStrong,
    color: Palette.primaryTintText,
  },
  pressed: {opacity: 0.72},
});
