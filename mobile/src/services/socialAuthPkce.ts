import * as Crypto from 'expo-crypto';
import {sha256Base64Url} from '../utils/sha256';

export const createPkcePair = async () => {
  const verifier = `${Crypto.randomUUID()}${Crypto.randomUUID()}`.replace(
    /-/g,
    '',
  );
  return {verifier, challenge: sha256Base64Url(verifier)};
};
