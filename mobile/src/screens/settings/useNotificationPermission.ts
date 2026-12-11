import {isAccountChangedDuringRequest} from '../../services/accountSessionErrors';
import {confirmLearningReminders} from '../../services/confirmLearningReminders';
import {useState} from 'react';
import {Alert} from 'react-native';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  type AccountSessionBoundary,
} from '../../services/accountStorage';
import {
  cancelLearningReminders,
  REMINDER_ENABLED_KEY,
} from '../../services/smartReminders';
import {unregisterPushDevice} from '../../services/pushDeviceRegistration';
import {learnerCopy} from '../../constants/learnerCopy';

type Options = {
  hasAuthenticatedAccount: boolean;
  confirmationOwnerRef: React.RefObject<object | null>;
  preferenceRevisionRef: React.RefObject<Record<string, number>>;
  markPreferenceMutation: (key: string) => number;
  updatePreference: (
    key: string,
    enabled: boolean,
    failureOwner: 'alert' | 'primer',
    boundary: AccountSessionBoundary,
    revision?: number,
  ) => Promise<boolean>;
};

export function useNotificationPermission({
  hasAuthenticatedAccount,
  confirmationOwnerRef,
  preferenceRevisionRef,
  markPreferenceMutation,
  updatePreference,
}: Options) {
  const [notificationPrimer, setNotificationPrimer] = useState(false);
  const updateNotifications = async (value: boolean) => {
    if (value) {
      setNotificationPrimer(true);
    } else {
      const noticeOwner = confirmationOwnerRef.current;
      const revision = markPreferenceMutation(REMINDER_ENABLED_KEY);
      try {
        const boundary = await captureAccountSessionBoundary();
        assertAccountSessionBoundary(boundary);
        const saving = updatePreference(
          REMINDER_ENABLED_KEY,
          false,
          'alert',
          boundary,
          revision,
        );
        const saved = await saving;
        assertAccountSessionBoundary(boundary);
        if (!saved) return;
        if (preferenceRevisionRef.current[REMINDER_ENABLED_KEY] !== revision)
          return;
        cancelLearningReminders();
        await unregisterPushDevice(boundary).catch(() => undefined);
      } catch (error) {
        if (
          isAccountChangedDuringRequest(error) ||
          (error instanceof Error &&
            error.message === 'NOTIFICATION_PREFERENCE_SUPERSEDED')
        )
          return;
        if (
          noticeOwner &&
          confirmationOwnerRef.current === noticeOwner &&
          preferenceRevisionRef.current[REMINDER_ENABLED_KEY] === revision
        ) {
          Alert.alert(
            learnerCopy.notSaved,
            `تعذّر إكمال التغيير الآن\n${learnerCopy.retry}`,
          );
        }
      }
    }
  };

  const confirmNotifications = async () => {
    const owner = confirmationOwnerRef.current;
    if (!owner) throw new Error('NOTIFICATION_PRESENTATION_RETIRED');
    const revision = markPreferenceMutation(REMINDER_ENABLED_KEY);
    const boundary = await captureAccountSessionBoundary();
    const assertPreparation = () => {
      assertAccountSessionBoundary(boundary);
      if (confirmationOwnerRef.current !== owner)
        throw new Error('NOTIFICATION_PRESENTATION_RETIRED');
      if (preferenceRevisionRef.current[REMINDER_ENABLED_KEY] !== revision)
        throw new Error('NOTIFICATION_PREFERENCE_SUPERSEDED');
    };
    assertPreparation();
    return confirmLearningReminders({
      boundary,
      assertPreparation,
      assertCurrentPreference: () => {
        if (preferenceRevisionRef.current[REMINDER_ENABLED_KEY] !== revision)
          throw new Error('NOTIFICATION_PREFERENCE_SUPERSEDED');
      },
      persistAndNeedsPush: async () => {
        await updatePreference(
          REMINDER_ENABLED_KEY,
          true,
          'primer',
          boundary,
          revision,
        );
        return hasAuthenticatedAccount;
      },
      rollBack: async () => {
        await updatePreference(
          REMINDER_ENABLED_KEY,
          false,
          'primer',
          boundary,
        ).catch(() => undefined);
      },
    });
  };

  return {
    notificationPrimer,
    setNotificationPrimer,
    updateNotifications,
    confirmNotifications,
  };
}
