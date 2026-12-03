import Svg, {Path} from 'react-native-svg';
import React, {useEffect, useRef, useState} from 'react';
import {
  ActivityIndicator,
  Modal,
  Pressable,
  StyleSheet,
  Text,
  View,
} from 'react-native';
import {
  getCourseDetails,
  hasSession,
  getFullTrackUpgradeQuote,
  type CourseAccessPlan,
} from '../services/roknApi';
import {
  captureAccountSessionBoundary,
  assertAccountSessionBoundary,
} from '../services/accountStorage';
import {Palette, Type, textDirection} from '../constants/designSystem';
import CourseSubscriptionSheet from './CourseSubscriptionSheet';
import type {CourseCheckoutFeature} from '../services/api/courseCheckout';

type Props = {
  visible: boolean;
  courseId: string;
  courseTitle: string;
  completed?: boolean;
  onClose: () => void;
  onUpgraded?: () => void | Promise<void>;
  embedded?: boolean;
  requiredFeature?: CourseCheckoutFeature;
  quotaExhausted?: boolean;
  onGuestCheckout?: (planCode: string) => void;
  firstPurchase?: boolean;
};

export default function FullTrackUpgradeSheet({
  visible,
  courseId,
  courseTitle,
  onClose,
  onUpgraded,
  embedded = false,
  requiredFeature,
  quotaExhausted = false,
  firstPurchase = false,
  onGuestCheckout,
}: Props) {
  const [guest, setGuest] = useState(false);
  const [plans, setPlans] = useState<CourseAccessPlan[]>([]);
  const [selected, setSelected] = useState('');
  const [hasProjects, setHasProjects] = useState(false);
  const [courseRevision, setCourseRevision] = useState<number>();
  const [error, setError] = useState('');
  const [unavailable, setUnavailable] = useState(false);
  const [reload, setReload] = useState(0);
  const generation = useRef(0);
  const callbacks = useRef({onClose, onUpgraded});
  callbacks.current = {onClose, onUpgraded};
  useEffect(() => {
    const token = ++generation.current;
    setPlans([]);
    setError('');
    setUnavailable(false);
    if (!visible) return;
    void (async () => {
      try {
        const boundary = await captureAccountSessionBoundary();
        const [course, upgrade, signedIn] = await Promise.all([
          getCourseDetails(courseId),
          firstPurchase
            ? null
            : getFullTrackUpgradeQuote(courseId, {requiredFeature}),
          firstPurchase ? hasSession() : true,
        ]);
        assertAccountSessionBoundary(boundary);
        if (token !== generation.current) return;
        if (
          upgrade &&
          (upgrade.alreadyUpgraded || upgrade.upgradeAvailable === false)
        ) {
          setUnavailable(true);
          return;
        }
        if (upgrade && !Array.isArray(upgrade.availablePlanCodes))
          throw new Error('COURSE_UPGRADE_AVAILABILITY_MISSING');
        const available = course.accessPlans.filter(plan =>
          upgrade
            ? upgrade.availablePlanCodes!.includes(plan.code)
            : requiredFeature === 'project_submission'
            ? plan.projectsEnabled === true
            : plan.chatEnabled && plan.chatMessageLimit > 0,
        );
        setGuest(!signedIn);
        if (!available.length) {
          setUnavailable(true);
          return;
        }
        setPlans(available);
        setSelected(available[0].code);
        setHasProjects(course.projectCount > 0);
        setCourseRevision(course.publishedRevision);
      } catch {
        if (token === generation.current) setError('تعذّر عرض الاشتراكات');
      }
    })();
    return () => {
      generation.current += 1;
    };
  }, [courseId, firstPurchase, reload, requiredFeature, visible]);
  if (plans.length)
    return (
      <CourseSubscriptionSheet
        visible={visible}
        courseId={courseId}
        courseTitle={courseTitle}
        courseRevision={courseRevision}
        plans={plans}
        selectedPlan={plans.find(plan => plan.code === selected)}
        onSelectPlan={plan => setSelected(plan.code)}
        onClose={onClose}
        onCompleted={async () => {
          await callbacks.current.onUpgraded?.();
          callbacks.current.onClose();
        }}
        hasProjects={hasProjects}
        mode={firstPurchase ? 'purchase' : 'upgrade'}
        onSignInToBuy={
          guest && onGuestCheckout ? () => onGuestCheckout(selected) : undefined
        }
        requiredFeature={requiredFeature}
        embedded={embedded}
      />
    );
  const loading = (
    <View accessibilityViewIsModal={!embedded} style={styles.loading}>
      {unavailable ? (
        <Text accessibilityRole="alert" style={styles.error}>
          {quotaExhausted
            ? 'استخدمت كل رسائلك\nلا يوجد اشتراك أعلى متاح لهذا الكورس'
            : 'لا يوجد اشتراك متاح بهذه الميزة لهذا الكورس'}
        </Text>
      ) : error ? (
        <>
          <Svg
            aria-hidden={true}
            width={26}
            height={26}
            style={{marginBottom: 8}}
            viewBox="0 0 24 24">
            <Path
              fill="#EBC28B"
              d="M12 5.99 19.53 19H4.47L12 5.99 M12 2 1 21h22L12 2z M11 10h2v5h-2z M11 16h2v2h-2z"
            />
          </Svg>
          <Text accessibilityRole="alert" style={styles.error}>
            {error}
          </Text>
          <Pressable
            accessibilityRole="button"
            accessibilityLabel="إعادة المحاولة"
            onPress={() => setReload(value => value + 1)}
            style={[
              styles.button,
              {
                width: 48,
                borderRadius: 24,
                backgroundColor: '#273447',
                marginTop: 12,
              },
            ]}>
            <Svg aria-hidden={true} width={24} height={24} viewBox="0 0 24 24">
              <Path
                fill="#ecf1f9"
                d="M17.65 6.35C16.2 4.9 14.21 4 12 4c-4.42 0-7.99 3.58-7.99 8s3.57 8 7.99 8c3.73 0 6.84-2.55 7.73-6h-2.08c-.82 2.33-3.04 4-5.65 4-3.31 0-6-2.69-6-6s2.69-6 6-6c1.66 0 3.14.69 4.22 1.78L13 11h7V4l-2.35 2.35z"
              />
            </Svg>
          </Pressable>
        </>
      ) : (
        <ActivityIndicator
          accessibilityLabel="جارٍ تجهيز الترقية"
          color={Palette.primary}
        />
      )}
      {!embedded && (
        <Pressable
          accessibilityRole="button"
          onPress={onClose}
          accessibilityLabel="إغلاق"
          style={[
            styles.button,
            {position: 'absolute', top: 6, left: 8, width: 48},
          ]}>
          <Text style={[styles.error, {fontSize: 24}]}>×</Text>
        </Pressable>
      )}
    </View>
  );
  return embedded ? (
    loading
  ) : (
    <Modal visible={visible} transparent onRequestClose={onClose}>
      <View style={styles.root}>
        <Pressable
          accessibilityRole="button"
          accessibilityLabel="إغلاق"
          onPress={onClose}
          style={styles.backdrop}
        />
        {loading}
      </View>
    </Modal>
  );
}
const styles = StyleSheet.create({
  root: {flex: 1, justifyContent: 'flex-end'},
  backdrop: {
    ...StyleSheet.absoluteFillObject,
    backgroundColor: Palette.overlay,
  },
  loading: {
    padding: 24,
    backgroundColor: Palette.surface,
    borderTopLeftRadius: 24,
    borderTopRightRadius: 24,
    alignItems: 'center',
    justifyContent: 'center',
    minHeight: 160,
  },
  error: {
    ...Type.body,
    ...textDirection,
    textAlign: 'center',
    color: Palette.text,
  },
  button: {minHeight: 48, alignItems: 'center', justifyContent: 'center'},
});
