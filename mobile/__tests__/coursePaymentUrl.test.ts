jest.mock('../src/constants/apiBaseUrl', () => ({
  roknApiUrl: 'https://rokn.app/api/v1/',
}));

describe('course payment URL', () => {
  const payment = `https://rokn.app/course-payment/aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa?order=12&expires=1900000000&signature=${'a'.repeat(
    64,
  )}`;

  it('accepts only a signed course URL on the configured Rokn origin', () => {
    const {isCoursePaymentUrl} = require('../src/services/coursePaymentUrl');
    expect(isCoursePaymentUrl(payment)).toBe(true);
    for (const invalid of [
      payment.replace('rokn.app', 'rokn.app.evil.example'),
      payment.replace('https:', 'http:'),
      payment.replace('course-payment/', 'recharge/'),
      payment.replace('expires=1900000000&', ''),
      payment.replace('signature=', 'token='),
      payment.replace('rokn.app/', 'learner:password@rokn.app/'),
      `${payment}#fragment`,
      'https://checkout.kashier.io/',
    ])
      expect(isCoursePaymentUrl(invalid)).toBe(false);
  });
});
