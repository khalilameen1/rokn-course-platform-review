import React, {useEffect, useRef, useState} from 'react';
import {Snackbar} from 'react-native-paper';
import {
  AccessibilityInfo,
  Platform,
  StyleSheet,
  Text,
  type StyleProp,
  type ViewStyle,
} from 'react-native';
import {
  Accessibility,
  Palette,
  Radius,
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
  const actionPressed = useRef(false);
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
      onDismiss={() => actionPressed.current ? onDismiss() : setVisible(false)}
      theme={{animation: {scale: reducedMotion ? 0 : 1}}}
      elevation={0}
      action={{
        label: actionLabel,
        onPress: () => {
          actionPressed.current = true;
          onAction();
        },
        accessibilityHint: actionHint,
        accessibilityLabel: actionLabel,
        textColor: Palette.primaryTintText,
        maxFontSizeMultiplier: 1.3,
        labelStyle: Type.bodyStrong,
        contentStyle: styles.action,
      }}
      style={styles.surface}
      wrapperStyle={[styles.wrapper, style]}>
      <Text maxFontSizeMultiplier={1.3} numberOfLines={2} style={styles.message}>
        {message}
      </Text>
    </Snackbar>
  );
};

const styles = StyleSheet.create({
  wrapper: {width: 'auto', paddingHorizontal: 0, paddingVertical: 0},
  surface: {
    ...rtlRowStyle,
    alignItems: 'center',
    minHeight: Accessibility.minTouchTarget,
    backgroundColor: Palette.surfaceRaised,
    margin: 0,
    borderRadius: Radius.md,
    borderWidth: StyleSheet.hairlineWidth,
    borderColor: Palette.line,
  },
  message: {...Type.bodyStrong, ...textDirection, color: Palette.text},
  action: {minHeight: Accessibility.minTouchTarget, minWidth: Accessibility.minTouchTarget},
});
