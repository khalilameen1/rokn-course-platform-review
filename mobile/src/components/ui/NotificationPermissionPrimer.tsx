import React, {useCallback, useEffect, useMemo, useRef, useState} from 'react';
import {
  ActivityIndicator,
  AppState,
  Linking,
  Modal,
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  View,
} from 'react-native';
import {useSafeAreaInsets} from 'react-native-safe-area-context';
import {
  Accessibility,
  Palette,
  Radius,
  Spacing,
  Type,
  rtlRowStyle,
  textDirection,
} from '../../constants/designSystem';
import {areSmartRemindersSupported} from '../../services/smartReminders';
import {MoreBellIcon} from '../../assets/SVG';
import {useReducedMotion} from '../../hooks/useReducedMotion';
import {learnerCopy} from '../../constants/learnerCopy';

type PrimerPhase =
  | 'idle'
  | 'requesting'
  | 'denied'
  | 'failed'
  | 'settings_failed';

type Props = {
  context: 'course' | 'settings';
  visible: boolean;
  onClose: () => void;
  // False means OS permission was denied. Activation/storage failures reject.
  onEnable: () => Promise<boolean>;
};

export default function NotificationPermissionPrimer({
  context,
  visible,
  onClose,
  onEnable,
}: Props) {
  const insets = useSafeAreaInsets();
  const reducedMotion = useReducedMotion();
  const [phase, setPhase] = useState<PrimerPhase>('idle');
  const visit = useMemo(() => ({visible}), [visible]);
  const visitRef = useRef(visit);
  visitRef.current = visit;
  const automaticallyStartedVisit = useRef<typeof visit | null>(null);
  const mountedRef = useRef(false);
  const requestFlightRef = useRef<{visit: typeof visit} | null>(null);
  const settingsReturnRef = useRef<{
    visit: typeof visit;
    backgrounded: boolean;
  } | null>(null);
  const supported = areSmartRemindersSupported();

  useEffect(() => {
    mountedRef.current = true;
    return () => {
      mountedRef.current = false;
    };
  }, []);

  useEffect(() => {
    settingsReturnRef.current = null;
    // Hiding the view cannot cancel an OS request or an account write. Retain
    // that physical flight until it settles, but retire its presentation.
    setPhase(visible && requestFlightRef.current ? 'requesting' : 'idle');
  }, [visit, visible]);

  const runEnable = useCallback(async () => {
    if (
      !mountedRef.current ||
      !visit.visible ||
      visitRef.current !== visit ||
      requestFlightRef.current
    )
      return;
    const flight = {visit};
    requestFlightRef.current = flight;
    const isCurrent = () => mountedRef.current && visitRef.current === visit;
    setPhase('requesting');
    try {
      const granted = await onEnable();
      if (!isCurrent()) return;
      if (granted) onClose();
      else setPhase('denied');
    } catch {
      if (isCurrent()) setPhase('failed');
    } finally {
      if (requestFlightRef.current === flight) {
        requestFlightRef.current = null;
        // An old result must not close or relabel a newly opened primer. Only
        // release its busy state so the new visit can explicitly try again.
        if (
          mountedRef.current &&
          visitRef.current !== visit &&
          visitRef.current.visible
        )
          setPhase('idle');
      }
    }
  }, [onClose, onEnable, visit]);

  // The settings switch already requested activation. Only present a sheet
  // there if permission or registration needs the learner's attention.
  useEffect(() => {
    if (context !== 'settings' || !visible || !supported || phase !== 'idle' ||
        requestFlightRef.current || automaticallyStartedVisit.current === visit) return;
    automaticallyStartedVisit.current = visit;
    void runEnable();
  }, [context, phase, runEnable, supported, visible, visit]);

  useEffect(() => {
    if (!visible) return;
    const subscription = AppState.addEventListener('change', state => {
      const returning = settingsReturnRef.current;
      if (!returning || returning.visit !== visitRef.current) return;
      if (state === 'inactive' || state === 'background') {
        returning.backgrounded = true;
        return;
      }
      if (state !== 'active' || !returning.backgrounded) return;
      settingsReturnRef.current = null;
      // Launch completion is not a return signal. The actual foreground
      // transition uses the same denial/failure/success owner as a manual tap.
      void runEnable();
    });
    return () => subscription.remove();
  }, [runEnable, visible]);

  const copy = useMemo(() => {
    if (!supported) {
      return {
        title: 'الإشعارات غير متاحة',
        body: 'ستجد تحديثاتك داخل ركن',

        action: 'إغلاق',
      };
    }
    if (phase === 'denied') {
      return {
        title: 'الإشعارات متوقفة',
        body: 'اسمح بإشعارات ركن من إعدادات الهاتف',

        action: 'فتح إعدادات الهاتف',
      };
    }
    if (phase === 'failed') {
      return {
        title: 'تعذّر تفعيل الإشعارات',
        body: learnerCopy.networkRetry,

        action: learnerCopy.retry,
      };
    }
    if (phase === 'settings_failed') {
      return {
        title: 'تعذّر فتح إعدادات الهاتف',
        body: learnerCopy.retry,

        action: 'فتح إعدادات الهاتف',
      };
    }
    return {
      title:
        context === 'course' ? 'نفكّرك تكمّل الكورس؟' : 'توصلك إشعارات رُكن؟',
      body: context === 'course' ? '' : 'تابع جديد الكورسات ومواعيد التعلّم',

      action: 'فعّل الإشعارات',
    };
  }, [context, phase, supported]);

  const close = () => {
    if (!requestFlightRef.current) onClose();
  };

  const handlePrimary = async () => {
    if (!visible || requestFlightRef.current || settingsReturnRef.current)
      return;
    if (!supported) {
      onClose();
      return;
    }
    if (phase === 'denied' || phase === 'settings_failed') {
      const returning = {visit, backgrounded: false};
      settingsReturnRef.current = returning;
      try {
        await Linking.openSettings();
      } catch {
        if (settingsReturnRef.current !== returning) return;
        settingsReturnRef.current = null;
        if (mountedRef.current && visitRef.current === visit)
          setPhase('settings_failed');
      }
      return;
    }
    await runEnable();
  };

  return (
    <Modal
      animationType={reducedMotion ? 'none' : 'fade'}
      onRequestClose={close}
      statusBarTranslucent
      transparent
      visible={visible && (context === 'course' || !supported || (phase !== 'idle' && phase !== 'requesting'))}>
      <View style={styles.overlay}>
        <ScrollView
          bounces={false}
          contentContainerStyle={[
            styles.scrollContent,
            {
              paddingTop: Math.max(insets.top, Spacing.lg),
              paddingBottom: Math.max(insets.bottom, Spacing.lg),
              paddingLeft: Math.max(insets.left + Spacing.md, Spacing.md),
              paddingRight: Math.max(insets.right + Spacing.md, Spacing.md),
            },
          ]}
          keyboardShouldPersistTaps="handled"
          showsVerticalScrollIndicator={false}>
          <View accessibilityViewIsModal style={styles.card}>
            <View style={styles.stateIcon} accessible={false}>
              <MoreBellIcon height={30} width={30} />
            </View>
            <Text accessibilityRole="header" style={styles.title}>
              {copy.title}
            </Text>
            {!!copy.body && <Text style={styles.body}>{copy.body}</Text>}

            <Pressable
              accessibilityRole="button"
              accessibilityState={{
                busy: phase === 'requesting',
                disabled: phase === 'requesting',
              }}
              disabled={phase === 'requesting'}
              onPress={() => void handlePrimary()}
              style={({pressed}) => [
                styles.primary,
                phase === 'requesting' && styles.primaryDisabled,
                pressed && styles.pressed,
              ]}>
              {phase === 'requesting' ? (
                <View style={styles.loadingRow}>
                  <ActivityIndicator color="#FFFFFF" size="small" />
                  <Text style={styles.primaryText}>جارٍ التفعيل</Text>
                </View>
              ) : (
                <Text style={styles.primaryText}>{copy.action}</Text>
              )}
            </Pressable>

            {supported && (
              <Pressable
                accessibilityRole="button"
                accessibilityState={{disabled: phase === 'requesting'}}
                disabled={phase === 'requesting'}
                onPress={close}
                style={({pressed}) => [
                  styles.later,
                  pressed && styles.pressed,
                ]}>
                <Text style={styles.laterText}>لاحقًا</Text>
              </Pressable>
            )}
          </View>
        </ScrollView>
      </View>
    </Modal>
  );
}

