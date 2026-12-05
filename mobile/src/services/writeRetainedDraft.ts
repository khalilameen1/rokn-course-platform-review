import AsyncStorage from '@react-native-async-storage/async-storage';
import {
  assertAccountSessionBoundary,
  type AccountSessionBoundary,
} from './accountStorage';
import {retainLearnerDraftFiles} from './learnerDraftFiles';

export async function writeRetainedDraft(
  key: string,
  owner: string,
  draft: unknown,
  previousFiles: {uri: string}[],
  nextFiles: {uri: string}[],
  boundary: AccountSessionBoundary,
): Promise<void> {
  // Cleanup may run between writes. Keep both versions until storage acknowledges the new one.
  assertAccountSessionBoundary(boundary);
  await retainLearnerDraftFiles(
    owner,
    [...previousFiles, ...nextFiles],
    boundary.scope,
  );
  assertAccountSessionBoundary(boundary);
  await AsyncStorage.setItem(key, JSON.stringify(draft));
  assertAccountSessionBoundary(boundary);
  await retainLearnerDraftFiles(owner, nextFiles, boundary.scope).catch(
    () => undefined,
  );
  assertAccountSessionBoundary(boundary);
}
