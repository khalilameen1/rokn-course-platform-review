import {
  assertAccountSessionBoundary,
  type AccountSessionBoundary,
} from './accountStorage';
import {registerPushDeviceIfEligible} from './pushDeviceRegistration';
import {enableSmartReminders} from './smartReminders';

type Confirmation = {
  boundary: AccountSessionBoundary;
  assertPreparation: () => void;
  assertCurrentPreference?: () => void;
  persistAndNeedsPush: () => Promise<boolean>;
  rollBack: () => Promise<void>;
};

export async function confirmLearningReminders({
  boundary,
  assertPreparation,
  assertCurrentPreference,
  persistAndNeedsPush,
  rollBack,
}: Confirmation): Promise<boolean> {
  const granted = await enableSmartReminders(boundary, assertPreparation);
  assertAccountSessionBoundary(boundary);
  assertCurrentPreference?.();
  if (!granted) return false;

  const needsPush = await persistAndNeedsPush();
  assertAccountSessionBoundary(boundary);
  assertCurrentPreference?.();
  if (!needsPush) return true;
  const registered = await registerPushDeviceIfEligible({
    requestPermission: false,
    ownerBoundary: boundary,
  }).catch(() => false);
  assertAccountSessionBoundary(boundary);
  assertCurrentPreference?.();
  if (!registered) {
    await rollBack();
    assertAccountSessionBoundary(boundary);
    throw new Error('PUSH_DEVICE_REGISTRATION_FAILED');
  }
  return true;
}
