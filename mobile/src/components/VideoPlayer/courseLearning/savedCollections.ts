import chunkLessons from 'lodash/chunk';
import {
  addLessonToSavedFolder,
  createSavedFolder,
  deleteSavedResource,
  getSavedLessonFolders,
  getSavedLessonsState,
} from '../../../services/api/savedFolders';
import {
  type AccountSessionBoundary,
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
} from '../../../services/accountStorage';
import {hasSession} from '../../../services/roknApi';
import {errorCode, errorStatus} from '../../../utils/errorPayload';
import {secureRandomUuid} from '../../../utils/secureRandom';
import {settleWithin} from '../../../utils/settleWithin';
import {
  repairSavedMembershipCache,
  reconcileSavedMembershipCache,
} from './savedMembershipCache';
import {canonicalFolderName, limitSavedFolderName} from './savedFolderNames';
import {valueAsString} from './shared';
import {createSingleFlight} from '../../../utils/singleFlight';
import {ownerKey} from './savedCollectionConcurrency';
import {acceptRemoteCacheRepair} from './savedCollectionCacheRepair';
import {
  cacheCreatedSavedFolder,
  cacheDeletedSavedFolder,
  cachePickerFolders,
  invalidateFolderList,
  invalidateMembershipCounts,
  mapSavedFolder,
  normalizedFolderName,
  savedFolderRevision,
  validSavedFolderOption,
  type SavedFolderOption,
} from './savedFolderIndex';
import {ensureWatchLaterFolder, forgetWatchLaterHint} from './watchLaterFolder';

export {getSavedFolderOptions} from './savedFolderIndex';
export type {SavedFolderOption} from './savedFolderIndex';

const createFolderFlights = createSingleFlight<SavedFolderOption>();
const deleteFolderFlights = createSingleFlight<void>();
const saveMembershipFlights = createSingleFlight<boolean>();
const removeMembershipFlights = createSingleFlight<{stillSaved: boolean | null}>();
const watchLaterFlights = createSingleFlight<boolean>();

/** Resolves the server response, or null when the route was already gone. */
const deleteIdempotently = async (route: string) => {
  try {
    return await deleteSavedResource(route);
  } catch (error) {
    if (errorStatus(error) !== 404) throw error;
    return null;
  }
};

const saveMembershipOnServer = async (
  folderId: string,
  lessonId: string,
  boundary: AccountSessionBoundary,
) => {
  let response;
  try {
    response = await addLessonToSavedFolder(folderId, lessonId);
  } catch (error) {
    const status = errorStatus(error);
    if (status > 0 && status < 500 && status !== 408) throw error;
    assertAccountSessionBoundary(boundary);
    await invalidateMembershipCounts(boundary, folderId);
    assertAccountSessionBoundary(boundary);
    const membership = await getSavedLessonFolderMembership(lessonId);
    assertAccountSessionBoundary(boundary);
    if (membership.folderIds.includes(folderId)) return;
    throw error;
  }
  const payload = response?.data?.data;
  if (
    payload?.is_saved !== true ||
    valueAsString(payload?.folder_id) !== folderId ||
    valueAsString(payload?.lesson_id) !== lessonId
  ) {
    throw new Error('SAVED_MEMBERSHIP_CONTRACT_INVALID');
  }
};

