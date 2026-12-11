import {useQuery, useQueryClient} from '@tanstack/react-query';
import {
  captureScopedBoundary,
  useAccountQueryScope,
} from '../services/query/accountQueryScope';
import {accountQueryKeys} from '../services/query/queryKeys';
import {useFocusEffect} from '@react-navigation/native';
import React, {useCallback, useRef, useState} from 'react';
import {
  ActivityIndicator,
  Alert,
  Pressable,
  RefreshControl,
  StyleSheet,
  Text,
  View,
} from 'react-native';
import {useSafeAreaInsets} from 'react-native-safe-area-context';
import {useSelector} from 'react-redux';
import AppWindow from 'lucide-react-native/icons/app-window';
import RectangleHorizontal from 'lucide-react-native/icons/rectangle-horizontal';
import Smartphone from 'lucide-react-native/icons/smartphone';
import Tablet from 'lucide-react-native/icons/tablet';
import {Container, Content} from '../components/containers/Containers';
import {ResponsiveFrame} from '../components/ui/PremiumUI';
import HeaderWithBack from '../components/view/HeaderWithBack';
import {formatRoknDate} from '../utils/dateTime';
import {
  Palette,
  Radius,
  Spacing,
  Type,
  rtlRowStyle,
  textDirection,
} from '../constants/designSystem';
import {
  getDeviceSessions,
  revokeDeviceSession,
  revokeOtherDeviceSessions,
  type DeviceSession,
} from '../services/deviceSessions';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  sessionIdentityKey,
} from '../services/accountStorage';
import {
  currentDeviceClass,
  type RoknDeviceClass,
} from '../constants/deviceClass';
import type {RootState} from '../store/store';
import {learnerCopy} from '../constants/learnerCopy';

const dateLabel = (value?: string | null) => {
  if (!value) return 'غير معروف';
  return (
    formatRoknDate(value, {
      dateStyle: 'medium',
      timeStyle: 'short',
    }) || 'غير معروف'
  );
};

const deviceClassForSession = (session: DeviceSession): RoknDeviceClass =>
  session.device_class || (session.current ? currentDeviceClass() : 'phone');

const sessionLabel = (session: DeviceSession) => {
  if (session.platform === 'web') return 'متصفح ويب';
  if (!session.current && !session.device_class)
    return session.platform === 'android'
      ? 'جهاز Android'
      : session.platform === 'ios'
      ? 'جهاز iOS'
      : 'جهاز غير معروف';
  const tablet = deviceClassForSession(session) === 'tablet';
  if (session.platform === 'android') {
    return tablet ? 'جهاز لوحي Android' : 'هاتف Android';
  }
  if (session.platform === 'ios') return tablet ? 'iPad' : 'iPhone';
  return tablet ? 'جهاز لوحي' : 'هاتف';
};

const SessionDeviceIcon = ({
  deviceClass,
  platform,
}: {
  deviceClass: RoknDeviceClass | null;
  platform: string;
}) => {
  const Icon =
    platform === 'web'
      ? AppWindow
      : !deviceClass
      ? RectangleHorizontal
      : deviceClass === 'tablet'
      ? Tablet
      : Smartphone;
  return <Icon size={26} color={Palette.textMuted} strokeWidth={1.7} />;
};

type RevocationOwner = {identity: string; visit: number};

