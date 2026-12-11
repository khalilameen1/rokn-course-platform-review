import {z} from 'zod';

const uuidV4 = z.uuidv4();

export const isUuidV4 = (value: string) => uuidV4.safeParse(value).success;

type ExpoCryptoModule = {
  randomUUID: () => string;
};

/**
 * Resolve the native generator only when an operation actually needs a new
 * identifier. Pure API-contract modules can then be imported by tests and
 * tooling without booting an Expo native module.
 */
export const secureRandomUuid = (): string => {
  const crypto = require('expo-crypto') as ExpoCryptoModule;
  const value = crypto.randomUUID().toLowerCase();
  if (!isUuidV4(value)) {
    throw new Error('SECURE_RANDOM_UUID_UNAVAILABLE');
  }

  return value;
};
