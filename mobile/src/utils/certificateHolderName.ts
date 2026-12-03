const arabicNamePart = /^(?:(?=\p{L})\p{Script=Arabic}\p{M}*)+$/u;

export function certificateHolderName(input: string): string {
  const name = input.trim().replace(/\s+/g, ' ');
  const parts = name.split(' ');
  return Array.from(name).length <= 120 &&
    parts.length >= 3 &&
    parts.every(part => arabicNamePart.test(part.replace(/ـ/g, '')))
    ? name
    : '';
}
