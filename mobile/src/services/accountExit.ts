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

export const expireAccountSession = async (
  rejectedToken: string,
  rejection: unknown,
): Promise<void> => {
  const [{getLoginReturnToSnapshot, navigate, openRoknDestination}, {store}] =
    await Promise.all([
      import('../navigation/rootNavigation'),
      import('../store/store'),
    ]);
  const expiredToken = extractApiToken(peekSecureSession().session);
  // Several requests can fail together. Handle this bearer once so the
  // learner gets one Login screen instead of a stack of duplicates. A late
  // 401 from a request sent before reauthentication must never erase the
  // newer session that is already durable on the device.
  if (
    expiredToken &&
    rejectedToken === expiredToken &&
    handledExpiredToken !== expiredToken
  ) {
    handledExpiredToken = expiredToken;
    const deletion = await captureAccountSessionBoundary()
      .then(async boundary => {
        const {recoverPendingAccountDeletion} = await import(
          './accountDeletion'
        );
        const state = await recoverPendingAccountDeletion(
          expiredToken,
          boundary.scope,
        );
        return {boundary, state};
      })
      .catch(() => null);
    if (
      deletion?.state === 'unavailable' ||
      extractApiToken(peekSecureSession().session) !== expiredToken
    ) {
      // Keep the old bearer until this receipt is readable on a later request.
      if (handledExpiredToken === expiredToken) handledExpiredToken = null;
      return Promise.reject(rejection);
    }
    const deleted = deletion?.state === 'confirmed' ? deletion.boundary : null;
    const returnTo = deleted ? undefined : getLoginReturnToSnapshot();
    // Persist before deleting the session. If Android kills the process
    // while Login or the provider browser is opening, cold start restores
    // the same course/lesson instead of silently dropping the learner home.
    if (returnTo) {
      await savePendingLoginReturnTo(returnTo).catch(
        reportBackgroundWriteFailure('auth_expiry_return_route'),
      );
    }
    // Retire this device's timers, but keep the learner's stored reminder
    // opt-in. An expired bearer is not an opt-out; push registration
    // re-registers from that preference on the next sign-in.
    cancelLearningReminders();
    await invalidateLocalPushDeviceRegistration().catch(
      reportBackgroundWriteFailure('auth_expiry_push_registration'),
    );
    await import('./courseLearningApi')
      .then(module => module.quiesceLearningRuntime())
      .catch(() => undefined);
    await Promise.all([
      import('../components/VideoPlayer/courseChat/persistence')
        .then(module => module.quiesceCourseChatPersistence())
        .catch(() => undefined),
      import('../components/VideoPlayer/attachmentActions')
        .then(module => module.quiescePrivateAttachmentDownloads())
        .catch(() => undefined),
    ]);
    // Reauthentication can complete while the old 401 cleanup is awaiting
    // native storage or runtime quiescence (for example a late provider
    // callback/deep link). Never let that old response erase the newer
    // durable session or navigate its owner back to Login.
    let invalidated = false;
    try {
      if (deleted) {
        assertAccountSessionBoundary(deleted);
        const {clearCurrentAccountLearningFiles} = await import(
          './courseLearningApi'
        );
        await clearCurrentAccountLearningFiles(deleted.scope);
        assertAccountSessionBoundary(deleted);
        const {clearTransientChatCache} = await import('../utils/fileCache');
        await clearTransientChatCache({accountBoundary: true});
        assertAccountSessionBoundary(deleted);
        await clearPendingLoginReturnTo();
        assertAccountSessionBoundary(deleted);
        // Remove the receipt marker with the account's last stored data
        // while the bearer is still available for crash recovery.
        await clearAccountScopedStorage(deleted.scope);
      }
      invalidated = await deleteSecureSessionIfToken(expiredToken);
    } catch (storageError) {
      if (handledExpiredToken === expiredToken) handledExpiredToken = null;
      throw storageError;
    }
    if (!invalidated) {
      if (handledExpiredToken === expiredToken) handledExpiredToken = null;
      return Promise.reject(rejection);
    }
    // Ordinary expiry keeps the owner's scoped progress and drafts. A
    // confirmed deletion has already erased that scope before dropping its
    // durable bearer.
    await rotateGuestStorageScope().catch(
      reportBackgroundWriteFailure('auth_expiry_storage_scope'),
    );
    // All awaited cleanup belongs to the expired bearer. If a provider
    // callback committed another session meanwhile, its synchronous Redux
    // state and navigation now own the app.
    if (extractApiToken(peekSecureSession().session)) {
      return Promise.reject(rejection);
    }
    handledExpiredToken = null;
    store.dispatch(LogOut());
    if (deleted) {
      openRoknDestination({name: 'Home'});
    } else {
      navigate('Login', returnTo ? {returnTo} : undefined);
    }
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
