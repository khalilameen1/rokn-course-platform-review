import AsyncStorage from '@react-native-async-storage/async-storage';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  type AccountSessionBoundary,
} from './accountStorage';

const receiptPrefix = (scope: string) => `course-attachment-prompt-seen:v1:${scope}:`;

const seenKey = (courseId: string, moduleId: string, boundary: AccountSessionBoundary) =>
  `${receiptPrefix(boundary.scope)}${encodeURIComponent(courseId)}:${encodeURIComponent(moduleId)}`;

export const hasSeenAttachmentPrompt = async (
  courseId: string,
  moduleId: string,
  ownerBoundary?: AccountSessionBoundary,
) => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(boundary);
  const seen =
    (await AsyncStorage.getItem(
      seenKey(courseId, moduleId, boundary),
    )) === '1';
  assertAccountSessionBoundary(boundary);
  return seen;
};

export const markAttachmentPromptSeen = async (
  courseId: string,
  moduleId: string,
  ownerBoundary?: AccountSessionBoundary,
) => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(boundary);
  await AsyncStorage.setItem(seenKey(courseId, moduleId, boundary), '1');
  assertAccountSessionBoundary(boundary);
};

export const moveAttachmentPromptReceipts = async (
  guestScope: string,
  accountScope: string,
) => {
  const sourcePrefix = receiptPrefix(guestScope);
  const keys = (await AsyncStorage.getAllKeys()).filter(key =>
    key.startsWith(sourcePrefix),
  );
  for (const sourceKey of keys) {
    const suffix = sourceKey.slice(sourcePrefix.length);
    const targetKey = receiptPrefix(accountScope) + suffix;
    const sourceValue = await AsyncStorage.getItem(sourceKey);
    if (sourceValue !== null)
      await AsyncStorage.setItem(targetKey, sourceValue);
    await AsyncStorage.removeItem(sourceKey);
  }
};
