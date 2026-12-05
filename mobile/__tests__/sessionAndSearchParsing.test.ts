jest.mock('@react-native-async-storage/async-storage', () => ({
  getItem: jest.fn(),
  setItem: jest.fn(),
  removeItem: jest.fn(),
  clear: jest.fn(),
}));

import {extractApiToken, extractUserProfile} from '../src/services/accountStorage';
import {catalogueSearchTerm, normalizeText} from '../src/utils/searchText';

describe('canonical secure session', () => {
  it('reads the top-level API token', () => {
    expect(extractApiToken({api_token: ' direct-token '})).toBe(
      'direct-token',
    );
  });

  it.each([
    {data: {api_token: 'nested-token'}},
    {data: {data: {api_token: 'deep-token'}}},
    {user: {api_token: 'user-token'}},
    {api_token: '  '},
  ])('rejects non-canonical or empty token shapes', input => {
    expect(extractApiToken(input)).toBeNull();
  });

  it('reads the top-level user profile', () => {
    const user = {id: 17, name: 'Rokn learner'};
    expect(extractUserProfile({user})).toEqual(user);
  });
});

describe('search normalization', () => {
  it('keeps a supplementary letter at the last API character and drops the next one', () => {
    const prefix = 'س'.repeat(119);
    expect(catalogueSearchTerm(prefix + '𐑀س')).toBe(prefix + '𐑀');
  });

  it('drops a whole grapheme when its code points would exceed the API limit', () => {
    const prefix = 'س'.repeat(119);
    expect(catalogueSearchTerm(prefix + '\u1100\u1100')).toBe(prefix);
  });

  it('normalizes every Arabic digit occurrence for consistent matching', () => {
    expect(normalizeText('كورس ٢٠٢٦ خطوة ٣٠')).toBe('كورس 2026 خطوه 30');
  });
});
