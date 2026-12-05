import {requireNonNegativeNumber} from '../src/services/api/responseDecoding';

describe('amounts received from the API', () => {
  it.each([true, false, [], null, ' ', -1])('rejects %p as a price', value => {
    expect(() => requireNonNegativeNumber(value, 'PRICE')).toThrow(
      'API_CONTRACT_INVALID_PRICE',
    );
  });

  it.each([
    [0, 0],
    ['11.11', 11.11],
  ])('reads %p', (input, expected) => {
    expect(requireNonNegativeNumber(input, 'PRICE')).toBe(expected);
  });
});
