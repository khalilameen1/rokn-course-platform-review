import AsyncStorage from '@react-native-async-storage/async-storage';

type Entry = {id: string};
type Index = {format: 'rows-v1'; ids: string[]};

const rowKey = (key: string, id: string) =>
  `${key}:row:${encodeURIComponent(id)}`;

export const isOutboxIndex = (value: unknown): value is Index =>
  !!value && typeof value === 'object' &&
  'format' in value && value.format === 'rows-v1' &&
  'ids' in value && Array.isArray(value.ids) &&
  value.ids.every(id => typeof id === 'string');

export async function readOutboxRows(key: string, index: Index): Promise<unknown[]> {
  const keys = index.ids.map(id => rowKey(key, id));
  const rows = new Map(await AsyncStorage.multiGet(keys));
  return keys.map(storageKey => {
    const raw = rows.get(storageKey);
    if (raw == null) throw new Error('OUTBOX_ROW_UNAVAILABLE');
    return JSON.parse(raw);
  });
}

// Android AsyncStorage commits multiSet in one SQLite transaction. A reader can
// never see the new index without the rows it names.
export async function writeOutboxRows<T extends Entry>(
  key: string,
  previous: T[],
  next: T[],
  indexed: boolean,
) {
  if (!next.length) {
    await AsyncStorage.multiRemove([key, ...previous.map(item => rowKey(key, item.id))]);
    return;
  }
  const old = new Map(previous.map(item => [item.id, item]));
  const ids = next.map(item => item.id);
  const changes: [string, string][] = [[key, JSON.stringify({format: 'rows-v1', ids})]];
  for (const item of next) {
    const prior = old.get(item.id);
    old.delete(item.id);
    if (!indexed || prior !== item) changes.push([rowKey(key, item.id), JSON.stringify(item)]);
  }
  // Retired rows contain no private payload even if the process dies before cleanup.
  const retired = Array.from(old.keys(), id => rowKey(key, id));
  for (const id of retired) changes.push([id, 'null']);
  await AsyncStorage.multiSet(changes);
  if (retired.length) await AsyncStorage.multiRemove(retired).catch(() => undefined);
}
