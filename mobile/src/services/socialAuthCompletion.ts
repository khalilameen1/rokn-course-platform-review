import {defer, firstValueFrom, retry, timer} from 'rxjs';
import {Platform} from 'react-native';

import {publicRequest, type RoknRequestConfig} from '../constants/api';
import {roknApiUrl} from '../constants/apiBaseUrl';
import {serverNowMs} from '../utils/serverClock';
import {getRequiredInstallationId} from './installationIdentity';
import {
  isSocialAuthCallbackUrl,
  socialAuthCompletionIsTerminal,
  socialAuthQueryValue,
  socialAuthResponseCode,
  socialAuthResponseStatus,
  socialAuthSessionFromResponse,
  validateSocialAuthSession,
  type SocialAuthOptions,
} from './socialAuthContract';
import {persistCompletedSocialLogin} from './socialAuthSession';
import {
  deletePendingSocialAuthAttempt,
  loadPendingSocialAuthAttempt,
  replacePendingSocialAuthAttempt,
  type PendingSocialAuthAttempt,
} from './secureSession';
import type {SocialAuthSession} from './socialAuthTypes';
import {ROTATING_SESSION_HEADER} from './nativeSessionRefresh';

const COMPLETION_BUDGET_MS = 20_000;
const completionFlights = new Map<
  string,
  {bearer?: string; promise: Promise<SocialAuthSession>}
>();

const attemptKey = (pending: PendingSocialAuthAttempt) =>
  [
    pending.provider,
    pending.verifier,
    pending.startedAt,
    pending.purpose ?? 'login',
  ].join('|');

const runCompletion = (
  pending: PendingSocialAuthAttempt,
  options: SocialAuthOptions,
  operation: (bearer: string | undefined) => Promise<SocialAuthSession>,
) => {
  const key = attemptKey(pending);
  const bearer =
    pending.purpose === 'reauth' ? options.reauthenticationBearer?.trim() : undefined;
  if (pending.purpose === 'reauth' && !bearer) {
    return Promise.reject(new Error('ACCOUNT_REAUTH_TOKEN_MISSING'));
  }
  const current = completionFlights.get(key);
  if (current) {
    return current.bearer === bearer
      ? current.promise
      : Promise.reject(new Error('ACCOUNT_CHANGED_DURING_REQUEST'));
  }

  let flight: Promise<SocialAuthSession>;
  flight = operation(bearer).finally(() => {
    if (completionFlights.get(key)?.promise === flight) {
      completionFlights.delete(key);
    }
  });
  completionFlights.set(key, {bearer, promise: flight});
  return flight;
};

const completionConfig = (bearer?: string): RoknRequestConfig => {
  if (!bearer) {
    return {skipAuthorization: true, headers: ROTATING_SESSION_HEADER};
  }
  return {
    skipAuthorization: true,
    skipPersistedSessionInvalidation: true,
    headers: {
      ...ROTATING_SESSION_HEADER,
      Authorization: `Bearer ${bearer}`,
    },
  };
};

const completeAttemptCode = async (
  code: string,
  pending: PendingSocialAuthAttempt,
  bearer: string | undefined,
) => {
  const reauthenticate = pending.purpose === 'reauth';
  const endpoint = reauthenticate
    ? 'social-auth/reauthenticate'
    : 'social-auth/complete';
  // Account credentials only go to the configured API origin.
  const baseUrl = reauthenticate
    ? roknApiUrl
    : pending.authorizationApiUrl || roknApiUrl;
  const config = completionConfig(bearer);
  const installationId = await getRequiredInstallationId();
  const body = {
    code,
    code_verifier: pending.verifier,
    ...(pending.googleCompletionCode ? {id_token: pending.nativeToken} : {}),
    device_os: Platform.OS,
    device_type: Platform.OS,
    device_id: installationId,
  };
  return retrySocialCompletion(timeout =>
    publicRequest.post(endpoint, body, {
      ...config,
      timeout,
      baseURL: `${baseUrl.replace(/\/+$/, '')}/`,
    }),
  );
};

const retrySocialCompletion = <T>(
  request: (timeout: number) => Promise<T>,
  attemptTimeout = 8_000,
): Promise<T> => {
  const delays = [700, 1500, 3000];
  const deadline = Date.now() + COMPLETION_BUDGET_MS;
  const attempt = defer(() => {
    const remaining = deadline - Date.now();
    if (remaining <= 0) throw new Error('LOGIN_TIMEOUT');
    return request(Math.min(attemptTimeout, remaining));
  });

  return firstValueFrom(attempt.pipe(retry({
    count: delays.length,
    delay: (error, retryNumber) => {
      const status = socialAuthResponseStatus(error);
      const retryable = status === 0 || status === 408 || status === 429 || status >= 500 ||
        (status === 409 && socialAuthResponseCode(error) === 'SOCIAL_LOGIN_IN_PROGRESS');
      if (!retryable || Date.now() >= deadline) throw error;
      return timer(delays[retryNumber - 1]);
    },
  })));
};

