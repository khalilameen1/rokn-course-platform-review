import {createSingleFlight} from '../utils/singleFlight';
import {LRUCache} from 'lru-cache';
import {Linking, Platform, Share} from 'react-native';

type ShareLink = {url: string; message: string; title?: string};
type ShareOptions = Parameters<typeof Share.share>[1];

const openFlights = createSingleFlight<void>();
const shareFlights = createSingleFlight<void>();
const recentOpens = new LRUCache<string, true>({
  max: 24,
  ttl: 1_500,
  ttlResolution: 0,
  perf: Date,
});

const normalizedUrl = (value: string) => value.trim();

/**
 * Hands a URL to the OS once. Resolution means the hand-off succeeded; it
 * deliberately says nothing about what the learner did in the other app.
 */
export const openExternalUrlOnce = async (
  value: string,
  fallbackUrl?: string,
  stableDedupeKey?: string,
): Promise<void> => {
  const url = normalizedUrl(value);
  if (!url) throw new Error('EXTERNAL_URL_UNAVAILABLE');
  const dedupeKey = normalizedUrl(stableDedupeKey || '') || url;

  if (recentOpens.getRemainingTTL(dedupeKey) > 0) return;
  return openFlights(dedupeKey, async () => {
    try {
      if (!/^https?:/i.test(url) && !(await Linking.canOpenURL(url))) {
        throw new Error('EXTERNAL_APP_UNAVAILABLE');
      }
      await Linking.openURL(url);
    } catch (error) {
      const fallback = normalizedUrl(fallbackUrl || '');
      if (!fallback || fallback === url) throw error;
      await Linking.openURL(fallback);
    }
    recentOpens.set(dedupeKey, true);
  });
};

/** Keeps a rapid double tap from opening two native share sheets. */
export const shareOnce = async (
  key: string,
  link: ShareLink,
  options?: ShareOptions,
): Promise<void> => {
  const stableKey = key.trim();
  if (!stableKey) throw new Error('SHARE_DESTINATION_UNAVAILABLE');
  const payload =
    Platform.OS === 'ios'
      ? link
      : {title: link.title, message: [link.message, link.url].join('\n')};
  return shareFlights(stableKey, async () => {
    await Share.share(payload, options);
  });
};
