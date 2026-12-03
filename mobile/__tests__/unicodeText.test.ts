import {certificateHolderName} from '../src/utils/certificateHolderName';
import {truncateGraphemes} from '../src/utils/unicodeText';

describe('truncateGraphemes without Intl.Segmenter', () => {
  const original = Object.getOwnPropertyDescriptor(Intl, 'Segmenter');

  beforeAll(() => {
    Object.defineProperty(Intl, 'Segmenter', {configurable: true, value: undefined});
  });

  afterAll(() => {
    if (original) Object.defineProperty(Intl, 'Segmenter', original);
    else Reflect.deleteProperty(Intl, 'Segmenter');
  });

  it.each([
    ['Arabic letter with shadda and vowel', 'مِّي', 1, 'مِّ'],
    ['Arabic number sign and digit', '\u0600١٢', 1, '\u0600١'],
    ['family emoji', 'س👨‍👩‍👧‍👦م', 2, 'س👨‍👩‍👧‍👦'],
    ['emoji with skin tone', '👍🏽س', 1, '👍🏽'],
    ['consecutive flag emoji', '🇪🇬🇸🇦', 1, '🇪🇬'],
    ['CRLF at the limit', 'س\r\nم', 2, 'س\r\n'],
    ['LF at the limit', 'س\nم', 2, 'س\n'],
    ['zero limit', 'رُكن', 0, ''],
    ['empty input', '', 2, ''],
    ['input shorter than limit', 'رُكن', 10, 'رُكن'],
  ] as const)('%s', (_label, value, maximum, expected) => {
    expect(truncateGraphemes(value, maximum)).toBe(expected);
  });
});

it('accepts a pasted three-part Arabic certificate name with direction marks', () => {
  expect(certificateHolderName('أحمد\u200f حسن\u00a0علي')).toBe('أحمد حسن علي');
  expect(certificateHolderName('أحمد\u200f حسن')).toBe('');
});