export const exchangeAppleSocialToken = (
  token: string,
  pending: PendingSocialAuthAttempt,
  options: SocialAuthOptions,
) =>
  runCompletion(pending, options, async bearer => {
    const installationId = await getRequiredInstallationId();
    const body = {
      provider: 'apple',
      token,
      nonce: pending.verifier,
      authorization_code: pending.authorizationCode,
      ...(pending.providerName ? {provider_name: pending.providerName} : {}),
      device_os: Platform.OS,
      device_type: Platform.OS,
      device_id: installationId,
    };
    const config = completionConfig(bearer);
    const response = bearer
      ? await retrySocialCompletion(
          timeout =>
            publicRequest.post('social-login/reauthenticate', body, {
              ...config,
              timeout,
            }),
          12_000,
        )
      : await publicRequest.post('social-login', body, config);
    const session = socialAuthSessionFromResponse(response?.data, 'apple');
    if ((options.purpose ?? 'login') === 'login') {
      if (!(await persistCompletedSocialLogin(pending, session))) {
        throw new Error('LOGIN_SESSION_INVALID');
      }
    } else {
      await deletePendingSocialAuthAttempt(pending);
    }
    return session;
  });

export const finishAttemptCode = async (
  code: string,
  pending: PendingSocialAuthAttempt,
  options: SocialAuthOptions,
) => {
  try {
    return await runCompletion(pending, options, async bearer => {
      const response = await completeAttemptCode(code, pending, bearer);
      const session = socialAuthSessionFromResponse(
        response?.data,
        pending.provider,
      );
      if ((pending.purpose ?? 'login') === 'login') {
        if (!(await persistCompletedSocialLogin(pending, session))) {
          throw new Error('LOGIN_SESSION_INVALID');
        }
      } else {
        await deletePendingSocialAuthAttempt(pending);
      }
      return session;
    });
  } catch (error) {
    if (socialAuthCompletionIsTerminal(error)) {
      await deletePendingSocialAuthAttempt(pending);
    }
    throw error;
  }
};

export const resumePendingSocialAuth = async (
  callbackUrl?: string | null,
  options: SocialAuthOptions = {},
): Promise<SocialAuthSession | null> => {
  const pending = await loadPendingSocialAuthAttempt();
  if (!pending) return null;

  const purpose = options.purpose ?? 'login';
  if (purpose !== (pending.purpose ?? 'login')) return null;

  if (pending.completedSession) {
    const completedAt = Date.parse(pending.startedAt);
    const age = serverNowMs() - completedAt;
    if (
      !Number.isFinite(completedAt) ||
      age < -60_000 ||
      age > 24 * 60 * 60 * 1000
    ) {
      await deletePendingSocialAuthAttempt(pending);
      return null;
    }
    // The live exchange may already have staged this journal while finishing
    // its session commit. Recovery must join that owner, not commit the same
    // bearer again and invalidate reads started by the first login observer.
    return runCompletion(pending, options, async () => {
      const completed = validateSocialAuthSession(
        pending.completedSession,
        pending.provider,
      );
      if (purpose === 'login') {
        if (!(await persistCompletedSocialLogin(pending, completed))) {
          throw new Error('LOGIN_SESSION_INVALID');
        }
      } else {
        await deletePendingSocialAuthAttempt(pending);
      }
      return completed;
    });
  }

  const startedAt = Date.parse(pending.startedAt);
  const elapsed = serverNowMs() - startedAt;
  if (
    !Number.isFinite(startedAt) ||
    elapsed < -60_000 ||
    elapsed > 10 * 60 * 1000
  ) {
    await deletePendingSocialAuthAttempt(pending);
    return null;
  }

  if (
    pending.flow === 'native' &&
    pending.nativeToken &&
    pending.provider === 'apple'
  ) {
    try {
      return await exchangeAppleSocialToken(
        pending.nativeToken,
        pending,
        options,
      );
    } catch (error) {
      if (socialAuthCompletionIsTerminal(error)) {
        await deletePendingSocialAuthAttempt(pending);
      }
      throw error;
    }
  }

  if (pending.flow === 'native' && pending.provider === 'google' && pending.nativeToken && pending.googleCompletionCode) {
    return finishAttemptCode(pending.googleCompletionCode, pending, options);
  }

  const returnedUrl =
    callbackUrl && isSocialAuthCallbackUrl(callbackUrl)
      ? callbackUrl
      : pending.callbackUrl;
  if (!returnedUrl || !isSocialAuthCallbackUrl(returnedUrl)) return null;

  const returnedAttempt = socialAuthQueryValue(returnedUrl, 'attempt');
  if (
    pending.flow === 'native' ||
    (pending.flow === 'browser' &&
      (!pending.challenge || returnedAttempt !== pending.challenge)) ||
    (pending.flow === undefined &&
      pending.challenge &&
      returnedAttempt !== pending.challenge)
  ) {
    return null;
  }

  if (pending.callbackUrl !== returnedUrl) {
    const updated = await replacePendingSocialAuthAttempt(pending, {
      ...pending,
      callbackUrl: returnedUrl,
    });
    if (!updated) return null;
  }

  const returnedError = socialAuthQueryValue(returnedUrl, 'error');
  if (returnedError) {
    if (!(await deletePendingSocialAuthAttempt(pending))) return null;
    if (
      [
        'access_denied',
        'user_cancelled',
        'login_cancelled',
        'cancelled',
      ].includes(returnedError)
    ) {
      throw new Error('LOGIN_CANCELLED');
    }
    throw new Error(
      returnedError === 'provider_unavailable'
        ? 'LOGIN_UNAVAILABLE'
        : 'LOGIN_FAILED',
    );
  }

  const code = socialAuthQueryValue(returnedUrl, 'code');
  if (!code) {
    if (!(await deletePendingSocialAuthAttempt(pending))) return null;
    throw new Error('LOGIN_CODE_MISSING');
  }

  return finishAttemptCode(code, {...pending, callbackUrl: returnedUrl}, options);
};
