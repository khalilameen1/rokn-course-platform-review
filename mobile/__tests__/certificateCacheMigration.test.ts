const mockGetItem = jest.fn();

jest.mock('../src/services/accountStorage', () => ({
  accountScopedStorageKey: async (key: string, boundary: {scope: string}) =>
    `${key}:${boundary.scope}`,
  assertAccountSessionBoundary: jest.fn(),
  captureAccountSessionBoundary: jest.fn(async () => ({
    epoch: 1,
    scope: 'account-a',
  })),
  getItem: (...args: unknown[]) => mockGetItem(...args),
  saveItem: jest.fn(async () => true),
}));
jest.mock('../src/constants/api', () => ({
  publicRequest: {get: jest.fn(), post: jest.fn()},
}));

import {publicRequest} from '../src/constants/api';
import {saveItem} from '../src/services/accountStorage';
import {
  getCachedCertificates,
  getCertificates,
  getCertificateStatus,
} from '../src/services/api/certificates';

const legacyCertificate = {
  publicId: '11111111-1111-4111-8111-111111111111',
  courseId: '52',
  verificationUrl: 'https://rokn.app/c/11111111-1111-4111-8111-111111111111',
  certificateUrl:
    'https://rokn.app/c/11111111-1111-4111-8111-111111111111/artifact',
  certificatePdfUrl:
    'https://rokn.app/c/11111111-1111-4111-8111-111111111111/download',
  holderName: 'طالب ركن',
  courseName: 'كورس قديم',
  status: 'active',
  verificationLevel: 'completion',
  verificationLabel: 'إتمام الكورس',
  certificateTextTemplateKey: 'applied',
  certificateText: 'تقديرًا لإتمام الدراسة والتطبيق في كورس',
};

describe('certificate cache QR migration', () => {
  it('reads the valid certificate and the affected course identity from the same response', async () => {
    jest.mocked(publicRequest.get).mockResolvedValueOnce({
      data: {
        data: [{
          public_id: legacyCertificate.publicId,
          course_id: 52,
          verification_url: legacyCertificate.verificationUrl,
          certificate_url: legacyCertificate.certificateUrl,
          certificate_pdf_url: legacyCertificate.certificatePdfUrl,
          holder_name: legacyCertificate.holderName,
          course_name: legacyCertificate.courseName,
          status: 'active',
          verification_level: 'completion',
          verification_label: legacyCertificate.verificationLabel,
          certificate_text_template_key: legacyCertificate.certificateTextTemplateKey,
          certificate_text: legacyCertificate.certificateText,
          qr_destination: {
            type: 'certificate',
            url: legacyCertificate.verificationUrl,
            title: 'تحقق من الشهادة',
            hint: 'امسح الرمز',
          },
        }],
        unavailable_course_ids: [71],
      },
    });

    await expect(getCertificates()).resolves.toMatchObject({
      certificates: [{courseId: '52', status: 'active'}],
      unavailableCourseIds: ['71'],
    });
  });

  it('blocks a second issue for credentials outside the first page without loading them', async () => {
    (publicRequest.get as jest.Mock).mockResolvedValue({
      data: {data: [], unavailable_course_ids: [], remaining_course_ids: [72, 73]},
    });
    await expect(getCertificates()).resolves.toMatchObject({
      certificates: [], remainingCourseIds: ['72', '73'],
    });
    expect(publicRequest.get).toHaveBeenCalledWith('certificates', {params: {page: 1, per_page: 50, shelf: 1}});
  });

  it('rechecks previously opened older credentials before replacing the shelf cache', async () => {
    mockGetItem.mockResolvedValueOnce({version: 2, certificates: [legacyCertificate]});
    jest.mocked(publicRequest.get)
      .mockResolvedValueOnce({data: {data: [], remaining_course_ids: [52, 72]}})
      .mockResolvedValueOnce({data: {data: [], unavailable_course_ids: [52]}});
    const result = await getCertificates();
    expect(publicRequest.get).toHaveBeenLastCalledWith('certificates', {params: {course_ids: ['52']}});
    expect(result).toEqual({certificates: [], remainingCourseIds: ['72'], unavailableCourseIds: ['52']});
    expect(saveItem).toHaveBeenLastCalledWith(expect.any(String), {version: 2, certificates: []});
  });

  it('preserves the offline inventory when an earlier page cannot be revalidated', async () => {
    mockGetItem.mockResolvedValueOnce({version: 2, certificates: [legacyCertificate]});
    jest.mocked(saveItem).mockClear();
    jest.mocked(publicRequest.get)
      .mockResolvedValueOnce({data: {data: [], remaining_course_ids: [52, 72]}})
      .mockRejectedValueOnce(new Error('offline'));
    await expect(getCertificates()).rejects.toThrow('offline');
    expect(saveItem).not.toHaveBeenCalled();
  });

  it('keeps a valid legacy certificate offline while hiding its unknown QR', async () => {
    mockGetItem.mockResolvedValue({
      version: 2,
      certificates: [legacyCertificate],
    });

    await expect(
      getCachedCertificates({epoch: 1, scope: 'account-a'}),
    ).resolves.toEqual([
      expect.objectContaining({
        qrDestination: null,
      }),
    ]);
  });

  it('preserves the full inventory cache when a course-scoped response arrives', async () => {
    jest.mocked(saveItem).mockClear();
    jest.mocked(publicRequest.get).mockResolvedValueOnce({
      data: {data: [], unavailable_course_ids: [52, 71]},
    });

    await expect(getCertificates(undefined, '52')).resolves.toEqual({
      certificates: [],
      unavailableCourseIds: ['52'],
    });
    expect(publicRequest.get).toHaveBeenLastCalledWith('certificates', {
      params: {course_id: '52'},
    });
    expect(saveItem).toHaveBeenCalledWith(
      '@rokn/certificates-cache/v2:course:52:account-a',
      {version: 2, certificates: []},
    );
  });

  it('finds the requested course in the legacy inventory when its own cache is absent', async () => {
    mockGetItem
      .mockResolvedValueOnce(null)
      .mockResolvedValueOnce({
        version: 2,
        certificates: [legacyCertificate, {...legacyCertificate, courseId: '71'}],
      });

    await expect(
      getCachedCertificates({epoch: 1, scope: 'account-a'}, '52'),
    ).resolves.toEqual([expect.objectContaining({courseId: '52'})]);
  });

  it('does not hide a malformed current destination behind the legacy fallback', async () => {
    mockGetItem.mockResolvedValue({
      version: 2,
      certificates: [
        {...legacyCertificate, qrDestination: {type: 'portfolio', url: ''}},
      ],
    });

    await expect(
      getCachedCertificates({epoch: 1, scope: 'account-a'}),
    ).resolves.toEqual([]);
  });
});

describe('certificate status failures', () => {
  it.each(['certificate_snapshot_invalid', 'certificate_recovery_unavailable'])(
    'marks %s unavailable instead of waiting for generation',
    async code => {
      jest.mocked(publicRequest.get).mockRejectedValueOnce({
        response: {status: 409, data: {code}},
      });
      await expect(
        getCertificateStatus({epoch: 1, scope: 'account-a'}, '52'),
      ).resolves.toBe('unavailable');
    },
  );
});
