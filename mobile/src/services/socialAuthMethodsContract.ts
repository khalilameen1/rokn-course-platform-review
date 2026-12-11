import {isSocialProvider} from './socialAuthTypes';
import type {SocialAuthMethods, SocialProvider} from './socialAuthTypes';
import {
  resolveSocialAuthStartUrl,
  type BrowserSocialProvider,
} from './socialAuthUrlPolicy';
import {roknApiUrl} from '../constants/apiBaseUrl';

export const AUTH_METHODS_MAX_AGE = 24 * 60 * 60 * 1000;

const nonEmptyString = (value: unknown) =>
  typeof value === 'string' && value.trim() ? value.trim() : '';

const asRecord = (value: unknown): Record<string, unknown> | null =>
  typeof value === 'object' && value !== null && !Array.isArray(value)
    ? (value as Record<string, unknown>)
    : null;

export const safeAuthorizationUrl = (
  provider: SocialProvider,
  value: unknown,
  advertisedApiUrl?: unknown,
) =>
  provider === 'apple'
    ? ''
    : resolveSocialAuthStartUrl(
        value,
        roknApiUrl,
        provider as BrowserSocialProvider,
        advertisedApiUrl,
      );

const authorizationUrls = (
  value: unknown,
  advertisedApiUrl?: unknown,
): Partial<Record<SocialProvider, string>> => {
  const record = asRecord(value);
  if (!record) return {};
  return Object.fromEntries(
    Object.entries(record).flatMap(([provider, url]) => {
      if (
        !isSocialProvider(provider) ||
        provider === 'apple' ||
        typeof url !== 'string'
      ) {
        return [];
      }
      try {
        const resolved = safeAuthorizationUrl(provider, url, advertisedApiUrl);
        return resolved ? [[provider, resolved]] : [];
      } catch {
        return [];
      }
    }),
  ) as Partial<Record<SocialProvider, string>>;
};

export const decodeLiveMethods = (value: unknown): SocialAuthMethods => {
  const envelope = asRecord(value);
  const methods = asRecord(envelope?.data);
  if (
    !methods ||
    envelope?.success !== true ||
    Number(envelope.status) !== 200 ||
    !Array.isArray(methods.providers) ||
    methods.providers.some(provider => !isSocialProvider(String(provider)))
  ) {
    throw new Error('SOCIAL_AUTH_METHODS_CONTRACT_INVALID');
  }
  const authorizationApiUrl = nonEmptyString(methods.authorization_api_url);
  if (!authorizationApiUrl) {
    throw new Error('SOCIAL_AUTH_METHODS_CONTRACT_INVALID');
  }
  const urls = authorizationUrls(
    methods.authorization_urls,
    authorizationApiUrl,
  );
  const declaredProviders = Array.from(
    new Set(methods.providers.map(String)),
  ) as SocialProvider[];
  const configuredProviders = declaredProviders.filter(
    provider => provider === 'apple' || Boolean(urls[provider]),
  );
  if (configuredProviders.length !== declaredProviders.length) {
    throw new Error('SOCIAL_AUTH_METHODS_CONTRACT_INVALID');
  }
  const requestedRecommendation = nonEmptyString(methods.recommended_provider);
  const recommendedProvider =
    isSocialProvider(requestedRecommendation) &&
    configuredProviders.includes(requestedRecommendation)
      ? requestedRecommendation
      : configuredProviders[0] ?? null;
  const recommendationText = nonEmptyString(methods.recommendation_badge);
  const welcomeBonus = Number(methods.welcome_bonus_coins);
  return {
    providers: configuredProviders,
    ...(methods.google_android === true ? {googleAndroid: true} : {}),
    authorizationUrls: urls,
    authorizationApiUrl,
    welcomeBonus:
      Number.isSafeInteger(welcomeBonus) && welcomeBonus > 0
        ? welcomeBonus
        : null,
    recommendedProvider,
    recommendationText: recommendationText || null,
  };
};

export const decodeStoredMethods = (value: unknown): SocialAuthMethods => {
  const methods = asRecord(value);
  if (
    !methods ||
    !Array.isArray(methods.providers) ||
    methods.providers.some(provider => !isSocialProvider(String(provider))) ||
    !nonEmptyString(methods.authorizationApiUrl)
  ) {
    throw new Error('SOCIAL_AUTH_METHODS_CONTRACT_INVALID');
  }
  const providers = Array.from(
    new Set(methods.providers.map(String)),
  ) as SocialProvider[];
  const authorizationApiUrl = nonEmptyString(methods.authorizationApiUrl);
  const urls = authorizationUrls(
    methods.authorizationUrls,
    authorizationApiUrl,
  );
  if (providers.some(provider => provider !== 'apple' && !urls[provider])) {
    throw new Error('SOCIAL_AUTH_METHODS_CONTRACT_INVALID');
  }
  const requestedRecommendation = nonEmptyString(methods.recommendedProvider);
  const welcomeBonus = Number(methods.welcomeBonus);
  return {
    providers,
    ...(methods.googleAndroid === true ? {googleAndroid: true} : {}),
    authorizationUrls: urls,
    authorizationApiUrl,
    welcomeBonus:
      Number.isSafeInteger(welcomeBonus) && welcomeBonus > 0
        ? welcomeBonus
        : null,
    recommendedProvider:
      isSocialProvider(requestedRecommendation) &&
      providers.includes(requestedRecommendation)
        ? requestedRecommendation
        : providers[0] ?? null,
    recommendationText: nonEmptyString(methods.recommendationText) || null,
  };
};
