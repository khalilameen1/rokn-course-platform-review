import {z} from 'zod';
import SAFE_DEFAULTS from '../config/contracts/feature_safe_defaults.json';
export type ProductFeatureKey = keyof typeof SAFE_DEFAULTS;

export type ProductFeatureSnapshot = {
  version: string;
  expiresAt: number;
  retrievedAt: number;
  flags: Record<ProductFeatureKey, boolean>;
};

export const MAX_FEATURE_SNAPSHOT_AGE = 15 * 60 * 1000;
const FEATURE_KEYS = Object.keys(SAFE_DEFAULTS) as ProductFeatureKey[];
const flagShape = Object.fromEntries(
  FEATURE_KEYS.map(key => [key, z.boolean()]),
) as Record<ProductFeatureKey, z.ZodBoolean>;
const snapshotContract = z.object({
  version: z.string().min(1).max(128),
  flags: z.object(flagShape),
});
const storedContract = snapshotContract.extend({
  expiresAt: z.number().finite(),
  retrievedAt: z.number().finite(),
});
export const remoteContract = snapshotContract.extend({
  expires_at: z.unknown(),
});

export const reviveProductFeatures = (
  value: unknown,
): ProductFeatureSnapshot | null => {
  const snapshot = storedContract.safeParse(value).data;
  return snapshot &&
    snapshot.expiresAt <= snapshot.retrievedAt + MAX_FEATURE_SNAPSHOT_AGE
    ? snapshot
    : null;
};
