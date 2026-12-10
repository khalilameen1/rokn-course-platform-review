import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  clearAccountScopedStorage,
  extractApiToken,
  rotateGuestStorageScope,
} from './accountStorage';
import {deleteSecureSessionIfToken, peekSecureSession} from './secureSession';
import {
  clearPendingLoginReturnTo,
  savePendingLoginReturnTo,
} from '../navigation/authReturn';
import {rootResetState} from '../navigation/rootRoutes';
import {cancelLearningReminders} from './smartReminders';
import {invalidateLocalPushDeviceRegistration} from './pushDeviceState';
import {reportBackgroundWriteFailure} from './backgroundFailure';
import type {AppDispatch} from '../store/store';
import {LogOut} from '../store/reducers/auth';
import type {SettingsNavigation} from '../screens/settings/types';

let handledExpiredToken: string | null = null;

export const expireAccountSession = async (rejectedToken: string): Promise<void> => {
  const [{getLoginReturnToSnapshot, navigate, openRoknDestination}, {store}] =
    await Promise.all([
      import('../navigation/rootNavigation'),
      import('../store/store'),
    ]);
  const ownsExpiry = () =>
    extractApiToken(peekSecureSession().session) === rejectedToken;
  // One cleanup per rejected bearer. A login or token renewal can supersede
  // it while storage or a runtime import is pending.
  if (!ownsExpiry() || handledExpiredToken === rejectedToken) return;
  handledExpiredToken = rejectedToken;

  try {
    const boundary = await captureAccountSessionBoundary().catch(() => null);
    const deletion = boundary
      ? await import('./accountDeletion')
          .then(module =>
            module.recoverPendingAccountDeletion(rejectedToken, boundary.scope),
          )
          .catch(() => null)
      : null;
    if (deletion === 'unavailable' || !ownsExpiry()) return;

    const deleted = deletion === 'confirmed' ? boundary : null;
    const returnTo = deleted ? undefined : getLoginReturnToSnapshot();
    if (returnTo) {
      // The shared login receipt owns the storage write and conditional
      // retirement if another session commits while the route is being saved.
      await savePendingLoginReturnTo(returnTo, 'login', ownsExpiry).catch(
        reportBackgroundWriteFailure('auth_expiry_return_route'),
      );
    }
    if (!ownsExpiry()) return;

    // Expiry retires the device timers but keeps the owner's reminder opt-in.
    cancelLearningReminders();
    if (boundary) {
      await invalidateLocalPushDeviceRegistration(boundary).catch(
        reportBackgroundWriteFailure('auth_expiry_push_registration'),
      );
    }
    if (!ownsExpiry()) return;

    await import('./courseLearningApi')
      .then(module => {
        if (ownsExpiry()) module.quiesceLearningRuntime();
      })
      .catch(() => undefined);
    await Promise.all([
      import('../components/VideoPlayer/courseChat/persistence')
        .then(module => {
          if (ownsExpiry()) return module.quiesceCourseChatPersistence();
        })
        .catch(() => undefined),
      import('../components/VideoPlayer/attachmentActions')
        .then(module => {
          if (ownsExpiry()) return module.quiescePrivateAttachmentDownloads();
        })
        .catch(() => undefined),
    ]);
    if (!ownsExpiry()) return;

    if (deleted) {
      const {clearCurrentAccountLearningFiles} = await import(
        './courseLearningApi'
      );
      assertAccountSessionBoundary(deleted);
      await clearCurrentAccountLearningFiles(deleted.scope);
      const {clearTransientChatCache} = await import('../utils/fileCache');
      assertAccountSessionBoundary(deleted);
      await clearTransientChatCache({accountBoundary: true});
      assertAccountSessionBoundary(deleted);
      await clearPendingLoginReturnTo();
      assertAccountSessionBoundary(deleted);
      // Remove the receipt marker with the account's last stored data
      // while the bearer is still available for crash recovery.
      await clearAccountScopedStorage(deleted.scope);
    }
    if (!(await deleteSecureSessionIfToken(rejectedToken))) return;

    // Ordinary expiry keeps the owner's scoped progress and drafts. A
    // confirmed deletion has already erased that scope.
    await rotateGuestStorageScope().catch(
      reportBackgroundWriteFailure('auth_expiry_storage_scope'),
    );
    if (extractApiToken(peekSecureSession().session)) return;

    store.dispatch(LogOut());
    if (deleted) {
      openRoknDestination({name: 'Home'});
    } else {
      navigate('Login', returnTo ? {returnTo} : undefined);
    }
  } finally {
    if (handledExpiredToken === rejectedToken) handledExpiredToken = null;
  }
};

export const completeAccountLogout = async (
  dispatch: AppDispatch,
  navigation: SettingsNavigation,
  sessionToken: string,
  accountScope: string,
  preserveFinancialRecovery = false,
  rotationKey?: string,
) => {
  // False is an ownership change, while failed durable deletion rejects and
  // leaves the same account available for an explicit logout retry.
  if (!(await deleteSecureSessionIfToken(sessionToken, rotationKey)))
    return false;
  const deletedEpoch = peekSecureSession().epoch;
  const stillLoggedOut = () => {
    const current = peekSecureSession();
    return current.epoch === deletedEpoch && !extractApiToken(current.session);
  };
  if (!stillLoggedOut()) return false;
  await import('./courseLearningApi')
    .then(module => module.clearCurrentAccountLearningFiles(accountScope))
    .catch(() => undefined);
  if (!stillLoggedOut()) return false;
  await import('../utils/fileCache')
    .then(module => module.clearTransientChatCache({accountBoundary: true}))
    .catch(() => undefined);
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

export const discardFailedReauthentication = async (
  dispatch: AppDispatch,
  navigation: SettingsNavigation,
  token: string,
): Promise<void> => {
  const deleted = await deleteSecureSessionIfToken(token).catch(() => false);
  if (deleted && !extractApiToken(peekSecureSession().session)) {
    dispatch(LogOut());
    navigation.reset(rootResetState({name: 'Home'}));
  }
};
