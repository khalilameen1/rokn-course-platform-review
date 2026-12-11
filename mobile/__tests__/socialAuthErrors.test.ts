import {
  socialAuthFailureCode,
  socialAuthMessage,
} from '../src/services/socialAuthErrors';
import {learnerCopy} from '../src/constants/learnerCopy';

describe('social auth failure presentation', () => {
  it('preserves only the backend diagnostic code', () => {
    expect(
      socialAuthFailureCode({
        response: {
          status: 422,
          data: {
            code: 'social_login_pkce_mismatch',
            message: 'free-form provider response must stay private',
          },
        },
      }),
    ).toBe('SOCIAL_LOGIN_PKCE_MISMATCH');

    expect(
      socialAuthFailureCode({
        status: 410,
        data: {code: 'social_login_expired'},
      }),
    ).toBe('SOCIAL_LOGIN_EXPIRED');
  });

  it('distinguishes network and provider failures', () => {
    expect(socialAuthFailureCode({code: 'ERR_NETWORK'})).toBe(
      'NETWORK_UNAVAILABLE',
    );
    expect(socialAuthFailureCode({response: {status: 503, data: {}}})).toBe(
      'PROVIDER_UNAVAILABLE',
    );
    expect(socialAuthFailureCode({code: 'ETIMEDOUT'})).toBe('NETWORK_TIMEOUT');
    expect(socialAuthMessage('NETWORK_TIMEOUT')).toBe(
      `الاتصال بطيء\n${learnerCopy.retry}`,
    );
    expect(
      socialAuthFailureCode(new Error('SESSION_STORAGE_UNAVAILABLE_DEADLINE')),
    ).toBe('SESSION_STORAGE_UNAVAILABLE_DEADLINE');
    expect(socialAuthMessage('SESSION_STORAGE_UNAVAILABLE_DEADLINE')).toBe(
      'تعذّر حفظ تسجيل الدخول\nأغلق التطبيق وافتحه ثم حاول',
    );
  });

  it('keeps learner copy short and hides cancelled attempts', () => {
    expect(socialAuthMessage('LOGIN_CANCELLED')).toBe('');
    expect(socialAuthMessage('SOCIAL_LOGIN_EXPIRED')).toBe(
      `انتهت محاولة الدخول\n${learnerCopy.retry}`,
    );
    expect(socialAuthMessage('LOGIN_FAILED')).toBe(
      `لم يكتمل تسجيل الدخول\n${learnerCopy.retry}`,
    );
    expect(socialAuthMessage('LOGIN_BROWSER_UNAVAILABLE')).toBe(
      `تعذّر فتح صفحة الدخول\n${learnerCopy.retry}`,
    );
    expect(socialAuthMessage('SOCIAL_PROVIDER_UNAVAILABLE')).toBe(
      `تعذّر الوصول إلى الحساب\n${learnerCopy.retry}`,
    );
  });

  it('directs dashboard staff to their sign-in instead of asking them to retry', () => {
    const code = socialAuthFailureCode({
      status: 403,
      data: {code: 'staff_sign_in_required'},
    });
    expect(socialAuthMessage(code)).toBe(
      'لو بتدخل بحساب فريق ركن استخدم لوحة التحكم',
    );
  });
});
