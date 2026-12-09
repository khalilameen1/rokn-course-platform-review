import artworkCatalogue from '../config/contracts/app_artwork.json';
import socialChannels from '../config/contracts/social_channels.json';
import {queryClient} from './query/queryClient';
import {publicQueryKeys} from './query/queryKeys';
import {roknApiUrl} from '../constants/apiBaseUrl';
import {publicRequest, type RoknRequestConfig} from '../constants/api';
import {
  getQueryPersistence,
  restoreBeforeFailing,
} from './query/queryPersistence';
import {isServerTimestampFresh, serverNowMs} from '../utils/serverClock';
import {trustedUpdateUrl} from './appVersionPolicy';
import {payload as apiPayload} from './api/responseDecoding';

export type AppArtworkUrls = Partial<
  Record<keyof typeof artworkCatalogue.assets, string>
>;
const artworkKeys = Object.keys(artworkCatalogue.assets);

export type PublicAppSettings = {
  artwork?: AppArtworkUrls;
  artwork_defaults?: AppArtworkUrls;
  contract_version?: number;
  revision?: string;
  android_app_url?: unknown;
  ios_app_url?: unknown;
  direct_android_app_url?: unknown;
  support_whatsapp_url?: unknown;
  social_media?: Partial<Record<keyof typeof socialChannels, unknown>>;
};

const CACHE_TTL_MS = 60 * 1000;
export const PUBLIC_SETTINGS_MAX_AGE = 24 * 60 * 60 * 1000;

type StoredPublicAppSettings = {
  settings: PublicAppSettings;
  savedAt: number;
};

const safeHttpsUrl = (value: unknown) => {
  const raw = String(value ?? '').trim();
  if (!/^https:\/\//i.test(raw) || /https:\/\/[^/]*@/i.test(raw)) return '';
  try {
    return new URL(raw).protocol === 'https:' ? raw : '';
  } catch {
    return '';
  }
};

const safeWhatsAppUrl = (value: unknown) => {
  const url = safeHttpsUrl(value);
  if (!url) return '';
  try {
    const parsed = new URL(url);
    return /^(?:www\.)?wa\.me$/i.test(parsed.hostname) ? url : '';
  } catch {
    return '';
  }
};

const normalizeSettings = (value: unknown): PublicAppSettings | null => {
  if (!value || typeof value !== 'object' || Array.isArray(value)) return null;
  const raw = value as Record<string, unknown>;
  const social =
    raw.social_media &&
    typeof raw.social_media === 'object' &&
    !Array.isArray(raw.social_media)
      ? (raw.social_media as Record<string, unknown>)
      : {};
  const artwork =
    raw.artwork &&
    typeof raw.artwork === 'object' &&
    !Array.isArray(raw.artwork)
      ? (raw.artwork as Record<string, unknown>)
      : {};
  const artworkDefaults =
    raw.artwork_defaults &&
    typeof raw.artwork_defaults === 'object' &&
    !Array.isArray(raw.artwork_defaults)
      ? (raw.artwork_defaults as Record<string, unknown>)
      : {};
  return {
    artwork: Object.fromEntries(
      artworkKeys.map(key => [key, safeHttpsUrl(artwork[key]) || undefined]),
    ),
    artwork_defaults: Object.fromEntries(
      artworkKeys.map(key => {
        const url = safeHttpsUrl(artworkDefaults[key]);
        return [
          key,
          url && url === safeHttpsUrl(artwork[key]) ? url : undefined,
        ];
      }),
    ),
    contract_version: Number.isInteger(raw.contract_version)
      ? Number(raw.contract_version)
      : undefined,
    revision:
      typeof raw.revision === 'string' && raw.revision.length <= 128
        ? raw.revision
        : undefined,
    android_app_url: trustedUpdateUrl(raw.android_app_url, 'play') || undefined,
    ios_app_url: trustedUpdateUrl(raw.ios_app_url, 'appstore') || undefined,
    direct_android_app_url:
      trustedUpdateUrl(raw.direct_android_app_url, 'direct') || undefined,
    support_whatsapp_url:
      safeWhatsAppUrl(raw.support_whatsapp_url) || undefined,
    social_media: Object.fromEntries(
      Object.keys(socialChannels).map(channel => [
        channel,
        (channel === 'whatsapp'
          ? safeWhatsAppUrl(social[channel])
          : safeHttpsUrl(social[channel])) || undefined,
      ]),
    ),
  };
};

const settingsQueryKey = publicQueryKeys.appSettings(roknApiUrl);

export const revivePublicSettings = (
  value: unknown,
): StoredPublicAppSettings | null => {
  const snapshot = value as Partial<StoredPublicAppSettings> | null;
  const settings = normalizeSettings(snapshot?.settings);
  return settings &&
    typeof snapshot?.savedAt === 'number' &&
    isServerTimestampFresh(snapshot.savedAt, PUBLIC_SETTINGS_MAX_AGE)
    ? {settings, savedAt: snapshot.savedAt}
    : null;
};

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
      queryKey: settingsQueryKey,
      staleTime: 0,
      gcTime: PUBLIC_SETTINGS_MAX_AGE,
      queryFn: restoreBeforeFailing(async () => {
        const response = await publicRequest.get('settings', {
          skipAuthorization: true,
        } as RoknRequestConfig);
        const data = apiPayload<unknown>(response);
        const settings = normalizeSettings(
          Array.isArray(data) ? data[0] : data,
        );
        if (!settings) throw new Error('PUBLIC_SETTINGS_CONTRACT_INVALID');

        return {settings, savedAt: serverNowMs()};
      }),
    });
    return result.settings;
  } catch (error) {
    await restoring;
    const fallback = snapshot();
    if (
      fallback &&
      isServerTimestampFresh(fallback.savedAt, PUBLIC_SETTINGS_MAX_AGE)
    ) {
      return fallback.settings;
    }
    throw error;
  }
};

export const safeDashboardUrl = (value: unknown) => {
  return safeHttpsUrl(value);
};
