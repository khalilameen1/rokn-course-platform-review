import {isResourceUuid} from '../utils/resourceUuid';
import {roknApiUrl} from '../constants/apiBaseUrl';
import appLinks from '../config/contracts/public_app_links.json';

const publicWebBaseUrl = roknApiUrl.replace(/api(?:\/v1)?\/?$/i, '');
const trustedPublicHosts = new Set(appLinks.hosts);
try {
  // Test deployments legitimately issue unlisted links on the exact API
  // origin until the canonical domain is attached. Trust that one configured
  // origin as a unit; never widen this to arbitrary Laravel Cloud hosts.
  trustedPublicHosts.add(new URL(publicWebBaseUrl).hostname.toLowerCase());
} catch {
  // Release configuration validation reports a malformed API URL separately.
}

export const publicContactUrl = `${publicWebBaseUrl}contact`;

export const accountDeletionUrl =
  process.env.EXPO_PUBLIC_ACCOUNT_DELETION_URL?.trim() ||
  `${publicWebBaseUrl}account-deletion`;

const trustedPublicUrl = (value: unknown): URL | null => {
  if (typeof value !== 'string' || !value.trim()) return null;
  try {
    const url = new URL(value.trim());
    return url.protocol === 'https:' &&
      !url.username &&
      !url.password &&
      !url.port &&
      !url.search &&
      !url.hash &&
      trustedPublicHosts.has(url.hostname.toLowerCase())
      ? url
      : null;
  } catch {
    return null;
  }
};

/** Portfolio links are server-issued unlisted capabilities, never usernames. */
export const trustedPortfolioShareUrl = (value: unknown) => {
  const url = trustedPublicUrl(value);
  if (!url || !url.pathname.startsWith('/@')) return null;
  try {
    const token = decodeURIComponent(url.pathname.slice(2));
    return /^rokn-(?:[a-z0-9]{24}|[a-f0-9]{32})$/.test(token) &&
      url.pathname === `/@${encodeURIComponent(token)}`
      ? url.toString()
      : null;
  } catch {
    return null;
  }
};

const trustedCertificateUrl = (
  value: unknown,
  credential: string,
  suffix: string,
) => {
  const normalizedCredential = credential.trim();
  if (!isResourceUuid(normalizedCredential, 8)) return null;
  const url = trustedPublicUrl(value);
  return url?.pathname ===
    `/c/${encodeURIComponent(normalizedCredential)}${suffix}`
    ? url.toString()
    : null;
};

/** Certificate destinations are server data, not trusted navigation input. */
export const trustedCertificateVerificationUrl = (
  value: unknown,
  credential: string,
) => trustedCertificateUrl(value, credential, '');

/** Certificate files must stay on the same public origin and credential. */
export const trustedCertificateFileUrl = (
  value: unknown,
  credential: string,
  kind: 'artifact' | 'download',
) => trustedCertificateUrl(value, credential, `/${kind}`);

export const configuredAppStoreUrl = () =>
  process.env.EXPO_PUBLIC_APP_STORE_URL?.trim() || '';
