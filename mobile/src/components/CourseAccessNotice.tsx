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

import Svg, {Path} from 'react-native-svg';
// Material Icons by Google, Apache-2.0
const paths = {
  refresh:
    'M17.65 6.35C16.2 4.9 14.21 4 12 4c-4.42 0-7.99 3.58-7.99 8s3.57 8 7.99 8c3.73 0 6.84-2.55 7.73-6h-2.08c-.82 2.33-3.04 4-5.65 4-3.31 0-6-2.69-6-6s2.69-6 6-6c1.66 0 3.14.69 4.22 1.78L13 11h7V4l-2.35 2.35z',
  play: 'M8 5v14l11-7z',
  back: 'M12 4l-1.41 1.41L16.17 11H4v2h12.17l-5.58 5.59L12 20l8-8z',
};
const Mark = ({
  name,
  size = 20,
  color = '#eef2f7',
}: {
  name: keyof typeof paths;
  size?: number;
  color?: string;
}) => (
  <Svg aria-hidden={true} width={size} height={size} viewBox="0 0 24 24">
    <Path fill={color} d={paths[name]} />
  </Svg>
);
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
        {!!body && (
          <Text
            style={[
              styles.body,
              !body.includes('\n') && {textAlign: 'center'},
            ]}>
            {body}
          </Text>
        )}
        <View style={styles.actions}>
          {action && onAction && (
            <Pressable
              accessibilityRole="button"
              accessibilityLabel={action}
              onPress={onAction}
              style={({pressed}) => [
                styles.button,
                action === 'إعادة المحاولة' ? styles.retry : styles.primary,
                pressed && {opacity: 0.72},
              ]}>
              {action === 'إعادة المحاولة' ? (
                <Mark name="refresh" size={24} />
              ) : (
                <Text style={styles.label}>{action}</Text>
              )}
            </Pressable>
          )}
          {dismiss && onClose && (
            <Pressable
              accessibilityRole="button"
              accessibilityLabel={dismiss}
              onPress={onClose}
              style={({pressed}) => [
                styles.button,
                styles.dismiss,
                pressed && {opacity: 0.72},
              ]}>
              <Mark
                name={dismiss === 'متابعة المشاهدة' ? 'play' : 'back'}
                size={17}
              />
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
  title: {
    ...Type.section,
    ...textDirection,
    textAlign: 'center',
    color: Palette.text,
  },
  body: {...Type.body, ...textDirection, color: Palette.textMuted},
  actions: {
    ...rtlRowStyle,
    justifyContent: 'center',
    flexWrap: 'wrap',
    gap: 8,
    marginTop: 10,
  },
  button: {
    minHeight: 48,
    paddingHorizontal: 12,
    justifyContent: 'center',
    borderRadius: 9,
  },
  primary: {backgroundColor: Palette.primary},
  retry: {
    width: 48,
    height: 48,
    borderRadius: 24,
    paddingHorizontal: 0,
    alignItems: 'center',
    borderWidth: 1,
    borderColor: '#526074',
    backgroundColor: '#1c2736',
  },
  dismiss: {
    ...rtlRowStyle,
    alignItems: 'center',
    gap: 5,
    backgroundColor: '#263447',
    borderRadius: 16,
    minHeight: 48,
  },
  label: {...Type.bodyStrong, fontSize: 13, color: Palette.text},
});
