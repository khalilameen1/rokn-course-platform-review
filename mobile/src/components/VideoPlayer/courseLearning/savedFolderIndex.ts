import {createKeyedAsyncQueue} from '../../../utils/keyedAsyncQueue';
import {listSavedFolders} from '../../../services/api/savedFolders';
import {
  readSavedFolderIndex,
  writeSavedFolderIndex,
} from '../../../services/savedFolderStorage';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  type AccountSessionBoundary,
} from '../../../services/accountStorage';
import {hasSession} from '../../../services/roknApi';
import {queryClient} from '../../../services/query/queryClient';
import {accountQueryKeys} from '../../../services/query/queryKeys';
import {settleWithin} from '../../../utils/settleWithin';
import {createSingleFlight} from '../../../utils/singleFlight';
import {ownerKey} from './savedCollectionConcurrency';
import {acceptRemoteCacheRepair} from './savedCollectionCacheRepair';
import {valueAsString} from './shared';

type SavedFolderDto = {
  id?: unknown;
  name?: unknown;
  image?: unknown;
  lessons_count?: unknown;
};

const folderListFlights = createSingleFlight<SavedFolderOption[]>();
const folderListRevisions = new Map<string, number>();
const folderCacheWrites = createKeyedAsyncQueue();

export const invalidateFolderList = (boundary: AccountSessionBoundary) => {
  const key = ownerKey(boundary);
  folderListRevisions.set(key, (folderListRevisions.get(key) ?? 0) + 1);
  // A post-mutation refresh must not join a pre-mutation network snapshot.
  folderListFlights.cache.delete(key);
  folderListFlights.cache.delete(`${key}:fresh`);
  // Every confirmed folder or membership change passes here: ركني's saved
  // lists read again instead of keeping pre-mutation names and counts.
  void queryClient.invalidateQueries({
    queryKey: accountQueryKeys(boundary.scope).savedFolders(),
  });
};

export const savedFolderRevision = (boundary: AccountSessionBoundary) =>
  folderListRevisions.get(ownerKey(boundary)) ?? 0;

const isSavedCollectionContractError = (error: unknown) =>
  error instanceof Error &&
  [
    'INVALID_SAVED_FOLDERS_RESPONSE',
    'SAVED_FOLDER_CREATE_FAILED',
    'WATCH_LATER_FOLDER_CONTRACT_INVALID',
    'SAVED_MEMBERSHIP_CONTRACT_INVALID',
  ].includes(error.message);

export type SavedFolderOption = {
  id: string;
  name: string;
  imageUrl?: string;
  lessonsCount?: number;
};

import {withCreatedFolder} from './savedFolderNames';

export {normalizedFolderName} from './savedFolderNames';

export const mapSavedFolder = (folder: SavedFolderDto): SavedFolderOption => ({
  id: valueAsString(folder.id),
  name: valueAsString(folder.name).trim(),
  imageUrl: folder.image ? valueAsString(folder.image) : undefined,
  lessonsCount: Number.isFinite(Number(folder.lessons_count))
    ? Math.max(0, Number(folder.lessons_count))
    : undefined,
});

export const validSavedFolderOption = (
  value: unknown,
): value is SavedFolderDto => {
  if (!value || typeof value !== 'object') return false;
  const folder = value as SavedFolderDto;
  const id = valueAsString(folder.id);
  return (
    /^\d{1,18}$/.test(id) &&
    Number(id) > 0 &&
    valueAsString(folder.name).trim().length > 0
  );
};

export const requireSavedFolderList = (value: unknown): SavedFolderDto[] => {
  if (
    !Array.isArray(value) ||
    value.some(item => !validSavedFolderOption(item))
  ) {
    throw new Error('INVALID_SAVED_FOLDERS_RESPONSE');
  }
  return value as SavedFolderDto[];
};

const readLocalSavedFolders = async (
  accountScope: string,
): Promise<SavedFolderOption[]> => {
  try {
    const raw = await readSavedFolderIndex(accountScope);
    const parsed = raw ? JSON.parse(raw) : [];
    if (Array.isArray(parsed) && parsed.length) {
      return parsed.filter(validSavedFolderOption).map(folder => {
        const cached = folder as SavedFolderDto & {
          imageUrl?: unknown;
          lessonsCount?: unknown;
        };
        // This cache stores normalized options. Older server-shaped entries
        // remain readable without changing the remote response contract.
        return mapSavedFolder({
          ...cached,
          image: cached.imageUrl ?? cached.image,
          lessons_count: cached.lessonsCount ?? cached.lessons_count,
        });
      });
    }
  } catch {
    // A damaged local folder index should never block saving a reel.
  }
  return [];
};

const writeLocalSavedFolders = async (
  accountScope: string,
  next:
    | SavedFolderOption[]
    | ((current: SavedFolderOption[]) => SavedFolderOption[]),
  isCurrent = () => true,
) => {
  // Serialize this existing cache only: a storage write already in progress
  // must finish before the later mutation repair or fresh read replaces it.
  await folderCacheWrites(accountScope, async () => {
    if (!isCurrent()) return;
    const folders = typeof next === 'function' ? next(await readLocalSavedFolders(accountScope)) : next;
    if (isCurrent()) await writeSavedFolderIndex(accountScope, JSON.stringify(folders));
  });
};

