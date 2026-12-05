import limits from '../config/contracts/certificate_holder_name.json';
import {cleanUnicodeText} from './unicodeText';

export const CERTIFICATE_NAME_MAX_LENGTH = limits.max_length;

const arabicNamePart = /^(?:(?=\p{L})\p{Script=Arabic}\p{M}*)+$/u;

export function certificateHolderName(input: string): string {
  const name = cleanUnicodeText(input, false);
  const parts = name.split(' ');
  return Array.from(name).length <= CERTIFICATE_NAME_MAX_LENGTH &&
    parts.length >= 3 &&
    parts.every(part => arabicNamePart.test(part.replace(/ـ/g, '')))
    ? name
    : '';
}
