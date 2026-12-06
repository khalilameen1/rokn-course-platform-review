import {writeRetainedDraft} from './writeRetainedDraft';
import AsyncStorage from '@react-native-async-storage/async-storage';
import {coachAttachmentByteLimit} from '../config/coachAttachments';
import {learnerDraftStorage} from './learnerDraftStorage';

import type {ChatAttachmentDraft} from '../components/VideoPlayer/types';
import {
  accountScopedStorageKey,
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  type AccountSessionBoundary,
} from './accountStorage';
import {
  cacheLearnerDraftFile,
  learnerDraftFileIsReadable,
  removeLearnerDraftFile,
  retainLearnerDraftFiles,
} from './learnerDraftFiles';
import {createKeyedAsyncQueue} from '../utils/keyedAsyncQueue';

export type ProjectFeedbackDraft = {
  text: string;
  attachments: ChatAttachmentDraft[];
  requestId?: string;
  fingerprint?: string;
  updatedAt: number;
};

const STORAGE_KEY = learnerDraftStorage.projectFeedback.namespace;
const MAX_AGE_MS = 14 * 24 * 60 * 60 * 1000;

const withDraftLock = createKeyedAsyncQueue();

const safeThreadId = (threadId: string) =>
  String(threadId).replace(/[^a-z0-9_-]/gi, '');

const storageKeyFor = async (
  threadId: string,
  boundary?: AccountSessionBoundary,
) =>
  `${await accountScopedStorageKey(STORAGE_KEY, boundary)}:${safeThreadId(
    threadId,
  )}`;

const referenceOwner = (threadId: string) =>
  `project-feedback:${safeThreadId(threadId)}`;

export const cacheProjectFeedbackFile = async (
  file: ChatAttachmentDraft,
  boundary?: AccountSessionBoundary,
  maximumBytes?: number,
): Promise<ChatAttachmentDraft> => {
  if (file.serverId || !file.uri) return file;
  const cached = await cacheLearnerDraftFile(
    'project',
    {
      uri: file.uri,
      fileName: file.name,
      type: file.type,
      size: file.size,
    },
    coachAttachmentByteLimit(maximumBytes),
    boundary,
  );
  return {
    ...file,
    uri: cached.uri,
    name: cached.fileName || file.name,
    type: cached.type || file.type,
    size: cached.size,
  };
};

export const loadProjectFeedbackDraft = async (
  threadId: string,
  ownerBoundary?: AccountSessionBoundary,
): Promise<ProjectFeedbackDraft | null> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  const key = await storageKeyFor(threadId, boundary);
  return withDraftLock(key, async () => {
    assertAccountSessionBoundary(boundary);
    const raw = await AsyncStorage.getItem(key);
    assertAccountSessionBoundary(boundary);
    if (!raw) {
      await retainLearnerDraftFiles(
        referenceOwner(threadId),
        [],
        boundary.scope,
      );
      assertAccountSessionBoundary(boundary);
      return null;
    }

    let draft: Partial<ProjectFeedbackDraft> | null = null;
    try {
      draft = JSON.parse(raw) as Partial<ProjectFeedbackDraft>;
    } catch {}
    const storedFiles = Array.isArray(draft?.attachments)
      ? draft.attachments
      : [];
    if (
      !draft ||
      typeof draft.text !== 'string' ||
      !Array.isArray(draft.attachments) ||
      !Number.isFinite(draft.updatedAt) ||
      Date.now() - Number(draft.updatedAt) > MAX_AGE_MS
    ) {
      await AsyncStorage.removeItem(key);
      assertAccountSessionBoundary(boundary);
      await retainLearnerDraftFiles(
        referenceOwner(threadId),
        [],
        boundary.scope,
      );
      assertAccountSessionBoundary(boundary);
      await Promise.all(
        storedFiles.map(file =>
          removeLearnerDraftFile(file).catch(() => undefined),
        ),
      );
      assertAccountSessionBoundary(boundary);
      return null;
    }
    const attachments: ChatAttachmentDraft[] = [];
    for (const file of storedFiles) {
      if (file?.serverId || (await learnerDraftFileIsReadable(file))) {
        attachments.push(file);
      }
    }
    assertAccountSessionBoundary(boundary);
    const repaired = {...draft, attachments} as ProjectFeedbackDraft;
    if (attachments.length !== storedFiles.length) {
      await AsyncStorage.setItem(key, JSON.stringify(repaired));
      assertAccountSessionBoundary(boundary);
    }
    await retainLearnerDraftFiles(
      referenceOwner(threadId),
      attachments,
      boundary.scope,
    );
    assertAccountSessionBoundary(boundary);
    await Promise.all(
      storedFiles
        .filter(file => !attachments.includes(file))
        .map(removeLearnerDraftFile),
    );
    assertAccountSessionBoundary(boundary);
    return repaired;
  });
};

export const saveProjectFeedbackDraft = async (
  threadId: string,
  draft: ProjectFeedbackDraft,
  boundary?: AccountSessionBoundary,
): Promise<void> => {
  const ownerBoundary = boundary || (await captureAccountSessionBoundary());
  const key = await storageKeyFor(threadId, ownerBoundary);
  await withDraftLock(key, async () => {
    assertAccountSessionBoundary(ownerBoundary);
    if (!draft.text.trim() && draft.attachments.length === 0) {
      await AsyncStorage.removeItem(key);
      await retainLearnerDraftFiles(
        referenceOwner(threadId),
        [],
        ownerBoundary.scope,
      );
      return;
    }
    const previous = await AsyncStorage.getItem(key);
    let files: ChatAttachmentDraft[] = [];
    if (previous) {
      try {
        const stored = JSON.parse(previous);
        if (Array.isArray(stored?.attachments)) files = stored.attachments;
      } catch {}
    }
    await writeRetainedDraft(
      key,
      referenceOwner(threadId),
      draft,
      files,
      draft.attachments,
      ownerBoundary,
    );
  });
};

export const clearProjectFeedbackDraft = async (
  threadId: string,
  files: ChatAttachmentDraft[] = [],
  boundary?: AccountSessionBoundary,
): Promise<void> => {
  const ownerBoundary = boundary || (await captureAccountSessionBoundary());
  const key = await storageKeyFor(threadId, ownerBoundary);
  await withDraftLock(key, async () => {
    assertAccountSessionBoundary(ownerBoundary);
    const raw = await AsyncStorage.getItem(key);
    let storedFiles: ChatAttachmentDraft[] = [];
    if (raw) {
      try {
        storedFiles =
          (JSON.parse(raw) as ProjectFeedbackDraft).attachments || [];
      } catch {}
    }
    await AsyncStorage.removeItem(key);
    await retainLearnerDraftFiles(
      referenceOwner(threadId),
      [],
      ownerBoundary.scope,
    );
    await Promise.all(
      [...storedFiles, ...files]
        .filter(file => !file.serverId || Boolean(file.uri))
        .map(file => removeLearnerDraftFile(file).catch(() => undefined)),
    );
  });
};
