import * as WebBrowser from 'expo-web-browser';
import {Platform} from 'react-native';
import {startGoogleAndroidAuth} from './socialAuthGoogleAndroid';

import {startAppleSocialAuth} from './socialAuthApple';
import {startBrowserSocialAuth} from './socialAuthBrowser';
import {resumePendingSocialAuth} from './socialAuthCompletion';
import {getRequiredInstallationId} from './installationIdentity';
import {
  assertSocialAuthCanStart,
  type SocialAuthOptions,
} from './socialAuthContract';
import {getDeviceSocialAuthMethods} from './socialAuthDiscovery';
import type {
  SocialAuthMethods,
  SocialAuthSession,
  SocialProvider,
} from './socialAuthTypes';

export type {
  SocialAuthMethods,
  SocialAuthSession,
  SocialProvider,
} from './socialAuthTypes';
export {resumePendingSocialAuth};
export {onDeviceSocialAuthMethodsChanged} from './socialAuthDiscovery';

WebBrowser.maybeCompleteAuthSession();

export const getSocialAuthMethods = getDeviceSocialAuthMethods;

let activeStart:
  | {
      key: string;
      canStart?: SocialAuthOptions['canStart'];
      reauthenticationBearer?: string;
      promise: Promise<SocialAuthSession>;
    }
  | undefined;

// The active provider owns the encrypted attempt until its callback completes.
export const signInWithSocialProvider = (
  provider: SocialProvider,
  preloadedMethods?: SocialAuthMethods,
  options: SocialAuthOptions = {},
) => {
  const key = `${options.purpose ?? 'login'}:${provider}`;
  if (activeStart) {
    if (
      activeStart.key === key &&
      activeStart.canStart === options.canStart &&
      activeStart.reauthenticationBearer === options.reauthenticationBearer
    ) {
      return activeStart.promise;
    }
    return Promise.reject(new Error('SOCIAL_LOGIN_IN_PROGRESS'));
  }

  let promise: Promise<SocialAuthSession>;
  promise = (async () => {
    assertSocialAuthCanStart(options);
    const methods = preloadedMethods ?? (await getSocialAuthMethods());
    assertSocialAuthCanStart(options);
    if (!methods.providers.includes(provider)) {
      throw new Error('PROVIDER_NOT_CONFIGURED');
    }
    await getRequiredInstallationId();
    assertSocialAuthCanStart(options);
    if (provider === 'google' && Platform.OS === 'android' && methods.googleAndroid) {
      return startGoogleAndroidAuth(options);
    }
    return provider === 'apple'
      ? startAppleSocialAuth(options)
      : startBrowserSocialAuth(provider, methods, options);
  })().finally(() => {
    if (activeStart?.promise === promise) activeStart = undefined;
  });
  activeStart = {
    key,
    canStart: options.canStart,
    reauthenticationBearer: options.reauthenticationBearer,
    promise,
  };
  return promise;
};
