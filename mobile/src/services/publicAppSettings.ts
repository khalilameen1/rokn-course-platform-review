import {useQuery} from '@tanstack/react-query';
import {
  normalizeSettings,
  safeHttpsUrl,
  PUBLIC_SETTINGS_MAX_AGE,
  type PublicAppSettings,
  type StoredPublicAppSettings,
} from './publicAppSettingsContract';
export {
  PUBLIC_SETTINGS_MAX_AGE,
  revivePublicSettings,
} from './publicAppSettingsContract';
export type {
  AppArtworkUrls,
  PublicAppSettings,
} from './publicAppSettingsContract';
import {queryClient} from './query/queryClient';
import {publicQueryKeys} from './query/queryKeys';
import {roknApiUrl} from '../constants/apiBaseUrl';
import {publicRequest, type RoknRequestConfig} from '../constants/api';
import {
  getQueryPersistence,
  restoreBeforeFailing,
} from './query/queryPersistence';
import {isServerTimestampFresh, serverNowMs} from '../utils/serverClock';
import {payload as apiPayload} from './api/responseDecoding';

const CACHE_TTL_MS = 60 * 1000;
const settingsQueryKey = publicQueryKeys.appSettings(roknApiUrl);

const publicSettingsQuery = {
  queryKey: settingsQueryKey,
  gcTime: PUBLIC_SETTINGS_MAX_AGE,
  queryFn: restoreBeforeFailing(async () => {
    const response = await publicRequest.get('settings', {
      skipAuthorization: true,
    } as RoknRequestConfig);
    const data = apiPayload<unknown>(response);
    const settings = normalizeSettings(Array.isArray(data) ? data[0] : data);
    if (!settings) throw new Error('PUBLIC_SETTINGS_CONTRACT_INVALID');

    return {settings, savedAt: serverNowMs()};
  }),
};

const usablePublicSettings = (snapshot?: StoredPublicAppSettings) =>
  snapshot && isServerTimestampFresh(snapshot.savedAt, PUBLIC_SETTINGS_MAX_AGE)
    ? snapshot.settings
    : undefined;

export const usePublicAppSettingsSnapshot = () =>
  useQuery(
    {
      ...publicSettingsQuery,
      enabled: false,
      select: usablePublicSettings,
    },
    queryClient,
  ).data;

export const getPublicAppSettings = async (): Promise<PublicAppSettings> => {
  const snapshot = () =>
    queryClient.getQueryData<StoredPublicAppSettings>(settingsQueryKey);
  const cached = snapshot();
  if (
    cached &&
    isServerTimestampFresh(cached.savedAt, CACHE_TTL_MS) &&
    !queryClient.getQueryState(settingsQueryKey)?.isInvalidated
  ) {
    return cached.settings;
  }

  const restoring = getQueryPersistence(queryClient)?.restorePublic();
  try {
    const result = await queryClient.fetchQuery({
      ...publicSettingsQuery,
      staleTime: 0,
    });
    return result.settings;
  } catch (error) {
    await restoring;
    const fallback = usablePublicSettings(snapshot());
    if (fallback) return fallback;
    throw error;
  }
};

export const safeDashboardUrl = (value: unknown) => {
  return safeHttpsUrl(value);
};
