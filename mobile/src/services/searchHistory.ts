import {z} from 'zod';
import AsyncStorage from '@react-native-async-storage/async-storage';
import {
  accountScopedStorageKey,
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  type AccountSessionBoundary,
} from './accountStorage';
import {cleanUnicodeText, truncateGraphemes} from '../utils/unicodeText';
import {createKeyedAsyncQueue} from '../utils/keyedAsyncQueue';

const SEARCH_HISTORY_KEY = '@rokn/search-history/v1';
const SEARCH_HISTORY_LIMIT = 7;

const historyKey = (boundary: AccountSessionBoundary) =>
  accountScopedStorageKey(SEARCH_HISTORY_KEY, boundary);

const cleanQuery = (value: string) =>
  truncateGraphemes(cleanUnicodeText(value, false), 80);

export type SearchEntry = {label: string; classificationId?: string};

const storedEntry = z.object({
  label: z.string(),
  classificationId: z.string().optional().catch(undefined),
});

const decodeEntry = (stored: unknown): SearchEntry | null => {
  const result = storedEntry.safeParse(
    typeof stored === 'string' ? {label: stored} : stored,
  );
  if (!result.success) return null;
  const label = cleanQuery(result.data.label);
  if (!label) return null;
  return result.data.classificationId === undefined
    ? {label}
    : {label, classificationId: result.data.classificationId};
};

const withHistoryLock = createKeyedAsyncQueue();

const decodeHistory = (raw: string | null): SearchEntry[] => {
  const entries: unknown = raw ? JSON.parse(raw) : [];
  return Array.isArray(entries)
    ? entries
        .map(decodeEntry)
        .filter((entry): entry is SearchEntry => entry !== null)
    : [];
};

const readSearchHistory = async (
  key: string,
  boundary: AccountSessionBoundary,
): Promise<SearchEntry[]> => {
  const raw = await AsyncStorage.getItem(key);
  assertAccountSessionBoundary(boundary);
  try {
    return decodeHistory(raw).slice(0, SEARCH_HISTORY_LIMIT);
  } catch {
    return [];
  }
};

const searchEntryKey = ({label, classificationId}: SearchEntry) =>
  JSON.stringify([label.toLocaleLowerCase('ar'), classificationId]);

export const mergeGuestSearchHistory = async (
  guestScope: string,
  boundary: AccountSessionBoundary,
) => {
  if (guestScope === boundary.scope) return;
  const source = `${SEARCH_HISTORY_KEY}:${guestScope}`;
  const target = await historyKey(boundary);
  await withHistoryLock(source, () =>
    withHistoryLock(target, async () => {
      const raw = await AsyncStorage.getItem(source);
      if (raw === null) return;
      assertAccountSessionBoundary(boundary);
      let guest: SearchEntry[];
      try {
        guest = decodeHistory(raw);
      } catch {
        await AsyncStorage.setItem(`${source}:corrupt`, raw.slice(0, 8192));
        await AsyncStorage.removeItem(source);
        return;
      }
      const account = await readSearchHistory(target, boundary);
      const seen = new Set<string>();
      const merged = [...account, ...guest]
        .filter(entry => {
          const key = searchEntryKey(entry);
          if (seen.has(key)) return false;
          seen.add(key);
          return true;
        })
        .slice(0, SEARCH_HISTORY_LIMIT);
      await AsyncStorage.setItem(target, JSON.stringify(merged));
      assertAccountSessionBoundary(boundary);
      await AsyncStorage.removeItem(source);
    }),
  );
};

export const getSearchHistory = async (): Promise<SearchEntry[]> => {
  const boundary = await captureAccountSessionBoundary();
  const key = await historyKey(boundary);
  return withHistoryLock(key, () => readSearchHistory(key, boundary));
};

export const rememberSearch = async (
  entry: SearchEntry,
): Promise<SearchEntry[]> => {
  const query = cleanQuery(entry.label);
  if (!query) return getSearchHistory();
  const boundary = await captureAccountSessionBoundary();
  const key = await historyKey(boundary);
  return withHistoryLock(key, async () => {
    assertAccountSessionBoundary(boundary);
    const current = await readSearchHistory(key, boundary);
    const next = [
      {...entry, label: query},
      ...current.filter(
        item =>
          item.label.toLocaleLowerCase('ar') !==
            query.toLocaleLowerCase('ar') ||
          (item.classificationId !== undefined &&
            entry.classificationId !== undefined &&
            item.classificationId !== entry.classificationId),
      ),
    ].slice(0, SEARCH_HISTORY_LIMIT);
    assertAccountSessionBoundary(boundary);
    await AsyncStorage.setItem(key, JSON.stringify(next));
    assertAccountSessionBoundary(boundary);
    return next;
  });
};

export const clearSearchHistory = async () => {
  const boundary = await captureAccountSessionBoundary();
  const key = await historyKey(boundary);
  await withHistoryLock(key, async () => {
    assertAccountSessionBoundary(boundary);
    await AsyncStorage.removeItem(key);
    assertAccountSessionBoundary(boundary);
  });
};