export default function DeviceSessions() {
  const insets = useSafeAreaInsets();
  const storedUser = useSelector((state: RootState) => state.auth.userData);
  const accountIdentity = sessionIdentityKey(storedUser);
  const client = useQueryClient();
  const {
    scope,
    failed: scopeFailed,
    retry: retryScope,
  } = useAccountQueryScope(accountIdentity);
  const sessionsKey = React.useMemo(
    () => accountQueryKeys(scope).deviceSessions(),
    [scope],
  );
  const sessionsQuery = useQuery({
    queryKey: sessionsKey,
    enabled: false,
    gcTime: 0,
    queryFn: async ({signal}) => {
      const boundary = await captureScopedBoundary(scope!);
      if (signal.aborted) throw new Error('Device session read cancelled');
      const result = await getDeviceSessions(signal);
      assertAccountSessionBoundary(boundary);
      return result;
    },
  });
  const sessions = sessionsQuery.data ?? [];
  const [removing, setRemoving] = useState<string | null>(null);
  const loading =
    !scopeFailed && sessionsQuery.isPending && !sessionsQuery.isError;
  const refreshing = sessionsQuery.isRefetching;
  const error =
    scopeFailed || sessionsQuery.isError ? 'تعذّر تحميل الأجهزة الآن' : '';
  const setSessions = (
    update: DeviceSession[] | ((rows: DeviceSession[]) => DeviceSession[]),
  ) =>
    client.setQueryData<DeviceSession[]>(sessionsKey, current =>
      typeof update === 'function' ? update(current ?? []) : update,
    );
  const mutationFlightRef = useRef<RevocationOwner | null>(null);
  const pendingRefreshRef = useRef<string | null>(null);
  const screenActiveRef = useRef(false);
  const screenVisitRef = useRef(0);
  const accountIdentityRef = useRef(accountIdentity);
  accountIdentityRef.current = accountIdentity;

  const refetch = sessionsQuery.refetch;
  const load = useCallback(() => {
    if (mutationFlightRef.current?.identity === accountIdentity) {
      pendingRefreshRef.current = accountIdentity;
      return;
    }
    if (scope) void refetch();
    else if (scopeFailed) retryScope();
  }, [accountIdentity, scope, scopeFailed, retryScope, refetch]);

  useFocusEffect(
    useCallback(() => {
      screenActiveRef.current = true;
      if (mutationFlightRef.current?.identity !== accountIdentity) {
        setRemoving(null);
      }
      if (scope) load();
      return () => {
        screenActiveRef.current = false;
        screenVisitRef.current += 1;
        void client.cancelQueries({queryKey: sessionsKey, exact: true});
        pendingRefreshRef.current = null;
      };
    }, [accountIdentity, client, load, scope, sessionsKey]),
  );

  const beginRevocation = (id: string) => {
    const identity = accountIdentityRef.current;
    if (mutationFlightRef.current?.identity === identity) return null;
    const owner = {identity, visit: screenVisitRef.current};
    mutationFlightRef.current = owner;
    // An interrupted pull-to-refresh still deserves one fresh result, but no
    // read may restore a session using a snapshot from inside revocation.
    pendingRefreshRef.current = refreshing ? identity : null;
    void client.cancelQueries({queryKey: sessionsKey, exact: true});
    setRemoving(id);
    return owner;
  };

  const ownsRevocationPresentation = (owner: RevocationOwner) =>
    screenActiveRef.current &&
    owner.visit === screenVisitRef.current &&
    owner.identity === accountIdentityRef.current;

  const finishRevocation = (owner: RevocationOwner) => {
    if (mutationFlightRef.current !== owner) return;
    mutationFlightRef.current = null;
    const refreshRequested = pendingRefreshRef.current === owner.identity;
    pendingRefreshRef.current = null;
    if (
      screenActiveRef.current &&
      owner.identity === accountIdentityRef.current
    ) {
      setRemoving(null);
      // A new visit can reconcile the account's completed request, but must
      // never inherit an old visit's alert or optimistic list mutation.
      if (refreshRequested) load();
    }
  };

  const revoke = (session: DeviceSession) => {
    if (
      session.current ||
      removing ||
      mutationFlightRef.current?.identity === accountIdentityRef.current
    )
      return;
    const dialogIdentity = accountIdentityRef.current;
    const dialogVisit = screenVisitRef.current;
    Alert.alert(
      'تسجيل الخروج من الجهاز',
      `${sessionLabel(session)}\n${
        session.last_used_at
          ? 'آخر استخدام ' + dateLabel(session.last_used_at)
          : session.issued_at
          ? 'تسجيل الدخول ' + dateLabel(session.issued_at)
          : ''
      }`.trim(),
      [
        {text: 'إلغاء', style: 'cancel'},
        {
          text: 'تسجيل الخروج',
          style: 'destructive',
          onPress: async () => {
            if (
              !screenActiveRef.current ||
              dialogVisit !== screenVisitRef.current ||
              dialogIdentity !== accountIdentityRef.current
            )
              return;
            const owner = beginRevocation(session.id);
            if (!owner) return;
            try {
              const boundary = await captureAccountSessionBoundary();
              assertAccountSessionBoundary(boundary);
              if (!ownsRevocationPresentation(owner)) return;
              await revokeDeviceSession(session.id);
              assertAccountSessionBoundary(boundary);
              if (ownsRevocationPresentation(owner)) {
                setSessions(current =>
                  current.filter(item => item.id !== session.id),
                );
              }
            } catch (requestError) {
              if (ownsRevocationPresentation(owner)) {
                if (
                  requestError instanceof Error &&
                  requestError.message === 'ACCOUNT_CHANGED_DURING_REQUEST'
                ) {
                  setSessions([]);
                } else {
                  Alert.alert('لم يتم تسجيل الخروج', learnerCopy.retryLater);
                }
              }
            } finally {
              finishRevocation(owner);
            }
          },
        },
      ],
    );
  };

  const revokeOthers = () => {
    if (
      removing ||
      mutationFlightRef.current?.identity === accountIdentityRef.current ||
      !sessions.some(session => !session.current)
    )
      return;
    const dialogIdentity = accountIdentityRef.current;
    const dialogVisit = screenVisitRef.current;
    Alert.alert(
      'تسجيل الخروج من الأجهزة الأخرى',
      'سيبقى هذا الجهاز مسجّلًا فقط',
      [
        {text: 'إلغاء', style: 'cancel'},
        {
          text: 'تسجيل الخروج',
          style: 'destructive',
          onPress: async () => {
            if (
              !screenActiveRef.current ||
              dialogVisit !== screenVisitRef.current ||
              dialogIdentity !== accountIdentityRef.current
            )
              return;
            const owner = beginRevocation('all');
            if (!owner) return;
            try {
              const boundary = await captureAccountSessionBoundary();
              assertAccountSessionBoundary(boundary);
              if (!ownsRevocationPresentation(owner)) return;
              await revokeOtherDeviceSessions();
              assertAccountSessionBoundary(boundary);
              if (ownsRevocationPresentation(owner)) {
                setSessions(current =>
                  current.filter(session => session.current),
                );
              }
            } catch (requestError) {
              if (ownsRevocationPresentation(owner)) {
                if (
                  requestError instanceof Error &&
                  requestError.message === 'ACCOUNT_CHANGED_DURING_REQUEST'
                ) {
                  setSessions([]);
                } else {
                  Alert.alert('لم يتم تسجيل الخروج', learnerCopy.retryLater);
                }
              }
            } finally {
              finishRevocation(owner);
            }
          },
        },
      ],
    );
  };

  return (
    <Container noPadding>
      <Content
        noPadding
        refreshControl={
          <RefreshControl
            refreshing={refreshing}
            tintColor={Palette.primary}
            onRefresh={load}
          />
        }>
        <ResponsiveFrame>
          <HeaderWithBack title="الأجهزة المسجّلة" />
          <View
            style={[
              styles.content,
              {
                paddingBottom: Math.max(
                  Spacing.section,
                  insets.bottom + Spacing.xl,
                ),
              },
            ]}>
            {loading ? (
              <ActivityIndicator color={Palette.primary} size="large" />
            ) : error ? (
              <View style={styles.stateCard}>
                <Text style={styles.stateText}>{error}</Text>
                <Pressable
                  accessibilityLabel="إعادة تحميل الأجهزة المسجّلة"
                  accessibilityRole="button"
                  style={styles.retryButton}
                  onPress={() => void load()}>
                  <Text style={styles.retryText}>{learnerCopy.retry}</Text>
                </Pressable>
              </View>
            ) : sessions.length === 0 ? (
              <View style={styles.stateCard}>
                <Text style={styles.stateText}>
                  ستظهر أجهزتك هنا بعد تسجيل الدخول عليها
                </Text>
              </View>
            ) : (
              [
                ...sessions.filter(s => s.current),
                ...sessions.filter(s => !s.current),
              ].map(session => (
                <View key={session.id} style={styles.sessionCard}>
                  <View style={styles.sessionHeader}>
                    <View
                      accessibilityElementsHidden
                      importantForAccessibility="no-hide-descendants"
                      style={styles.deviceIcon}>
                      <SessionDeviceIcon
                        platform={session.platform}
                        deviceClass={
                          session.device_class ||
                          (session.current ? currentDeviceClass() : null)
                        }
                      />
                    </View>
                    <View style={styles.sessionCopy}>
                      <View style={styles.sessionTitleRow}>
                        <Text style={styles.sessionTitle}>
                          {sessionLabel(session)}
                        </Text>
                        {session.current && (
                          <View style={styles.currentPill}>
                            <Text style={styles.currentText}>هذا الجهاز</Text>
                          </View>
                        )}
                      </View>
                      <Text style={styles.sessionMeta}>
                        {session.last_used_at
                          ? 'آخر استخدام'
                          : session.issued_at
                          ? 'تسجيل الدخول'
                          : 'آخر استخدام'}{' '}
                        {dateLabel(session.last_used_at || session.issued_at)}
                      </Text>
                    </View>
                    {!session.current && (
                      <Pressable
                        accessibilityRole="button"
                        accessibilityLabel={`تسجيل الخروج من ${sessionLabel(
                          session,
                        )}`}
                        disabled={Boolean(removing)}
                        onPress={() => revoke(session)}
                        style={({pressed}) => [
                          styles.logoutButton,
                          pressed && styles.pressed,
                        ]}>
                        {removing === session.id ? (
                          <ActivityIndicator color={Palette.danger} />
                        ) : (
                          <Text style={styles.logoutText}>تسجيل الخروج</Text>
                        )}
                      </Pressable>
                    )}
                  </View>
                </View>
              ))
            )}
            {sessions.filter(session => !session.current).length > 1 &&
              !loading &&
              !error && (
                <Pressable
                  accessibilityRole="button"
                  disabled={Boolean(removing)}
                  onPress={revokeOthers}
                  style={styles.logoutOthersButton}>
                  {removing === 'all' ? (
                    <ActivityIndicator color={Palette.danger} />
                  ) : (
                    <Text style={[styles.logoutText, {color: Palette.danger}]}>
                      تسجيل الخروج من الأجهزة الأخرى
                    </Text>
                  )}
                </Pressable>
              )}
          </View>
        </ResponsiveFrame>
      </Content>
    </Container>
  );
}