const styles = StyleSheet.create({
  overlay: {
    flex: 1,
    backgroundColor: 'rgba(2,4,8,0.82)',
  },
  scrollContent: {
    flexGrow: 1,
    alignItems: 'center',
    justifyContent: 'center',
    paddingHorizontal: Spacing.md,
  },
  card: {
    width: '100%',
    maxWidth: 480,
    overflow: 'hidden',
    padding: Spacing.lg,
    borderRadius: Radius.xl,
    borderWidth: 1,
    borderColor: 'rgba(123,163,235,0.22)',
    backgroundColor: Palette.surface,
  },
  stateIcon: {
    width: 64,
    height: 64,
    alignSelf: 'center',
    alignItems: 'center',
    justifyContent: 'center',
    marginBottom: Spacing.md,
    borderRadius: 22,
    backgroundColor: Palette.primarySoft,
  },
  title: {
    ...Type.title,
    ...textDirection,
    alignSelf: 'stretch',
    color: Palette.text,
    textAlign: 'center',
    marginTop: Spacing.xxs,
  },
  body: {
    ...Type.body,
    ...textDirection,
    alignSelf: 'stretch',
    color: Palette.textMuted,
    textAlign: 'center',
    marginTop: Spacing.xs,
  },
  primary: {
    width: '100%',
    minHeight: 54,
    alignItems: 'center',
    justifyContent: 'center',
    marginTop: Spacing.lg,
    paddingHorizontal: Spacing.md,
    borderRadius: Radius.md,
    backgroundColor: Palette.primary,
  },
  primaryDisabled: {opacity: 0.68},
  primaryText: {...Type.button, ...textDirection, color: '#FFFFFF'},
  loadingRow: {...rtlRowStyle, alignItems: 'center', gap: Spacing.sm},
  later: {
    minHeight: Accessibility.minTouchTarget,
    alignSelf: 'center',
    alignItems: 'center',
    justifyContent: 'center',
    paddingHorizontal: Spacing.lg,
  },
  laterText: {...Type.bodyStrong, ...textDirection, color: Palette.textMuted},
  pressed: {opacity: 0.72, transform: [{scale: 0.985}]},
});
