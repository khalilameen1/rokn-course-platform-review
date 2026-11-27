import {useEffect, useRef, useState} from 'react';
import {Alert, Platform} from 'react-native';
import type {AppDispatch} from '../../store/store';
import {deleteAccount} from '../../store/actions/auth';
import {LogOut, saveLoginData} from '../../store/reducers/auth';
import {
  AsyncKeys,
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  clearAccountScopedStorage,
  extractApiToken,
  extractUserProfile,
  getItem,
  rotateGuestStorageScope,
} from '../../services/accountStorage';
import {
  cancelLearningReminders,
  setSmartRemindersEnabled,
} from '../../services/smartReminders';
import {clearAccountPushState} from '../../services/pushAccountCleanup';
import {getStoredPushDeviceToken} from '../../services/pushDeviceState';
import {clearCurrentAccountLearningFiles} from '../../components/VideoPlayer/courseLearningApi';
import {
  accountDeletionCredential,
  socialProviderForSession,
} from '../../services/accountDeletionReauth';
import {
  signInWithSocialProvider,
  type SocialAuthSession,
} from '../../services/socialAuth';
import {socialAuthResponseCode} from '../../services/socialAuthContract';
import {refreshNativeSession} from '../../services/nativeSessionRefresh';
import {toArabicDigits} from '../../constants/arabicFormatting';
import {revokeCurrentDeviceSession} from '../../services/deviceSessions';
import {
  getPublicAppSettings,
  safeDashboardUrl,
} from '../../services/publicAppSettings';
import type {PublicAppSettings} from '../../services/publicAppSettings';
import {accountDeletionUrl} from './settingsData';
import type {SettingsNavigation} from './types';
import {configuredAppStoreUrl} from '../../services/publicLinks';
import {clearTransientChatCache} from '../../utils/fileCache';
import {clearPendingLoginReturnTo} from '../../navigation/authReturn';
import {rootResetState} from '../../navigation/rootRoutes';
import {openExternalUrlOnce} from '../../services/systemActions';
import {revokeReauthenticationSession} from '../../services/accountDeletion';
import {
  deleteSecureSessionIfToken,
  peekSecureSession,
  updateSecureSessionForOwner,
} from '../../services/secureSession';
import {learnerCopy} from '../../constants/learnerCopy';
import type {APIError} from '../../constants/apiErrors';

