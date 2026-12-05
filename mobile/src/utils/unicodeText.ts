import {splitGraphemes} from 'unicode-segmenter/grapheme';

const DIRECTIONAL_AND_INVISIBLE_CONTROLS =
  /[\u00AD\u034F\u061C\u180E\u200B\u200E\u200F\u202A-\u202E\u2060\u2066-\u2069\uFEFF\uFFFC]/g;
/* eslint-disable no-control-regex -- these are the exact unsafe C0 ranges */
const UNSAFE_CONTROLS = new RegExp(
  '[\\u0000-\\u0008\\u000B\\u000C\\u000E-\\u001F\\u007F]',
  'g',
);
/* eslint-enable no-control-regex */
const ARABIC_DIGITS: Record<string, string> = {
  '٠': '0',
  '١': '1',
  '٢': '2',
  '٣': '3',
  '٤': '4',
  '٥': '5',
  '٦': '6',
  '٧': '7',
  '٨': '8',
  '٩': '9',
  '۰': '0',
  '۱': '1',
  '۲': '2',
  '۳': '3',
  '۴': '4',
  '۵': '5',
  '۶': '6',
  '۷': '7',
  '۸': '8',
  '۹': '9',
};

export const normalizeArabicDigits = (value: string): string =>
  value.replace(/[٠-٩۰-۹]/g, digit => ARABIC_DIGITS[digit] ?? digit);

const normalizeForm = (value: string, form: 'NFC' | 'NFKC') => {
  try {
    return value.normalize(form);
  } catch {
    return value;
  }
};

export const cleanUnicodeText = (
  value: unknown,
  multiline = true,
): string => {
  let text = normalizeForm(String(value ?? ''), 'NFC')
    .replace(DIRECTIONAL_AND_INVISIBLE_CONTROLS, '')
    .replace(UNSAFE_CONTROLS, '')
    .replace(/\r\n?/g, '\n')
    .replace(/[\u2028\u2029]/g, '\n')
    .replace(/[\u00A0\u2000-\u200A\u202F\u205F\u3000]/g, ' ');

  if (!multiline) return text.replace(/\s+/g, ' ').trim();
  return text.trim();
};

export const normalizeHumanIdentifier = (value: unknown): string =>
  normalizeArabicDigits(normalizeForm(String(value ?? ''), 'NFKC'))
    .replace(DIRECTIONAL_AND_INVISIBLE_CONTROLS, '')
    .replace(UNSAFE_CONTROLS, '')
    .replace(/\s+/g, '')
    .toUpperCase();

type SegmenterLike = {
  segment(input: string): Iterable<{segment: string}>;
};

export const truncateGraphemes = (value: string, maximum: number): string => {
  if (maximum <= 0 || !value) return '';
  const IntlWithSegmenter = Intl as typeof Intl & {
    Segmenter?: new (
      locale?: string | string[],
      options?: {granularity: 'grapheme'},
    ) => SegmenterLike;
  };
  if (IntlWithSegmenter.Segmenter) {
    try {
      const segments = new IntlWithSegmenter.Segmenter(undefined, {
        granularity: 'grapheme',
      });
      return Array.from(segments.segment(value), item => item.segment)
        .slice(0, maximum)
        .join('');
    } catch {
      // Older Hermes builds may expose Intl without Segmenter data.
    }
  }

  let count = 0;
  let end = 0;
  for (const grapheme of splitGraphemes(value)) {
    end += grapheme.length;
    if (++count >= maximum) break;
  }
  return value.slice(0, end);
};

// Laravel counts code points while a displayed grapheme can contain several.
export const truncateToCodePointLimit = (
  text: string,
  maximum: number,
): string => {
  if (text.length <= maximum) return text;
  let remaining = maximum;
  let end = 0;
  for (const grapheme of splitGraphemes(text)) {
    remaining -= Array.from(grapheme).length;
    if (remaining < 0) break;
    end += grapheme.length;
  }
  return text.slice(0, end);
};

export const safeFilenameStem = (value: unknown, maximum = 80): string =>
  truncateGraphemes(
    cleanUnicodeText(value, false)
      .replace(/[\\/:*?"<>|.]+/g, ' ')
      .replace(/\s+/g, '-')
      .replace(/^-+|-+$/g, ''),
    maximum,
  );
