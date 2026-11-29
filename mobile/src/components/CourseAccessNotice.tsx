import React, {useRef, useState} from 'react';
import {
  Modal,
  Platform,
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';
import {
  Palette,
  Type,
  rtlRowStyle,
  textDirection,
} from '../constants/designSystem';

type Props = {
  title: string;
  body: string;
  action?: string;
  onAction?: () => void;
  dismiss?: string;
  onClose?: () => void;
};

export function CourseAccessNotice({
  title,
  body,
  action,
  onAction,
  dismiss,
  onClose,
}: Props) {
  return (
    <View accessibilityViewIsModal style={styles.card}>
      <ScrollView bounces={false} contentContainerStyle={styles.content}>
        <Text accessibilityRole="header" style={styles.title}>
          {title}
        </Text>
        <Text style={styles.body}>{body}</Text>
        <View style={styles.actions}>
          {action && onAction && (
            <Pressable
              accessibilityRole="button"
              accessibilityLabel={action}
              onPress={onAction}
              style={[styles.button, styles.primary]}>
              <Text style={styles.label}>{action}</Text>
            </Pressable>
          )}
          {dismiss && onClose && (
            <Pressable
              accessibilityRole="button"
              onPress={onClose}
              style={styles.button}>
              <Text style={styles.label}>{dismiss}</Text>
            </Pressable>
          )}
        </View>
      </ScrollView>
    </View>
  );
}
// iOS must finish dismissing this native dialog before presenting another checkout modal.
export function CourseNoticeModal({
  visible,
  onClose,
  children,
}: {
  visible: boolean;
  onClose: () => void;
  children: (afterDismiss: (next: () => void) => void) => React.ReactNode;
}) {
  const [closing, setClosing] = useState(false);
  const pending = useRef<(() => void) | null>(null);
  const dismissed = () => {
    const next = pending.current;
    pending.current = null;
    if (next) {
      next();
      setClosing(false);
    }
  };
  const afterDismiss = (next: () => void) => {
    if (Platform.OS !== 'ios') {
      next();
      return;
    }
    if (pending.current) return;
    pending.current = next;
    setClosing(true);
  };
  return (
    <Modal
      visible={visible && !closing}
      transparent
      animationType="none"
      onRequestClose={onClose}
      onDismiss={dismissed}
      statusBarTranslucent>
      <View style={noticeLayout.centered}>
        <Pressable
          accessible={false}
          style={noticeLayout.scrim}
          onPress={onClose}
        />
        {children(afterDismiss)}
      </View>
    </Modal>
  );
}
const noticeLayout = StyleSheet.create({
  centered: {
    flex: 1,
    alignItems: 'center',
    justifyContent: 'center',
    padding: 18,
  },
  scrim: {...StyleSheet.absoluteFillObject, backgroundColor: Palette.overlay},
});
const styles = StyleSheet.create({
  card: {
    width: '100%',
    maxWidth: 420,
    maxHeight: '90%',
    borderRadius: 17,
    borderColor: Palette.line,
    borderWidth: 1,
    backgroundColor: Palette.surface,
  },
  content: {padding: 18, gap: 6},
  title: {...Type.section, ...textDirection, color: Palette.text},
  body: {...Type.body, ...textDirection, color: Palette.textMuted},
  actions: {...rtlRowStyle, flexWrap: 'wrap', gap: 8, marginTop: 10},
  button: {
    minHeight: 44,
    paddingHorizontal: 12,
    justifyContent: 'center',
    borderRadius: 9,
  },
  primary: {backgroundColor: Palette.primary},
  label: {...Type.bodyStrong, color: Palette.text},
});
