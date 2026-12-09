import {
  responseDocument,
  bundledPublicContent,
  PUBLIC_CONTENT_MAX_AGE,
  type PublicContentPage,
  type PublicContentDocument,
  type CachedPublicContent,
} from './publicContentContract';
export {
  bundledPublicContent,
  parsePublicContent,
  revivePublicContent,
  PUBLIC_CONTENT_MAX_AGE,
} from './publicContentContract';
export type {
  PublicContentPage,
  PublicContentDocument,
} from './publicContentContract';
import {queryClient} from './query/queryClient';
import {publicQueryKeys} from './query/queryKeys';
import {roknApiUrl} from '../constants/apiBaseUrl';
import {publicRequest, type RoknRequestConfig} from '../constants/api';
import {
  getQueryPersistence,
  restoreBeforeFailing,
} from './query/queryPersistence';
import {isServerTimestampFresh, serverNowMs} from '../utils/serverClock';

const CACHE_TTL_MS = 60 * 1000;

const fetchPublicContent = async (
  page: PublicContentPage,
): Promise<CachedPublicContent> => {
  const response = await publicRequest.get(`content/pages/${page}`, {
    skipAuthorization: true,
    headers: {'Accept-Language': 'ar'},
  } as RoknRequestConfig);
  const envelope = response?.data ?? {};
  const document = responseDocument(envelope.data ?? envelope, page);
  if (!document) throw new Error('Invalid public content document');
  return {document, savedAt: serverNowMs()};
};

export const getPublicContent = async (
  page: PublicContentPage,
  onSnapshot?: (document: PublicContentDocument) => void,
): Promise<PublicContentDocument> => {
  const queryKey = publicQueryKeys.contentPage(roknApiUrl, page);
  const snapshot = () =>
    queryClient.getQueryData<CachedPublicContent>(queryKey);
  const usableDocument = () => {
    const cached = snapshot();
    return cached &&
      isServerTimestampFresh(cached.savedAt, PUBLIC_CONTENT_MAX_AGE)
      ? cached.document
      : null;
  };
  const cached = snapshot();
  if (
    cached &&
    isServerTimestampFresh(cached.savedAt, CACHE_TTL_MS) &&
    !queryClient.getQueryState(queryKey)?.isInvalidated
  ) {
    return cached.document;
  }
  const initial = usableDocument() ?? bundledPublicContent(page);
  onSnapshot?.(initial);
  let finished = false;
  const restoring = getQueryPersistence(queryClient)
    ?.restorePublic()
    .then(() => {
      const restored = usableDocument();
      if (!finished && restored && restored !== initial) onSnapshot?.(restored);
    });
  try {
    const fresh = await queryClient.fetchQuery({
      queryKey,
      queryFn: restoreBeforeFailing(() => fetchPublicContent(page)),
      staleTime: 0,
      gcTime: PUBLIC_CONTENT_MAX_AGE,
    });
    return fresh.document;
  } catch {
    await restoring;
    return usableDocument() ?? bundledPublicContent(page);
  } finally {
    finished = true;
  }
};