export const createSavedFolderOption = async (
  rawName: string,
  boundary?: AccountSessionBoundary,
): Promise<SavedFolderOption> => {
  const name = limitSavedFolderName(canonicalFolderName(rawName));
  if (!name) throw new Error('FOLDER_NAME_REQUIRED');
  const accountBoundary = boundary ?? (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(accountBoundary);
  const flightKey = `${ownerKey(accountBoundary)}:${normalizedFolderName(
    name,
  )}`;
  return createFolderFlights(flightKey, async () => {
    const sessionAvailable = await hasSession();
    assertAccountSessionBoundary(accountBoundary);
    if (!sessionAvailable) {
      throw new Error('SAVED_COLLECTIONS_AUTH_REQUIRED');
    }
    const response = await createSavedFolder(name, secureRandomUuid());
    assertAccountSessionBoundary(accountBoundary);
    invalidateFolderList(accountBoundary);
    const payload = response?.data?.data;
    if (!validSavedFolderOption(payload)) {
      throw new Error('SAVED_FOLDER_CREATE_FAILED');
    }
    const created = mapSavedFolder(payload);
    await cacheCreatedSavedFolder(accountBoundary, created);
    return created;
  });
};

export const deleteSavedFolderOption = async (
  folderId: string,
  boundary?: AccountSessionBoundary,
) => {
  const normalizedFolderId = folderId.trim();
  if (!normalizedFolderId) throw new Error('INVALID_SAVED_FOLDER_ROUTE');
  const accountBoundary = boundary ?? (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(accountBoundary);
  return deleteFolderFlights(`${ownerKey(accountBoundary)}:${normalizedFolderId}`,
    async () => {
      const sessionAvailable = await hasSession();
      assertAccountSessionBoundary(accountBoundary);
      if (!sessionAvailable) {
        throw new Error('SAVED_COLLECTIONS_AUTH_REQUIRED');
      }
      if (!/^\d{1,18}$/.test(normalizedFolderId)) {
        throw new Error('INVALID_SAVED_FOLDER_ROUTE');
      }
      await deleteIdempotently(`saved-folders/${normalizedFolderId}`);
      assertAccountSessionBoundary(accountBoundary);
      invalidateFolderList(accountBoundary);

      // Independent repairs must all enter their own queues after the ACK;
      // stalled lesson storage must not leave the folder index/player untouched.
      const repair = () =>
        Promise.all([
          cacheDeletedSavedFolder(accountBoundary, normalizedFolderId),
          forgetWatchLaterHint(accountBoundary, normalizedFolderId),
          repairSavedMembershipCache(accountBoundary, {
            kind: 'delete-folder',
            folderId: normalizedFolderId,
          }),
        ]);
      await acceptRemoteCacheRepair(accountBoundary, repair);
    },
  );
};

export const saveLessonToFolder = async (
  lessonId: string,
  folder: SavedFolderOption,
) => {
  const normalizedLessonId = lessonId.trim();
  const normalizedFolderId = folder.id.trim();
  if (!normalizedLessonId || !normalizedFolderId) {
    throw new Error('INVALID_SAVED_LESSON_ROUTE');
  }
  const accountBoundary = await captureAccountSessionBoundary();
  return saveMembershipFlights(`${ownerKey(accountBoundary)}:${normalizedFolderId}:${normalizedLessonId}`,
    async () => {
      const sessionAvailable = await hasSession();
      assertAccountSessionBoundary(accountBoundary);
      if (!sessionAvailable) {
        throw new Error('SAVED_COLLECTIONS_AUTH_REQUIRED');
      }
      if (
        !/^\d{1,18}$/.test(normalizedFolderId) ||
        !/^\d{1,18}$/.test(normalizedLessonId)
      ) {
        throw new Error('INVALID_SAVED_LESSON_ROUTE');
      }
      // For real accounts the server is authoritative. Do not show a success
      // that disappears on another device or after the next refresh.
      await saveMembershipOnServer(normalizedFolderId, normalizedLessonId, accountBoundary);
      assertAccountSessionBoundary(accountBoundary);
      await invalidateMembershipCounts(accountBoundary, normalizedFolderId);
      await acceptRemoteCacheRepair(accountBoundary, () =>
        repairSavedMembershipCache(accountBoundary, {
          kind: 'save',
          folderId: normalizedFolderId,
          lessonId: normalizedLessonId,
        }),
      );
      return true;
    },
  );
};

export const toggleWatchLater = async (
  lessonId: string,
  currentlySaved: boolean,
) => {
  const normalizedLessonId = lessonId.trim();
  if (!normalizedLessonId) throw new Error('INVALID_SAVED_LESSON_ROUTE');
  const accountBoundary = await captureAccountSessionBoundary();
  const nextSaved = !currentlySaved;
  return watchLaterFlights(`${ownerKey(accountBoundary)}:${normalizedLessonId}`,
    async () => {
      const sessionAvailable = await hasSession();
      assertAccountSessionBoundary(accountBoundary);
      if (!sessionAvailable) {
        throw new Error('SAVED_COLLECTIONS_AUTH_REQUIRED');
      }
      if (!/^\d{1,18}$/.test(normalizedLessonId)) {
        throw new Error('INVALID_SAVED_LESSON_ROUTE');
      }
      let targetFolderId: string | null = null;

      if (!nextSaved) {
        await deleteIdempotently(`saved-lessons/${normalizedLessonId}`);
      } else {
        let folderId = await ensureWatchLaterFolder(accountBoundary);
        if (!folderId) throw new Error('WATCH_LATER_FOLDER_UNAVAILABLE');
        try {
          await saveMembershipOnServer(folderId, normalizedLessonId, accountBoundary);
        } catch (error) {
          const reason = errorCode(error);
          if (
            errorStatus(error) !== 404 ||
            !['folder_unavailable', 'not_found', ''].includes(reason)
          ) {
            throw error;
          }
          assertAccountSessionBoundary(accountBoundary);
          await settleWithin(
            forgetWatchLaterHint(accountBoundary, folderId),
            undefined,
          );
          assertAccountSessionBoundary(accountBoundary);
          const currentFolderId = await ensureWatchLaterFolder(
            accountBoundary,
            true,
          );
          if (!currentFolderId) throw new Error('WATCH_LATER_FOLDER_UNAVAILABLE');
          // Older responses used a generic 404. Retry only if the server
          // confirms that the default folder has actually changed.
          if (currentFolderId === folderId) throw error;
          folderId = currentFolderId;
          await saveMembershipOnServer(folderId, normalizedLessonId, accountBoundary);
        }
        targetFolderId = folderId;
      }
      assertAccountSessionBoundary(accountBoundary);
      if (nextSaved && !targetFolderId) {
        throw new Error('WATCH_LATER_FOLDER_UNAVAILABLE');
      }
      await invalidateMembershipCounts(accountBoundary, targetFolderId);

      await acceptRemoteCacheRepair(accountBoundary, () =>
        repairSavedMembershipCache(
          accountBoundary,
          nextSaved && targetFolderId
            ? {
                kind: 'save',
                folderId: targetFolderId,
                lessonId: normalizedLessonId,
              }
            : {kind: 'remove-everywhere', lessonId: normalizedLessonId},
        ),
      );

      return nextSaved;
    },
  );
};

/**
 * Reconciles bookmark icons with the server in one bounded request per feed.
 * This removes stale device-local state after a save or delete on another device.
 */
export const reconcileServerSavedLessons = async (
  rawLessonIds: string[],
): Promise<string[]> => {
  const accountBoundary = await captureAccountSessionBoundary();
  const sessionAvailable = await hasSession();
  assertAccountSessionBoundary(accountBoundary);
  if (!sessionAvailable) {
    return [];
  }
  const lessonIds = Array.from(
    new Set(rawLessonIds.filter(id => /^\d+$/.test(id))),
  );
  if (!lessonIds.length) return [];

  const overtaken = new Error('SAVED_LESSON_STATE_CHANGED_DURING_READ');
  const reconcileSnapshot = async (mayRetry: boolean): Promise<string[]> => {
    // Membership and folder ACKs already invalidate this owner's folder index.
    // The same boundary owns its saved-state snapshot; no second ledger is needed.
    const revision = savedFolderRevision(accountBoundary);
    const assertCurrent = () => {
      assertAccountSessionBoundary(accountBoundary);
      if (savedFolderRevision(accountBoundary) !== revision) throw overtaken;
    };
    try {
      const saved = new Set<string>();
      for (const chunk of chunkLessons(lessonIds, 200)) {
        const response = await getSavedLessonsState(chunk);
        assertCurrent();
        const ids = response?.data?.data?.saved_lesson_ids;
        if (!Array.isArray(ids)) {
          throw new Error('SAVED_LESSON_STATE_CONTRACT_INVALID');
        }
        const requested = new Set(chunk);
        ids.forEach(id => {
          const value = valueAsString(id);
          if (!/^\d{1,18}$/.test(value) || !requested.has(value)) {
            throw new Error('SAVED_LESSON_STATE_CONTRACT_INVALID');
          }
          saved.add(value);
        });
      }

      assertCurrent();
      await reconcileSavedMembershipCache(
        accountBoundary,
        new Set(lessonIds),
        saved,
        assertCurrent,
      );
      assertCurrent();
      return Array.from(saved);
    } catch (error) {
      assertAccountSessionBoundary(accountBoundary);
      if (error === overtaken && mayRetry) return reconcileSnapshot(false);
      throw error;
    }
  };
  return reconcileSnapshot(true);
};

export type SavedLessonFolderMembership = {
  folders: SavedFolderOption[];
  /** Lists of this account that hold the lesson (or one of its revisions). */
  folderIds: string[];
  isSaved: boolean;
};

/**
 * Which of the learner's lists hold one lesson. Read fresh each time the save
 * sheet opens: the membership changes on other devices and is never cached.
 */
export const getSavedLessonFolderMembership = async (
  lessonId: string,
): Promise<SavedLessonFolderMembership> => {
  const normalizedLessonId = lessonId.trim();
  if (!/^\d{1,18}$/.test(normalizedLessonId)) {
    throw new Error('INVALID_SAVED_LESSON_ROUTE');
  }
  const accountBoundary = await captureAccountSessionBoundary();
  const sessionAvailable = await hasSession();
  assertAccountSessionBoundary(accountBoundary);
  if (!sessionAvailable) {
    throw new Error('SAVED_COLLECTIONS_AUTH_REQUIRED');
  }
  const revision = savedFolderRevision(accountBoundary);
  const response = await getSavedLessonFolders(normalizedLessonId);
  assertAccountSessionBoundary(accountBoundary);
  const payload = response?.data?.data;
  const folders: unknown = payload?.folders;
  if (
    typeof payload?.is_saved !== 'boolean' ||
    !Array.isArray(folders) ||
    folders.some(
      folder =>
        !validSavedFolderOption(folder) ||
        typeof (folder as {contains_lesson?: unknown}).contains_lesson !==
          'boolean',
    )
  ) {
    throw new Error('SAVED_LESSON_FOLDERS_CONTRACT_INVALID');
  }
  const options = folders.map(mapSavedFolder);
  if (revision !== savedFolderRevision(accountBoundary)) {
    throw new Error('SAVED_LESSON_STATE_CHANGED_DURING_READ');
  }
  await cachePickerFolders(accountBoundary, revision, options);
  assertAccountSessionBoundary(accountBoundary);
  if (revision !== savedFolderRevision(accountBoundary)) {
    throw new Error('SAVED_LESSON_STATE_CHANGED_DURING_READ');
  }
  return {
    folders: options,
    folderIds: (folders as {id: unknown; contains_lesson: boolean}[])
      .filter(folder => folder.contains_lesson)
      .map(folder => valueAsString(folder.id)),
    isSaved: payload.is_saved,
  };
};

/**
 * Removes the lesson from one list only. stillSaved is the server's answer to
 * whether another list keeps it; null when the server did not say (an older
 * server, or the list was already gone).
 */
export const removeLessonFromSavedFolder = async (
  lessonId: string,
  folderId: string,
  boundary?: AccountSessionBoundary,
): Promise<{stillSaved: boolean | null}> => {
  const normalizedLessonId = lessonId.trim();
  const normalizedFolderId = folderId.trim();
  if (!normalizedLessonId || !normalizedFolderId) {
    throw new Error('INVALID_SAVED_LESSON_ROUTE');
  }
  const accountBoundary = boundary ?? (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(accountBoundary);
  return removeMembershipFlights(`${ownerKey(accountBoundary)}:${normalizedFolderId}:${normalizedLessonId}`,
    async () => {
      const sessionAvailable = await hasSession();
      assertAccountSessionBoundary(accountBoundary);
      if (!sessionAvailable) {
        throw new Error('SAVED_COLLECTIONS_AUTH_REQUIRED');
      }
      if (
        !/^\d{1,18}$/.test(normalizedFolderId) ||
        !/^\d{1,18}$/.test(normalizedLessonId)
      ) {
        throw new Error('INVALID_SAVED_LESSON_ROUTE');
      }
      // The server commits first. A failed delete must not disappear locally and
      // then reappear on the next refresh or another device.
      const response = await deleteIdempotently(
        `saved-folders/${normalizedFolderId}/lessons/${normalizedLessonId}`,
      );
      assertAccountSessionBoundary(accountBoundary);
      const reported: unknown = response?.data?.data?.still_saved;
      const stillSaved = typeof reported === 'boolean' ? reported : null;
      await invalidateMembershipCounts(accountBoundary, normalizedFolderId);
      await acceptRemoteCacheRepair(accountBoundary, () =>
        repairSavedMembershipCache(accountBoundary, {
          kind: 'remove',
          folderId: normalizedFolderId,
          lessonId: normalizedLessonId,
          stillSaved,
        }),
      );
      return {stillSaved};
    },
  );
};
