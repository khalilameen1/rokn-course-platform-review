import AsyncStorage from '@react-native-async-storage/async-storage';
import {hashKey} from '@tanstack/react-query';
import isEqual from 'lodash/isEqual';
import {
  DEFAULT_READ_RECOVERY_BUDGET_MS,
  publicRequest,
  type RoknRequestConfig,
} from '../constants/api';
import {roknApiUrl} from '../constants/apiBaseUrl';
import {settleWithin} from '../utils/settleWithin';
import {
  networkFailureKind,
  transientReadFailureAllowsCache,
} from './networkExperience';
import {queryClient} from './query/queryClient';
import {publicQueryKeys} from './query/queryKeys';
import {
  discardSnapshotWith,
  getQueryPersistence,
} from './query/queryPersistence';
import {
  decodeStoredMethods,
  decodeLiveMethods,
  AUTH_METHODS_MAX_AGE,
} from './socialAuthMethodsContract';
import type {SocialAuthMethods} from './socialAuthTypes';

export {safeAuthorizationUrl} from './socialAuthMethodsContract';

const CACHE_KEY = '@rokn/social-auth-methods/v1';
const key = publicQueryKeys.socialAuthMethods(roknApiUrl);
const queryHash = hashKey(key);

const legacySnapshot = async () => {
  try {
    const raw = await AsyncStorage.getItem(CACHE_KEY);
    const cached = raw ? JSON.parse(raw) : null;
    const savedAt = Number(cached?.savedAt);
    const age = Date.now() - savedAt;
    if (
      cached?.apiUrl !== roknApiUrl ||
      !Number.isFinite(savedAt) ||
      age < -5 * 60 * 1000 ||
      age > AUTH_METHODS_MAX_AGE
    ) {
      return null;
    }
    const methods = decodeStoredMethods(cached?.methods);
    return methods.providers.length ? {methods, savedAt} : null;
  } catch {
    return null;
  }
};

const cachedMethods = async () => {
  await getQueryPersistence(queryClient)?.restorePublic();
  const state = queryClient.getQueryState<SocialAuthMethods>(key);
  if (state?.error && networkFailureKind(state.error) === 'contract')
    return null;
  if (state?.data !== undefined) {
    const age = Date.now() - state.dataUpdatedAt;
    return age >= -300_000 &&
      age <= AUTH_METHODS_MAX_AGE &&
      state.data.providers.length
      ? state.data
      : null;
  }
  const legacy = await legacySnapshot();
  if (!legacy || queryClient.getQueryState(key)?.data !== undefined)
    return null;
  return legacy.methods;
};

export type SocialAuthMethodsRevalidation =
  | {methods: SocialAuthMethods}
  | {error: unknown};

type CacheRead = Promise<SocialAuthMethods | null>;
let backgroundRead: CacheRead | null = null;

export const subscribeToSocialAuthMethods = (
  listener: (update: SocialAuthMethodsRevalidation) => void,
) => {
  let subscribed = true;
  const unsubscribe = queryClient.getQueryCache().subscribe(event => {
    if (
      event.type !== 'updated' ||
      event.query.queryHash !== queryHash ||
      !backgroundRead
    )
      return;
    const action = event.action;
    if (action.type !== 'success' && action.type !== 'error') return;
    if (action.type === 'success' && action.manual) return;
    const previous = backgroundRead;
    void previous
      .then(cached => {
        if (!subscribed || !cached) return;
        if (action.type === 'success') {
          const methods = action.data as SocialAuthMethods;
          if (!isEqual(methods, cached)) listener({methods});
        } else if (
          networkFailureKind(action.error) !== 'cancelled' &&
          !transientReadFailureAllowsCache(action.error)
        ) {
          listener({error: action.error});
        }
      })
      .catch(() => undefined);
  });
  return () => {
    subscribed = false;
    unsubscribe();
  };
};

const retireLegacySnapshot = () => {
  void Promise.resolve()
    .then(() => AsyncStorage.removeItem(CACHE_KEY))
    .catch(() => undefined);
};

export const getSocialAuthMethods = async (): Promise<SocialAuthMethods> => {
  const cached = (backgroundRead ??= settleWithin(cachedMethods(), null, 350));
  const live = queryClient.fetchQuery({
    queryKey: key,
    staleTime: 0,
    gcTime: AUTH_METHODS_MAX_AGE,
    queryFn: async () => {
      try {
        const response = await publicRequest.get<unknown>('auth-methods', {
          skipAuthorization: true,
          timeout: 8_000,
          roknNetworkRetryDeadlineAt:
            Date.now() + DEFAULT_READ_RECOVERY_BUDGET_MS,
        } as RoknRequestConfig);
        const methods = decodeLiveMethods(response.data);
        retireLegacySnapshot();
        return methods;
      } catch (error) {
        if (networkFailureKind(error) === 'contract') {
          retireLegacySnapshot();
          throw discardSnapshotWith(error);
        }
        throw error;
      }
    },
  });
  const finish = () => {
    if (backgroundRead === cached) backgroundRead = null;
  };
  void live.then(finish, error => {
    const state = queryClient.getQueryState(key);
    if (
      networkFailureKind(error) === 'contract' &&
      state?.error === error &&
      state?.fetchStatus === 'idle'
    ) {
      queryClient.removeQueries({queryKey: key, exact: true});
    }
    finish();
  });
  return (await cached) ?? live;
};

export const resetSocialAuthMethodsForTests = () => {
  backgroundRead = null;
  queryClient.removeQueries({queryKey: key, exact: true});
};