const styles = StyleSheet.create({
  content: {paddingTop: Spacing.sm},
  intro: {
    ...Type.body,
    ...textDirection,
    color: Palette.textMuted,
    marginBottom: Spacing.sm,
  },
  sessionCard: {
    paddingVertical: Spacing.md,
    borderBottomWidth: StyleSheet.hairlineWidth,
    borderBottomColor: Palette.lineSoft,
  },
  sessionHeader: {...rtlRowStyle, alignItems: 'center', gap: Spacing.xs},
  deviceIcon: {
    width: 44,
    height: 44,
    flexShrink: 0,
    alignItems: 'center',
    justifyContent: 'center',
  },
  sessionCopy: {flex: 1, minWidth: 0},
  sessionTitleRow: {
    ...rtlRowStyle,
    flexWrap: 'wrap',
    alignItems: 'center',
    gap: Spacing.sm,
  },
  sessionTitle: {...Type.bodyStrong, ...textDirection, color: Palette.text},
  sessionMeta: {
    ...Type.caption,
    ...textDirection,
    color: Palette.textMuted,
    marginTop: Spacing.xs,
  },
  currentPill: {
    borderRadius: Radius.pill,
    backgroundColor: Palette.primarySoft,
    paddingHorizontal: Spacing.sm,
    paddingVertical: Spacing.xs,
  },
  currentText: {...Type.caption, color: Palette.primaryTintSelected},
  logoutButton: {
    alignItems: 'flex-start',
    flexShrink: 0,
    paddingHorizontal: 4,
    marginTop: Spacing.xs,
    minHeight: 48,
    justifyContent: 'center',
  },
  logoutOthersButton: {
    alignItems: 'center',
    justifyContent: 'center',
    minHeight: 48,
    marginTop: Spacing.lg,
    paddingVertical: Spacing.sm,
    borderRadius: Radius.md,
    borderWidth: 1,
    borderColor: Palette.lineSoft,
    paddingHorizontal: Spacing.md,
  },
  logoutText: {...Type.caption, ...textDirection, color: Palette.text},
  stateCard: {padding: Spacing.xl, alignItems: 'center', gap: Spacing.md},
  stateText: {...Type.body, ...textDirection, color: Palette.textMuted},
  retryButton: {
    minHeight: 48,
    justifyContent: 'center',
    paddingHorizontal: Spacing.lg,
    borderRadius: Radius.md,
    backgroundColor: Palette.primary,
  },
  retryText: {...Type.body, color: Palette.text},
  pressed: {opacity: 0.72},
});
