import catalogueSearch from '../config/contracts/catalogue_search.json';
import {cleanUnicodeText, normalizeArabicDigits, truncateToCodePointLimit} from './unicodeText';

/** The same visible Arabic equivalence contract used by the backend index. */
export const normalizeText = (text: string): string =>
  normalizeArabicDigits(cleanUnicodeText(text, false).normalize('NFKC'))
    .toLowerCase()
    .replace(/[\u064B-\u065F\u0670\u06D6-\u06ED]/g, '')
    .replace(/[أإآٱٲٳٵ]/g, 'ا')
    .replace(/[ىیېۍے]/g, 'ي')
    .replace(/ؤ/g, 'و')
    .replace(/ئ/g, 'ي')
    .replace(/[ةۀہھ]/g, 'ه')
    .replace(/ک/g, 'ك')
    .replace(/ـ/g, '')
    .replace(/[^\p{Script=Arabic}\p{L}\p{N}]+/gu, ' ')
    .replace(/\s+/g, ' ')
    .trim();

export const catalogueSearchTerm = (text: string): string =>
  truncateToCodePointLimit(normalizeText(text), catalogueSearch.max_characters).trimEnd();
