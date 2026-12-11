import {
  friendlyNetworkMessage,
  networkFailureKind,
  retryableReadTransportFailure,
  transientReadFailureAllowsCache,
} from '../src/services/networkExperience';
import fs from 'fs';
import path from 'path';

describe('startup network failure classification', () => {
  it('distinguishes an origin wake-up from an incompatible API payload', () => {
    const maintenance = {status: 503};
    const contract = new Error('COURSE_CATALOGUE_CONTRACT_INVALID');

    expect(networkFailureKind(maintenance)).toBe('maintenance');
    // Rokn sends 503 for maintenance with a long Retry-After; a blind replay
    // only adds load. The API client replays it only on short guidance.
    expect(retryableReadTransportFailure(maintenance)).toBe(false);
    expect(transientReadFailureAllowsCache(maintenance)).toBe(true);
    expect(friendlyNetworkMessage(maintenance, 'كورساتك')).toBe(
      'الخدمة مشغولة الآن\nحاول فتح كورساتك بعد لحظات',
    );
    expect(friendlyNetworkMessage({code: 'ENETUNREACH'}, 'كورساتك')).toBe(
      'لا يوجد اتصال الآن\nتحقق من الإنترنت ثم افتح كورساتك مرة أخرى',
    );
    expect(networkFailureKind(contract)).toBe('contract');
    expect(transientReadFailureAllowsCache(contract)).toBe(false);
    expect(friendlyNetworkMessage(contract, 'الكورسات')).toContain(
      'تعذّر قراءة الكورسات',
    );
  });

  it('normalizes nested transport errors and silent account-boundary cancellation', () => {
    expect(
      networkFailureKind({
        response: {status: 503, data: {code: 'origin_waking'}},
      }),
    ).toBe('maintenance');
    expect(networkFailureKind({status: 408})).toBe('timeout');
    expect(networkFailureKind({code: 'ENETUNREACH'})).toBe('offline');
    expect(
      networkFailureKind({
        response: {
          status: 422,
          data: {message: 'timeout must be a positive integer'},
        },
      }),
    ).toBe('validation');
    expect(
      networkFailureKind(new Error('ACCOUNT_CHANGED_DURING_REQUEST')),
    ).toBe('cancelled');
    expect(networkFailureKind({code: 'ACCOUNT_SESSION_CHANGED'})).toBe('cancelled');
    expect(
      networkFailureKind(new Error('old ACCOUNT_SESSION_CHANGED operation')),
    ).toBe('cancelled');
    expect(
      networkFailureKind({status: 503, data: {code: 'NOT_ACCOUNT_SESSION_CHANGED'}}),
    ).toBe('maintenance');
    expect(
      friendlyNetworkMessage(
        new Error('ACCOUNT_CHANGED_DURING_REQUEST'),
        'الكورسات',
      ),
    ).toBe('');
  });

  it('never conceals an invalid endpoint contract behind a server cache fallback', () => {
    const invalidContract = {
      response: {
        status: 500,
        data: {code: 'COURSE_CATALOGUE_CONTRACT_INVALID'},
      },
    };

    expect(networkFailureKind(invalidContract)).toBe('contract');
    expect(transientReadFailureAllowsCache(invalidContract)).toBe(false);
    expect(retryableReadTransportFailure(invalidContract)).toBe(false);
    expect(retryableReadTransportFailure({status: 500})).toBe(false);
    expect(retryableReadTransportFailure({status: 502})).toBe(true);
    expect(retryableReadTransportFailure({status: 429})).toBe(false);
    expect(transientReadFailureAllowsCache({status: 429})).toBe(true);
  });

  it('never invents provider actions when discovery has no valid contract', () => {
    const shell = fs.readFileSync(
      path.resolve(__dirname, '../src/components/auth/SocialAuthShell.tsx'),
      'utf8',
    );
    const view = fs.readFileSync(
      path.resolve(__dirname, '../src/components/auth/SocialAuthView.tsx'),
      'utf8',
    );

    expect(shell).toContain("phase: 'discovery_failed'");
    expect(shell).toContain('failureCode: socialAuthFailureCode(error)');
    expect(shell).toContain('authMethods?.providers.includes(provider)');
    expect(view).toContain('providerDefinitions.find');
    expect(view).toContain('{learnerCopy.retry}');
  });
});
