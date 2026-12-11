import {appBuildNumber} from '../utils/appBuildNumber';
import type {InternalAxiosRequestConfig} from 'axios';
import {Platform} from 'react-native';
import appConfig from '../../app.json';
import {getInstallationId} from '../services/installationIdentity';
import {secureRandomUuid} from '../utils/secureRandom';
import {refreshNativeSession} from '../services/nativeSessionRefresh';
import {currentDeviceClass} from './deviceClass';
import {
  assertResponseStillBelongsToSession,
  captureSessionAtApiCall,
  type RoknRequestConfig,
} from './apiSessionBoundary';

export const DEFAULT_READ_RECOVERY_BUDGET_MS = 12_000;

const clampTimeoutToReadDeadline = (
  config: InternalAxiosRequestConfig & RoknRequestConfig,
) => {
  const deadlineAt = Number(config.roknNetworkRetryDeadlineAt || 0);
  if (!Number.isFinite(deadlineAt) || deadlineAt <= 0) return;
  const remaining = deadlineAt - Date.now();
  if (remaining <= 0) {
    throw Object.assign(new Error('timeout'), {
      code: 'ETIMEDOUT',
      config,
    });
  }
  const configuredTimeout = Number(config.timeout || 0);
  config.timeout = Math.max(
    1,
    Math.floor(
      configuredTimeout > 0
        ? Math.min(configuredTimeout, remaining)
        : remaining,
    ),
  );
};

const attachRequestIdentity = (config: InternalAxiosRequestConfig) => {
  if (config.headers.has('X-Request-Id')) return;
  try {
    config.headers.set('X-Request-Id', secureRandomUuid());
  } catch {
    // The backend creates the tracing id when native crypto is unavailable.
  }
};

export const responseConfig = async (config: InternalAxiosRequestConfig) => {
  const requestConfig = config as InternalAxiosRequestConfig &
    RoknRequestConfig;
  const method = String(requestConfig.method || 'get').toLowerCase();
  if (
    (method === 'get' || method === 'head') &&
    !Number(requestConfig.roknNetworkRetryDeadlineAt || 0)
  ) {
    requestConfig.roknNetworkRetryDeadlineAt =
      Date.now() + DEFAULT_READ_RECOVERY_BUDGET_MS;
  }
  clampTimeoutToReadDeadline(requestConfig);

  const alreadyBound =
    Number(requestConfig.roknNetworkRetryCount || 0) > 0 ||
    requestConfig.roknSessionBoundAtCall === true;
  if (alreadyBound) {
    await assertResponseStillBelongsToSession(
      requestConfig as unknown as Record<string, unknown>,
    );
  } else if (requestConfig.skipAuthorization === true) {
    requestConfig.roknSessionNeutral = true;
    requestConfig.roknSessionBoundAtCall = true;
  } else {
    Object.assign(
      requestConfig,
      await captureSessionAtApiCall(requestConfig, method),
    );
  }

  if (method === 'post' && !config.data) config.data = {};
  if (method === 'get' && !config.params) config.params = {};

  config.headers.set('Accept-Language', 'ar');
  attachRequestIdentity(config);
  const path = String(config.url || '').split('?')[0];
  const trainerRequest =
    method === 'post' &&
    /(?:^|\/)(?:courses\/[^/]+\/chat(?:\/attachments)?|projects\/[^/]+\/submissions(?:\/uploads)?|project-submissions\/[^/]+\/(?:report|review)\/retry|project-feedback-threads\/[^/]+\/(?:messages|attachments))\/?$/.test(
      path,
    );
  const readingUploadSlots =
    method === 'get' &&
    /(?:^|\/)projects\/[^/]+\/submissions\/uploads\/?$/.test(path);
  if (
    (trainerRequest || readingUploadSlots) &&
    !config.headers.has('X-Rokn-Trainer-Flow')
  ) {
    config.headers.set('X-Rokn-Trainer-Flow', 'on-demand');
  }
  config.headers.set('X-Rokn-Platform', Platform.OS);
  config.headers.set('X-Rokn-Device-Class', currentDeviceClass());
  const installationId = await getInstallationId();
  if (installationId) {
    config.headers.set('X-Rokn-Installation', installationId);
  }
  config.headers.set('X-Rokn-App-Version', appConfig.expo.version);
  const build = appBuildNumber();
  if (build !== undefined)
    config.headers.set('X-Rokn-App-Build', String(build));
  else config.headers.delete('X-Rokn-App-Build');

  let apiToken = requestConfig.roknSessionToken;
  if (
    apiToken &&
    requestConfig.roknSessionRotationKey &&
    requestConfig.skipAuthorization !== true &&
    requestConfig.skipPersistedSessionInvalidation !== true
  ) {
    const explicit = config.headers.get('Authorization');
    if (!explicit || explicit === `Bearer ${apiToken}`) {
      try {
        apiToken = await refreshNativeSession(
          requestConfig.roknSessionRotationKey,
          apiToken,
        );
      } catch (error) {
        if (
          error instanceof Error &&
          error.message === 'REFRESH_TOKEN_INVALID'
        ) {
          config.headers.set('Authorization', `Bearer ${apiToken}`);
          throw Object.assign(error, {
            config,
            response: {status: 401, data: {code: 'refresh_token_invalid'}},
          });
        }
        throw error;
      }
      requestConfig.roknSessionToken = apiToken;
      config.headers.set('Authorization', `Bearer ${apiToken}`);
    }
  }
  if (
    apiToken &&
    requestConfig.skipAuthorization !== true &&
    !config.headers.has('Authorization')
  ) {
    config.headers.set('Authorization', `Bearer ${apiToken}`);
  }

  // Native installation lookup above yields to the event loop. Recheck the
  // owner immediately before Axios dispatches the request.
  await assertResponseStillBelongsToSession(
    requestConfig as unknown as Record<string, unknown>,
  );
  clampTimeoutToReadDeadline(requestConfig);
  return config;
};

export const responseError = (error: unknown) => Promise.reject(error);