export const useAccountSettingsActions = ({
  dispatch,
  navigation,
  userData,
}: {
  dispatch: AppDispatch;
  navigation: SettingsNavigation;
  userData: unknown;
}) => {
  const [deletingAccount, setDeletingAccount] = useState(false);
  // React state is not synchronous: two alert callbacks can run before the
  // disabled state is painted. One boundary also prevents logout racing an
  // already-confirmed deletion and clearing its reauthentication state.
  const accountExitFlightRef = useRef<'delete' | 'logout' | null>(null);
  const [storeRatingAvailable, setStoreRatingAvailable] = useState(
    Boolean(configuredAppStoreUrl()),
  );

  useEffect(() => {
    let active = true;
    void getPublicAppSettings()
      .then(settings => {
        if (!active) return;
        const configuredUrl =
          Platform.OS === 'android'
            ? safeDashboardUrl(settings.android_app_url)
            : safeDashboardUrl(settings.ios_app_url) ||
              safeDashboardUrl(configuredAppStoreUrl());
        setStoreRatingAvailable(Boolean(configuredUrl));
      })
      .catch(() => undefined);
    return () => {
      active = false;
    };
  }, []);

  const openAccountDeletionPage = async () => {
    try {
      await openExternalUrlOnce(accountDeletionUrl);
    } catch {
      Alert.alert('تعذّر فتح الصفحة', 'اطلب حذف الحساب عبر الدعم');
    }
  };

  const openStoreRating = async () => {
    try {
      const settings = await getPublicAppSettings().catch(
        (): PublicAppSettings => ({}),
      );
      if (Platform.OS === 'android') {
        const dashboardUrl = safeDashboardUrl(settings.android_app_url);
        await openExternalUrlOnce(
          dashboardUrl || 'market://details?id=com.rokn',
          'https://play.google.com/store/apps/details?id=com.rokn',
        );
        return;
      }
      const appStoreUrl =
        safeDashboardUrl(settings.ios_app_url) ||
        safeDashboardUrl(configuredAppStoreUrl());
      if (appStoreUrl) {
        await openExternalUrlOnce(appStoreUrl);
        return;
      }
      Alert.alert('تعذّر فتح التقييم', learnerCopy.retry);
    } catch {
      if (Platform.OS === 'android') {
        try {
          await openExternalUrlOnce(
            'https://play.google.com/store/apps/details?id=com.rokn',
          );
          return;
        } catch {
          // Fall through to the same visible recovery as iOS.
        }
      }
      Alert.alert('تعذّر فتح التقييم', learnerCopy.retry);
    }
  };

  const completeLocalLogout = async (
    sessionToken: string,
    accountScope: string,
    preserveFinancialRecovery = false,
    rotationKey?: string,
  ) => {
    // False is an ownership change, while failed durable deletion rejects and
    // leaves the same account available for an explicit logout retry.
    if (!(await deleteSecureSessionIfToken(sessionToken, rotationKey))) return false;
    const deletedEpoch = peekSecureSession().epoch;
    const stillLoggedOut = () => {
      const current = peekSecureSession();
      return (
        current.epoch === deletedEpoch && !extractApiToken(current.session)
      );
    };
    if (!stillLoggedOut()) return false;
    await clearCurrentAccountLearningFiles(accountScope).catch(() => undefined);
    if (!stillLoggedOut()) return false;
    await clearTransientChatCache({accountBoundary: true}).catch(
      () => undefined,
    );
    if (!stillLoggedOut()) return false;
    await clearAccountScopedStorage(accountScope, {
      preserveFinancialRecovery,
    }).catch(() => undefined);
    if (!stillLoggedOut()) return false;
    await clearPendingLoginReturnTo().catch(() => undefined);
    if (!stillLoggedOut()) return false;
    await rotateGuestStorageScope().catch(() => undefined);
    if (!stillLoggedOut()) return false;
    dispatch(LogOut());
    navigation.reset(rootResetState({name: 'Home'}));
    return true;
  };

  const logout = () =>
    Alert.alert('تسجيل الخروج', 'سيخرج حسابك من هذا الجهاز فقط', [
      {text: 'إلغاء', style: 'cancel'},
      {
        text: 'تسجيل الخروج',
        style: 'destructive',
        onPress: async () => {
          if (accountExitFlightRef.current) return;
          accountExitFlightRef.current = 'logout';
          try {
            const snapshot = peekSecureSession();
            const rotationKey = snapshot.rotationKey;
            const sessionToken = extractApiToken(rotationKey ? snapshot.session : userData);
            const boundary = await captureAccountSessionBoundary();
            if (
              !sessionToken ||
              extractApiToken(await getItem(AsyncKeys.USER_DATA)) !==
                sessionToken
            ) {
              return;
            }
            assertAccountSessionBoundary(boundary);
            const accountScope = boundary.scope;
            cancelLearningReminders();
            await setSmartRemindersEnabled(false, boundary).catch(
              () => undefined,
            );
            let serverSessionRevoked = false;
            if (sessionToken) {
              try {
                const deviceToken = await getStoredPushDeviceToken(boundary);
                await revokeCurrentDeviceSession(deviceToken, {
                  preservePersistedSessionOnUnauthorized: true,
                  session: {epoch: boundary.epoch, token: sessionToken},
                });
                serverSessionRevoked = true;
              } catch {
                if (rotationKey) {
                  Alert.alert('لم يكتمل تسجيل الخروج', learnerCopy.retry);
                  return;
                }
                // The local session still closes when the API is unavailable.
              }
            }
            const pushInvalidationDurable =
              await clearAccountPushState(boundary)
                .then(() => true)
                .catch(() => false);
            assertAccountSessionBoundary(boundary);
            if (!serverSessionRevoked && !pushInvalidationDurable) {
              Alert.alert('لم يكتمل تسجيل الخروج', learnerCopy.retry);
              return;
            }
            // Secure credential deletion is the durable device-side logout
            // boundary. Do not reset the UI while a bearer or completed OAuth
            // receipt may still be recoverable on the next cold start.
            await completeLocalLogout(sessionToken, accountScope, true, rotationKey);
          } catch (error) {
            if (
              !(
                error instanceof Error &&
                error.message === 'ACCOUNT_CHANGED_DURING_REQUEST'
              )
            ) {
              Alert.alert('لم يكتمل تسجيل الخروج', learnerCopy.retry);
            }
          } finally {
            accountExitFlightRef.current = null;
          }
        },
      },
    ]);

  const deleteCurrentAccount = async () => {
    if (deletingAccount || accountExitFlightRef.current) return;
    const token = extractApiToken(userData);
    if (!token) {
      Alert.alert('سجّل الدخول', 'أكد هويتك أولًا', [
        {text: 'إلغاء', style: 'cancel'},
        {
          text: 'تسجيل الدخول',
          onPress: () =>
            navigation.navigate('Login', {
              returnTo: {name: 'Settings'},
            }),
        },
      ]);
      return;
    }

    accountExitFlightRef.current = 'delete';
    setDeletingAccount(true);
    let accountDeleted = false;
    let deletionRequested = false;
    let reauthenticationToken = '';
    let reauthenticatedSession: SocialAuthSession | null = null;
    let reauthenticationMatchesCurrentAccount = false;
    let reauthenticationCommitted = false;
    let deletedSessionToken = '';
    let deletedAccountScope = '';
    const deletionOwner = String(
      extractUserProfile(userData).id ??
        extractUserProfile(userData).user_id ??
        '',
    ).trim();
    try {
      const provider = socialProviderForSession(userData);
      if (!provider) throw new Error('ACCOUNT_REAUTH_PROVIDER_MISSING');
      const originalBoundary = await captureAccountSessionBoundary();
      const snapshot = peekSecureSession();
      const currentProfile = extractUserProfile(snapshot.session);
      const currentOwner = String(
        currentProfile.id ?? currentProfile.user_id ?? '',
      ).trim();
      const currentBearer = extractApiToken(snapshot.session);
      if (!deletionOwner || currentOwner !== deletionOwner || !currentBearer) {
        throw new Error('ACCOUNT_CHANGED_DURING_REQUEST');
      }
      const bearer = snapshot.rotationKey
        ? await refreshNativeSession(snapshot.rotationKey, currentBearer)
        : currentBearer;
      assertAccountSessionBoundary(originalBoundary);
      reauthenticatedSession = await signInWithSocialProvider(
        provider,
        undefined,
        {purpose: 'reauth', reauthenticationBearer: bearer},
      );
      reauthenticationToken = reauthenticatedSession.api_token?.trim() || '';
      assertAccountSessionBoundary(originalBoundary);
      const reauthToken = accountDeletionCredential(
        userData,
        reauthenticatedSession,
      );
      reauthenticationMatchesCurrentAccount = true;
      // The backend's one-device policy has already retired the old bearer at
      // this point. Commit the verified replacement before any concurrent
      // request can interpret the old token's 401 as a logout.
      await updateSecureSessionForOwner(
        deletionOwner,
        () => reauthenticatedSession,
      );
      dispatch(saveLoginData(reauthenticatedSession));
      reauthenticationCommitted = true;
      const deletionBoundary = await captureAccountSessionBoundary();
      const accountScope = deletionBoundary.scope;
      deletionRequested = true;
      const deletion = await dispatch(
        deleteAccount({reauthToken, scope: accountScope}),
      ).unwrap();
      accountDeleted = true;
      deletedSessionToken = reauthToken;
      deletedAccountScope = accountScope;
      reauthenticationToken = '';
      cancelLearningReminders();
      await setSmartRemindersEnabled(false, deletionBoundary).catch(
        () => undefined,
      );
      // The server deletion is final, but local logout still needs a durable
      // storage commit before this device can report that it has signed out.
      await clearAccountPushState(deletionBoundary).catch(
        () => undefined,
      );
      await completeLocalLogout(deletedSessionToken, accountScope);
      Alert.alert(
        deletion.cleanupPending ? 'تم إغلاق الحساب' : 'تم حذف الحساب',
        deletion.cleanupPending
          ? 'أغلقنا حسابك\nلا تحتاج إلى إجراء آخر'
          : 'حذفنا حسابك وبيانات ملفك',
      );
    } catch (error) {
      if (error instanceof Error && error.message === 'LOGIN_CANCELLED') return;
      if (
        reauthenticationToken &&
        reauthenticatedSession &&
        reauthenticationMatchesCurrentAccount &&
        !accountDeleted
      ) {
        // Reauthentication uses the existing device session policy, which can
        // replace the previous bearer before deletion is
        // attempted. If deletion then fails, keep that verified replacement as
        // the live session instead of revoking it and stranding the UI on a
        // locally cached token the server has already retired.
        try {
          if (!reauthenticationCommitted) {
            if (!deletionOwner) {
              throw new Error('ACCOUNT_REAUTH_IDENTITY_MISMATCH');
            }
            await updateSecureSessionForOwner(
              deletionOwner,
              () => reauthenticatedSession,
            );
            dispatch(saveLoginData(reauthenticatedSession));
          }
          reauthenticationToken = '';
        } catch {
          await revokeReauthenticationSession(reauthenticationToken).catch(
            () => undefined,
          );
          reauthenticationToken = '';
          const originalSessionDeleted = await deleteSecureSessionIfToken(
            token,
          ).catch(() => false);
          if (
            originalSessionDeleted &&
            !extractApiToken(peekSecureSession().session)
          ) {
            dispatch(LogOut());
            navigation.reset(rootResetState({name: 'Home'}));
          }
        }
      } else if (reauthenticationToken) {
        await revokeReauthenticationSession(reauthenticationToken).catch(
          () => undefined,
        );
        reauthenticationToken = '';
      }
      if (accountDeleted) {
        try {
          await completeLocalLogout(deletedSessionToken, deletedAccountScope);
          Alert.alert('تم حذف الحساب', 'حُذفت بيانات الحساب من ركن');
        } catch {
          Alert.alert(
            'تم حذف الحساب',
            'لم يكتمل تسجيل الخروج\nحاول تسجيل الخروج مرة أخرى',
          );
        }
      } else {
        const mismatch =
          socialAuthResponseCode(error) ===
            'SOCIAL_REAUTHENTICATION_IDENTITY_MISMATCH' ||
          (error instanceof Error &&
            error.message === 'ACCOUNT_REAUTH_IDENTITY_MISMATCH');
        let title = 'تعذّر حذف الحساب';
        let message = mismatch
          ? `اختر حساب ركن نفسه\nو${learnerCopy.retry}`
          : 'أكد هويتك من جديد\nأو استخدم صفحة الحذف';
        if (deletionRequested) {
          const failure =
            error && typeof error === 'object'
              ? (error as Partial<APIError>)
              : undefined;
          const status = failure?.code ?? 0;
          if (failure?.diagnostic_code === 'apple_revocation_unavailable') {
            message = failure.message ?? learnerCopy.retry;
          } else if (status <= 0 || status === 408 || status >= 500) {
            title = 'تعذّر تأكيد حذف الحساب';
            message = 'تحقق من اتصالك أو تابع من صفحة الحذف';
          }
        }
        Alert.alert(title, message, [
          {text: 'إلغاء', style: 'cancel'},
          {text: 'صفحة الحذف', onPress: openAccountDeletionPage},
        ]);
      }
    } finally {
      accountExitFlightRef.current = null;
      setDeletingAccount(false);
    }
  };

  const confirmDelete = () =>
    Alert.alert(
      'حذف الحساب',
      (() => {
        const paidCoins = Math.max(
          0,
          Number(extractUserProfile(userData)?.wallet_purchased_coins || 0),
        );
        const balanceWarning =
          paidCoins > 0
            ? `\n\nلديك ${toArabicDigits(
                paidCoins,
              )} من الرصيد المدفوع\nاستخدمه قبل حذف الحساب`
            : '';
        return `سيُحذف ملفك وتقدمك ومحفوظاتك\nوستفقد الكورسات والعملات${balanceWarning}`;
      })(),
      [
        {text: 'إلغاء', style: 'cancel'},
        {
          text: 'حذف الحساب',
          style: 'destructive',
          onPress: deleteCurrentAccount,
        },
      ],
    );

  return {
    confirmDelete,
    deletingAccount,
    logout,
    openAccountDeletionPage,
    openStoreRating,
    storeRatingAvailable,
  };
};