// The picker receives names and counts without covers. Keep the library's
// artwork in the shared offline index when recording that snapshot.
export const cachePickerFolders = (
  boundary: AccountSessionBoundary,
  revision: number,
  folders: SavedFolderOption[],
) => {
  const isCurrent = () => {
    assertAccountSessionBoundary(boundary);
    return revision === savedFolderRevision(boundary);
  };
  const mergeCovers = (cached: SavedFolderOption[]) => {
    const covers = new Map(cached.map(folder => [folder.id, folder.imageUrl]));
    return folders.map(folder => ({...folder, imageUrl: covers.get(folder.id)}));
  };
  if (isCurrent()) {
    queryClient.setQueryData<SavedFolderOption[]>(
      accountQueryKeys(boundary.scope).savedFolders(),
      cached => cached && mergeCovers(cached),
    );
  }
  return acceptRemoteCacheRepair(boundary, () =>
    writeLocalSavedFolders(boundary.scope, mergeCovers, isCurrent),
  );
};

export const invalidateMembershipCounts = async (
  boundary: AccountSessionBoundary,
  folderId: string | null,
) => {
  invalidateFolderList(boundary);
  // A read may already include the committed write, so invalidate rather than
  // guessing a +/- delta. Enqueue before any other asynchronous cache repairs.
  await acceptRemoteCacheRepair(boundary, () =>
    writeLocalSavedFolders(
      boundary.scope,
      current =>
        current.map(folder =>
          folderId === null || folder.id === folderId
            ? {...folder, lessonsCount: undefined}
            : folder,
        ),
      () => {
        assertAccountSessionBoundary(boundary);
        return true;
      },
    ),
  );
};

export const cacheCreatedSavedFolder = (
  boundary: AccountSessionBoundary,
  created: SavedFolderOption,
) =>
  acceptRemoteCacheRepair(boundary, () =>
    writeLocalSavedFolders(boundary.scope, latest => withCreatedFolder(latest, created)),
  );

export const cacheDeletedSavedFolder = (
  boundary: AccountSessionBoundary,
  folderId: string,
) =>
  writeLocalSavedFolders(boundary.scope, current =>
    current.filter(folder => folder.id !== folderId),
  );

const readCachedFolderOptions = async (boundary: AccountSessionBoundary) => {
  const revision = savedFolderRevision(boundary);
  const folders = await settleWithin(
    (async () => {
      await folderCacheWrites.waitForPending(boundary.scope);
      return readLocalSavedFolders(boundary.scope);
    })(),
    [],
  );
  assertAccountSessionBoundary(boundary);
  return savedFolderRevision(boundary) === revision ? folders : [];
};

export const getSavedFolderOptions = async (options?: {
  requireFresh?: boolean;
  cacheOnly?: boolean;
}): Promise<SavedFolderOption[]> => {
  const accountBoundary = await captureAccountSessionBoundary();
  if (options?.cacheOnly) return readCachedFolderOptions(accountBoundary);
  return loadSavedFolderOptions(accountBoundary, options?.requireFresh);
};

const loadSavedFolderOptions = async (
  accountBoundary: AccountSessionBoundary,
  requireFresh = false,
): Promise<SavedFolderOption[]> => {
  assertAccountSessionBoundary(accountBoundary);
  const accountScope = accountBoundary.scope;
  const key = ownerKey(accountBoundary);
  const revision = folderListRevisions.get(key) ?? 0;
  const isCurrent = () => (folderListRevisions.get(key) ?? 0) === revision;
  const flightKey = requireFresh ? `${key}:fresh` : key;
  return folderListFlights(flightKey, async () => {
    const sessionAvailable = await hasSession();
    assertAccountSessionBoundary(accountBoundary);
    if (!sessionAvailable) {
      throw new Error('SAVED_COLLECTIONS_AUTH_REQUIRED');
    }
    try {
      const response = await listSavedFolders();
      const folderPayload = response?.data?.data;
      const folders = requireSavedFolderList(folderPayload).map(mapSavedFolder);
      assertAccountSessionBoundary(accountBoundary);
      if (!isCurrent())
        return loadSavedFolderOptions(accountBoundary, requireFresh);
      await settleWithin(
        writeLocalSavedFolders(accountScope, folders, isCurrent),
        undefined,
      );
      assertAccountSessionBoundary(accountBoundary);
      if (!isCurrent())
        return loadSavedFolderOptions(accountBoundary, requireFresh);
      return folders;
    } catch (error) {
      // ACCOUNT_CHANGED_DURING_REQUEST must never fall through to the previous
      // owner's offline folder list.
      assertAccountSessionBoundary(accountBoundary);
      if (!isCurrent())
        return loadSavedFolderOptions(accountBoundary, requireFresh);
      if (requireFresh || isSavedCollectionContractError(error)) throw error;
      // Bound the whole ordered read: timing out just its queue wait would let
      // a known-stale snapshot escape before the pending repair lands.
      const cached = await readCachedFolderOptions(accountBoundary);
      if (!isCurrent())
        return loadSavedFolderOptions(accountBoundary, requireFresh);
      if (cached.length) return cached;
      throw error instanceof Error
        ? error
        : new Error('SAVED_FOLDERS_UNAVAILABLE');
    }
  });
};
