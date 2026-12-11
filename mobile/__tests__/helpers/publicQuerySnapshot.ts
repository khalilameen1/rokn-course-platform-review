import {dehydrate, type QueryClient} from '@tanstack/react-query';
import {createRoknQueryClient} from '../../src/services/query/queryClient';
import {
  QUERY_CACHE_BUSTER,
  serializePersistedClient,
} from '../../src/services/query/queryPersistence';

export const publicQuerySnapshot = (
  key: readonly unknown[],
  data: unknown,
  updatedAt = Date.now(),
) => {
  const client: QueryClient = createRoknQueryClient();
  client.setQueryData(key, data, {updatedAt});
  const stored = serializePersistedClient({
    timestamp: Date.now(),
    buster: QUERY_CACHE_BUSTER,
    clientState: dehydrate(client),
  });
  client.clear();
  return stored;
};
