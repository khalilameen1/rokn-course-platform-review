const socialProviders = ['google', 'tiktok', 'facebook', 'apple'] as const;
export type SocialProvider = (typeof socialProviders)[number];
export const isSocialProvider = (value: unknown): value is SocialProvider =>
  socialProviders.some(provider => provider === value);

export type SocialAuthMethods = {
  providers: SocialProvider[];
  authorizationUrls: Partial<Record<SocialProvider, string>>;
  authorizationApiUrl: string;
  googleAndroid?: boolean;
  welcomeBonus: number | null;
  recommendedProvider: SocialProvider | null;
  recommendationText: string | null;
};

export type SocialAuthSession = Record<string, unknown> & {
  api_token: string;
  user: Record<string, unknown> & {
    name: string;
    email: string | null;
    social_provider: SocialProvider;
  };
};
