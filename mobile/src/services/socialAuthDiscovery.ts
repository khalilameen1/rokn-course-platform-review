import {appleSocialAuthAvailable} from './socialAuthApple';
import {
  getSocialAuthMethods as discoverMethods,
  subscribeToSocialAuthMethods,
} from './socialAuthMethods';
import type {SocialAuthMethods, SocialProvider} from './socialAuthTypes';

const availableOnDevice = async (
  methods: SocialAuthMethods,
): Promise<SocialAuthMethods> => {
  if (!methods.providers.includes('apple')) return methods;
  if (await appleSocialAuthAvailable()) return methods;

  const providers: SocialProvider[] = methods.providers.filter(
    provider => provider !== 'apple',
  );
  const recommendedProvider =
    methods.recommendedProvider &&
    providers.includes(methods.recommendedProvider)
      ? methods.recommendedProvider
      : providers[0] ?? null;
  return {
    ...methods,
    providers,
    recommendedProvider,
    recommendationText:
      recommendedProvider === methods.recommendedProvider
        ? methods.recommendationText
        : null,
  };
};

export const getDeviceSocialAuthMethods = () =>
  discoverMethods().then(availableOnDevice);

export const onDeviceSocialAuthMethodsChanged = (
  listener: (methods: Promise<SocialAuthMethods>) => void,
) =>
  subscribeToSocialAuthMethods(update =>
    listener(
      'methods' in update
        ? availableOnDevice(update.methods)
        : Promise.reject(update.error),
    ),
  );
