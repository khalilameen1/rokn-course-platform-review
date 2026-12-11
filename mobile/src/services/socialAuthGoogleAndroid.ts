import {NativeModules} from 'react-native';
import {publicRequest, type RoknRequestConfig} from '../constants/api';
import {serverNow} from '../utils/serverClock';
import {
  assertSocialAuthCanStart,
  socialAuthRecord,
  type SocialAuthOptions,
} from './socialAuthContract';
import {finishAttemptCode} from './socialAuthCompletion';
import {createPkcePair} from './socialAuthPkce';
import {
  deletePendingSocialAuthAttempt,
  replacePendingSocialAuthAttempt,
  savePendingSocialAuthAttempt,
  type PendingSocialAuthAttempt,
} from './secureSession';

export const startGoogleAndroidAuth = async (options: SocialAuthOptions) => {
  const {verifier, challenge} = await createPkcePair();
  assertSocialAuthCanStart(options);
  const response = await publicRequest.post(
    'social-auth/google/android',
    {code_challenge: challenge},
    {skipAuthorization: true} as RoknRequestConfig,
  );
  const data = response.data?.data;
  if (
    typeof data?.client_id !== 'string' ||
    !data.client_id ||
    typeof data.nonce !== 'string' ||
    !/^[a-zA-Z0-9]{64}$/.test(data.nonce) ||
    typeof data.code !== 'string' ||
    !/^[a-zA-Z0-9]{72}$/.test(data.code)
  ) {
    throw new Error('LOGIN_SESSION_INVALID');
  }
  assertSocialAuthCanStart(options);
  const attempt: PendingSocialAuthAttempt = {
    provider: 'google',
    flow: 'native',
    verifier,
    googleCompletionCode: data.code,
    startedAt: serverNow().toISOString(),
    purpose: options.purpose ?? 'login',
  };
  await savePendingSocialAuthAttempt(attempt);
  let credential: PendingSocialAuthAttempt;
  try {
    assertSocialAuthCanStart(options);
    options.onProviderStarted?.();
    const token = await NativeModules.RoknGoogleSignIn.signIn(
      data.client_id,
      data.nonce,
    );
    credential = {...attempt, nativeToken: token};
    if (
      typeof token !== 'string' ||
      !token ||
      !(await replacePendingSocialAuthAttempt(attempt, credential))
    ) {
      throw new Error('LOGIN_SESSION_INVALID');
    }
  } catch (error) {
    await deletePendingSocialAuthAttempt(attempt);
    if (socialAuthRecord(error)?.code === 'LOGIN_CANCELLED')
      throw new Error('LOGIN_CANCELLED');
    throw error;
  }
  return finishAttemptCode(data.code, credential, options);
};
