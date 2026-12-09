import {
  remoteContract,
  MAX_FEATURE_SNAPSHOT_AGE,
  type ProductFeatureKey,
  type ProductFeatureSnapshot,
} from './productFeaturesContract';
export {
  MAX_FEATURE_SNAPSHOT_AGE,
  reviveProductFeatures,
} from './productFeaturesContract';
export type {ProductFeatureKey} from './productFeaturesContract';
import type {QueryFunctionContext} from '@tanstack/react-query';
import SAFE_DEFAULTS from '../config/contracts/feature_safe_defaults.json';
import {publicRequest, type RoknRequestConfig} from '../constants/api';
import {roknApiUrl} from '../constants/apiBaseUrl';
import {serverNowMs} from '../utils/serverClock';
import {queryClient} from './query/queryClient';
import {publicQueryKeys} from './query/queryKeys';
import {
  getQueryPersistence,
  restoreBeforeFailing,
} from './query/queryPersistence';

export class ProductFeatureUnavailableError extends Error {
  readonly code: string;
  readonly feature: ProductFeatureKey;

  constructor(feature: ProductFeatureKey) {
    super(`FEATURE_${feature.toUpperCase()}_DISABLED`);
    this.name = 'ProductFeatureUnavailableError';
    this.feature = feature;
    this.code = `FEATURE_${feature.toUpperCase()}_DISABLED`;
  }
}

const queryKey = publicQueryKeys.productFeatures(roknApiUrl);
const REQUIRE_REMOTE_FLAGS =
  process.env.EXPO_PUBLIC_REQUIRE_FEATURE_FLAGS === '1' ||
  process.env.EXPO_PUBLIC_BUILD_PROFILE === 'production';

// Control-plane outages leave paid learning available while release builds
// disables new financial, upload, and AI mutations.
const DEVELOPMENT_DEFAULTS: Record<ProductFeatureKey, boolean> = {
  checkout: true,
  playback: true,
  project_uploads: true,
  ai_chat: true,
};

const freshSnapshot = () => {
  const snapshot = queryClient.getQueryData<ProductFeatureSnapshot>(queryKey);
  const now = serverNowMs();
  return snapshot && snapshot.retrievedAt <= now && snapshot.expiresAt > now
    ? snapshot
    : null;
};

const isRecord = (value: unknown): value is Record<string, unknown> =>
  typeof value === 'object' && value !== null && !Array.isArray(value);

const normalizeRemoteSnapshot = (
  raw: unknown,
): ProductFeatureSnapshot | null => {
  const parsed = remoteContract.safeParse(raw);
  if (!parsed.success) return null;
  const remoteExpiry = Date.parse(String(parsed.data.expires_at || ''));
  if (!Number.isFinite(remoteExpiry)) return null;
  const retrievedAt = serverNowMs();
  const expiresAt = Math.min(
    Math.max(retrievedAt, remoteExpiry),
    retrievedAt + MAX_FEATURE_SNAPSHOT_AGE,
  );
  return {
    version: parsed.data.version,
    retrievedAt,
    expiresAt,
    flags: parsed.data.flags,
  };
};

export const refreshProductFeatures =
  (): Promise<ProductFeatureSnapshot | null> =>
    queryClient
      .fetchQuery({
        queryKey,
        staleTime: 0,
        gcTime: MAX_FEATURE_SNAPSHOT_AGE,
        queryFn: restoreBeforeFailing(
          async ({signal}: QueryFunctionContext) => {
            const response = await publicRequest.get<unknown>(
              'product-features',
              {
                // Rollout uses the installation header, not an authenticated account.
                skipAuthorization: true,
                timeout: 6000,
                signal,
              } as RoknRequestConfig,
            );
            const envelope = isRecord(response.data) ? response.data : {};
            const snapshot = normalizeRemoteSnapshot(envelope.data || envelope);
            if (!snapshot) throw new Error('Invalid product feature snapshot');
            return snapshot;
          },
        ),
      })
      .catch(() => null);

export const isProductFeatureEnabled = async (
  feature: ProductFeatureKey,
): Promise<boolean> => {
  const current = freshSnapshot();
  const invalidated = queryClient.getQueryState(queryKey)?.isInvalidated;
  if (current && !invalidated) return current.flags[feature];

  // Cold starts hydrate disk and network concurrently. Either fresh result
  // can answer; a cache miss must not end the pending remote permission read.
  const cached =
    getQueryPersistence(queryClient)?.restorePublic() ?? Promise.resolve();
  const refreshed = refreshProductFeatures();
  await Promise.race([cached, refreshed]);
  if (invalidated || !freshSnapshot()) {
    await Promise.all([cached, refreshed]);
  }
  const snapshot = freshSnapshot();
  if (snapshot) return snapshot.flags[feature];

  return (REQUIRE_REMOTE_FLAGS ? SAFE_DEFAULTS : DEVELOPMENT_DEFAULTS)[feature];
};

export const requireProductFeature = async (feature: ProductFeatureKey) => {
  if (!(await isProductFeatureEnabled(feature))) {
    throw new ProductFeatureUnavailableError(feature);
  }
};

export const bootstrapProductFeatures = async () => {
  void getQueryPersistence(queryClient)?.restorePublic();
  await refreshProductFeatures();
};

export const resetProductFeaturesForTests = () => {
  queryClient.removeQueries({queryKey, exact: true});
};
