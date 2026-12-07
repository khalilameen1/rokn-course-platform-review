/**
 * Provider callbacks use URI encoding, where a literal plus stays a plus.
 * Validate percent escapes before URLSearchParams applies forgiving decoding.
 */
export const strictCallbackParams = (query: string): URLSearchParams => {
  decodeURIComponent(query);
  return new URLSearchParams(`?${query.replace(/\+/g, '%2B')}`);
};

export const callbackQueryValue = (url: string, key: string): string | null => {
  const query = url.split('?')[1]?.split('#')[0] || '';
  for (const pair of query.split('&')) {
    try {
      const separator = pair.indexOf('=');
      const rawKey = separator === -1 ? pair : pair.slice(0, separator);
      if (decodeURIComponent(rawKey) === key)
        return strictCallbackParams(pair).get(key);
    } catch {
      return null;
    }
  }
  return null;
};
