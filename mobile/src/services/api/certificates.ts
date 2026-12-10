import certificateShelf from '../../config/contracts/certificate_shelf.json';
import {certificateHolderName} from '../../utils/certificateHolderName';
import {errorCode} from '../../utils/errorPayload';
import {publicRequest} from '../../constants/api';
import {
  trustedCertificateFileUrl,
  trustedCertificateVerificationUrl,
  trustedPortfolioShareUrl,
} from '../publicLinks';
import {
  accountScopedStorageKey,
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  getItem,
  saveItem,
  type AccountSessionBoundary,
} from '../accountStorage';
import {
  isApiRecord,
  isResourceListPayload,
  payload,
  responseEnvelope,
  resourceList,
} from './responseDecoding';

export type Certificate = {
  publicId: string;
  courseId: string;
  verificationUrl: string;
  certificateUrl?: string;
  certificatePdfUrl?: string;
  holderName: string;
  courseName: string;
  status: 'active' | 'pending' | 'revoked';
  retryScheduledAt?: string;
  pollAfterSeconds?: number;
  canRetry?: boolean;
  verificationLevel: 'completion' | 'reviewed_project';
  verificationLabel: string;
  certificateTextTemplateKey: string;
  certificateText: string;
  qrDestination: {
    type: 'certificate' | 'portfolio';
    url: string;
    title: string;
    hint: string;
  } | null;
};

export type CertificateInventory = {
  certificates: Certificate[];
  unavailableCourseIds: string[];
  remainingCourseIds?: string[];
};

const CERTIFICATES_CACHE_KEY = '@rokn/certificates-cache/v2';
const certificateCacheKey = (courseId?: string) =>
  courseId
    ? `${CERTIFICATES_CACHE_KEY}:course:${courseId}`
    : CERTIFICATES_CACHE_KEY;

type CertificatesCache = {
  version: 2;
  certificates: unknown[];
};

const isCachedCertificate = (value: unknown): value is Certificate => {
  if (!isApiRecord(value)) return false;
  const status = String(value.status || '');
  const verificationLevel = String(value.verificationLevel || '');
  const publicId = String(value.publicId || '').trim();
  const activeArtifactIsValid =
    status !== 'active' ||
    (Boolean(
      trustedCertificateFileUrl(value.certificateUrl, publicId, 'artifact'),
    ) &&
      Boolean(
        trustedCertificateFileUrl(
          value.certificatePdfUrl,
          publicId,
          'download',
        ),
      ));
  return (
    publicId.length > 0 &&
    /^\d+$/.test(String(value.courseId || '')) &&
    Boolean(
      trustedCertificateVerificationUrl(value.verificationUrl, publicId),
    ) &&
    activeArtifactIsValid &&
    ['active', 'pending', 'revoked'].includes(status) &&
    (value.retryScheduledAt === undefined ||
      (status === 'pending' &&
        typeof value.retryScheduledAt === 'string' &&
        Number.isFinite(Date.parse(value.retryScheduledAt)))) &&
    ['completion', 'reviewed_project'].includes(verificationLevel) &&
    typeof value.holderName === 'string' &&
    value.holderName.trim().length > 0 &&
    typeof value.courseName === 'string' &&
    value.courseName.trim().length > 0 &&
    typeof value.verificationLabel === 'string' &&
    value.verificationLabel.trim().length > 0 &&
    typeof value.certificateTextTemplateKey === 'string' &&
    value.certificateTextTemplateKey.trim().length > 0 &&
    typeof value.certificateText === 'string' &&
    value.certificateText.trim().length > 0 &&
    (value.qrDestination === null ||
      isQrDestination(value.qrDestination, publicId))
  );
};

const migrateLegacyCachedCertificate = (value: unknown): Certificate | null => {
  if (!isApiRecord(value) || 'qrDestination' in value) return null;
  const migrated = {
    ...value,
    // Cache v2 predates the server-owned destination. Its UI always used the
    // verification URL, but that would be wrong for a practical certificate.
    // Keep the credential available offline and hide only its QR until a
    // current response supplies the canonical destination. A current API
    // response missing qr_destination still fails in mapCertificate.
    qrDestination: null,
  };

  return isCachedCertificate(migrated) ? migrated : null;
};

export const getCachedCertificates = async (
  ownerBoundary?: AccountSessionBoundary,
  courseId?: string,
): Promise<Certificate[]> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(boundary);
  const key = await accountScopedStorageKey(
    certificateCacheKey(courseId),
    boundary,
  );
  assertAccountSessionBoundary(boundary);
  let cached = await getItem<Partial<CertificatesCache>>(key);
  assertAccountSessionBoundary(boundary);
  // An earlier visit to the full inventory may be the only offline copy.
  if (!cached && courseId) {
    const inventoryKey = await accountScopedStorageKey(
      CERTIFICATES_CACHE_KEY,
      boundary,
    );
    assertAccountSessionBoundary(boundary);
    cached = await getItem<Partial<CertificatesCache>>(inventoryKey);
  }
  assertAccountSessionBoundary(boundary);
  if (cached?.version !== 2 || !Array.isArray(cached.certificates)) {
    return [];
  }
  const certificates = cached.certificates.map(value =>
    isCachedCertificate(value) ? value : migrateLegacyCachedCertificate(value),
  );
  return certificates.every(
    (certificate): certificate is Certificate => certificate !== null,
  )
    ? certificates.filter(
        certificate => !courseId || certificate.courseId === courseId,
      )
    : [];
};

type CertificateDto = {
  public_id?: unknown;
  course_id?: unknown;
  holder_name?: unknown;
  course_name?: unknown;
  verification_url?: unknown;
  certificate_url?: unknown;
  certificate_pdf_url?: unknown;
  status?: unknown;
  retry_scheduled_at?: unknown;
  can_retry?: unknown;
  verification_level?: unknown;
  verification_label?: unknown;
  certificate_text_template_key?: unknown;
  certificate_text?: unknown;
  qr_destination?: unknown;
};

const mapQrDestination = (
  value: unknown,
  publicId: string,
): NonNullable<Certificate['qrDestination']> => {
  if (!isApiRecord(value)) {
    throw new Error('CERTIFICATE_QR_DESTINATION_INVALID');
  }
  const type = String(value.type || '');
  const url =
    type === 'portfolio'
      ? trustedPortfolioShareUrl(value.url)
      : type === 'certificate'
      ? trustedCertificateVerificationUrl(value.url, publicId)
      : null;
  const title = String(value.title || '').trim();
  const hint = String(value.hint || '').trim();
  if (!url || !title || !hint) {
    throw new Error('CERTIFICATE_QR_DESTINATION_INVALID');
  }

  return {
    type: type as NonNullable<Certificate['qrDestination']>['type'],
    url,
    title,
    hint,
  };
};

const isQrDestination = (value: unknown, publicId: string): boolean => {
  try {
    mapQrDestination(value, publicId);
    return true;
  } catch {
    return false;
  }
};

const mapCertificate = (value: unknown): Certificate => {
  if (!isApiRecord(value)) {
    throw new Error('CERTIFICATE_CONTRACT_INVALID');
  }
  const item = value as CertificateDto;
  const publicId = String(item.public_id ?? '').trim();
  if (!publicId) {
    throw new Error('CERTIFICATE_CONTRACT_INVALID');
  }
  const verificationUrl = trustedCertificateVerificationUrl(
    item.verification_url,
    publicId,
  );
  if (!verificationUrl) {
    throw new Error('CERTIFICATE_VERIFICATION_URL_INVALID');
  }
  const rawStatus = String(item.status || '').toLowerCase();
  if (!['active', 'pending', 'revoked'].includes(rawStatus)) {
    throw new Error('CERTIFICATE_STATUS_CONTRACT_INVALID');
  }
  const status = rawStatus as Certificate['status'];
  const retryScheduledAt =
    status === 'pending' &&
    typeof item.retry_scheduled_at === 'string' &&
    Number.isFinite(Date.parse(item.retry_scheduled_at))
      ? item.retry_scheduled_at
      : undefined;
  const rawVerification = String(item.verification_level || '').toLowerCase();
  if (!['completion', 'reviewed_project'].includes(rawVerification)) {
    throw new Error('CERTIFICATE_VERIFICATION_CONTRACT_INVALID');
  }
  const verificationLevel = rawVerification as Certificate['verificationLevel'];
  const certificateTextTemplateKey = String(
    item.certificate_text_template_key || '',
  ).trim();
  const certificateText = String(item.certificate_text || '').trim();
  const holderName = String(item.holder_name || '').trim();
  const courseName = String(item.course_name || '').trim();
  const courseId = String(item.course_id || '').trim();
  const verificationLabel = String(item.verification_label || '').trim();
  if (!certificateTextTemplateKey || !certificateText) {
    throw new Error('CERTIFICATE_TEXT_CONTRACT_INVALID');
  }
  if (
    !holderName ||
    !courseName ||
    !/^\d+$/.test(courseId) ||
    !verificationLabel
  ) {
    throw new Error('CERTIFICATE_IDENTITY_CONTRACT_INVALID');
  }
  const certificateUrl =
    status === 'active'
      ? trustedCertificateFileUrl(item.certificate_url, publicId, 'artifact')
      : '';
  const certificatePdfUrl =
    status === 'active'
      ? trustedCertificateFileUrl(
          item.certificate_pdf_url,
          publicId,
          'download',
        )
      : '';
  if (status === 'active' && (!certificateUrl || !certificatePdfUrl)) {
    throw new Error('CERTIFICATE_ARTIFACT_CONTRACT_INVALID');
  }
  const qrDestination =
    status === 'revoked' && item.qr_destination == null
      ? null
      : mapQrDestination(item.qr_destination, publicId);
  return {
    publicId,
    courseId,
    verificationUrl,
    certificateUrl: certificateUrl || undefined,
    certificatePdfUrl: certificatePdfUrl || undefined,
    holderName,
    courseName,
    status,
    ...(status === 'pending' && item.can_retry === true
      ? {canRetry: true}
      : {}),
    ...(retryScheduledAt ? {retryScheduledAt} : {}),
    verificationLevel,
    verificationLabel,
    certificateTextTemplateKey,
    certificateText,
    qrDestination,
  };
};

export const cacheCertificateInventory = async (
  boundary: AccountSessionBoundary,
  certificates: Certificate[],
  courseId?: string,
) => {
  const cacheKey = await accountScopedStorageKey(
    certificateCacheKey(courseId),
    boundary,
  );
  assertAccountSessionBoundary(boundary);
  await saveItem(cacheKey, {
    version: 2,
    certificates,
  } satisfies CertificatesCache).catch(() => undefined);
  assertAccountSessionBoundary(boundary);
};

export const getCertificates = async (
  ownerBoundary?: AccountSessionBoundary,
  courseId?: string,
  courseIds?: string[],
): Promise<CertificateInventory> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(boundary);
  const certificates: Certificate[] = [];
  const unavailableCourseIds: string[] = [];
  let remainingCourseIds: string[] | undefined;
  let page = 1;
  while (true) {
    const response = courseId
      ? await publicRequest.get('certificates', {params: {course_id: courseId}})
      : await publicRequest.get('certificates', {
          params: courseIds
            ? {course_ids: courseIds}
            : {page, per_page: 50, shelf: 1},
        });
    const data = payload<CertificateDto[] | {data?: CertificateDto[]}>(
      response,
    );
    assertAccountSessionBoundary(boundary);
    if (!isResourceListPayload(data)) {
      throw new Error('CERTIFICATES_CONTRACT_INVALID');
    }
    const list = resourceList<CertificateDto>(data);
    certificates.push(
      ...list
        .map(mapCertificate)
        .filter(certificate => !courseId || certificate.courseId === courseId),
    );
    const unavailable = responseEnvelope(response).unavailable_course_ids;
    unavailableCourseIds.push(
      ...(Array.isArray(unavailable)
        ? unavailable
            .map(value => String(value))
            .filter(
              value =>
                /^[1-9]\d*$/.test(value) && (!courseId || value === courseId),
            )
        : []),
    );
    assertAccountSessionBoundary(boundary);
    const envelope = responseEnvelope(response);
    if (Array.isArray(envelope.remaining_course_ids)) {
      if (
        !envelope.remaining_course_ids.every(id =>
          /^[1-9]\d*$/.test(String(id)),
        )
      ) {
        throw new Error('CERTIFICATES_CONTRACT_INVALID');
      }
      remainingCourseIds = envelope.remaining_course_ids.map(String);
      break;
    }
    const next = envelope.next_page;
    if (courseId || next == null) break;
    if (next !== page + 1) throw new Error('CERTIFICATES_CONTRACT_INVALID');
    page++;
  }
  if (courseIds) {
    const selected = new Set(courseIds);
    return {
      certificates: certificates.filter(item => selected.has(item.courseId)),
      unavailableCourseIds: unavailableCourseIds.filter(id => selected.has(id)),
    };
  }
  if (!courseId && remainingCourseIds?.length) {
    // Refresh the older pages this account already opened, in server order.
    const cached = await getCachedCertificates(boundary);
    const previous = new Set(cached.map(item => item.courseId));
    const refresh = remainingCourseIds.filter(id => previous.has(id));
    const size = certificateShelf.course_ids_per_request;
    for (let start = 0; start < refresh.length; start += size) {
      const refreshed = await getCertificates(
        boundary,
        undefined,
        refresh.slice(start, start + size),
      );
      certificates.push(...refreshed.certificates);
      unavailableCourseIds.push(...refreshed.unavailableCourseIds);
    }
    remainingCourseIds = remainingCourseIds.filter(id => !previous.has(id));
  }
  await cacheCertificateInventory(boundary, certificates, courseId);
  return {
    certificates,
    unavailableCourseIds,
    ...(remainingCourseIds ? {remainingCourseIds} : {}),
  };
};

const certificateStatusPath = (courseId: string) => {
  const normalizedCourseId = String(courseId).trim();
  if (!/^\d+$/.test(normalizedCourseId)) {
    throw new Error('INVALID_CERTIFICATE_COURSE_ID');
  }

  return `certificates/${normalizedCourseId}`;
};

const readCertificateResponse = (response: unknown, courseId: string) => {
  const envelope = responseEnvelope(response);
  const responseStatus = Number(
    (isApiRecord(response) ? response.status : undefined) ??
      envelope.status ??
      0,
  );
  const pending =
    responseStatus === 202 &&
    envelope.success === true &&
    envelope.code === 'certificate_generating';
  const data = payload<unknown>(response);
  // Older API deployments acknowledged the reservation without the resource.
  if (
    pending &&
    (data === null || (isApiRecord(data) && data.certificate === undefined))
  )
    return null;
  const certificate = mapCertificate(
    pending && isApiRecord(data) ? data.certificate : data,
  );
  if (
    certificate.courseId !== courseId.trim() ||
    certificate.status !== (pending ? 'pending' : 'active')
  ) {
    throw new Error('CERTIFICATE_STATUS_CONTRACT_INVALID');
  }
  if (pending && isApiRecord(data)) {
    const seconds = Number(data.poll_after_seconds);
    if (Number.isSafeInteger(seconds) && seconds >= 3) {
      certificate.pollAfterSeconds = seconds;
    }
  }

  return certificate;
};

export const getCertificateStatus = async (
  boundary: AccountSessionBoundary,
  courseId: string,
): Promise<Certificate | 'revoked' | 'unavailable' | 'not_issued' | null> => {
  assertAccountSessionBoundary(boundary);
  try {
    const response = await publicRequest.get(certificateStatusPath(courseId));
    assertAccountSessionBoundary(boundary);
    return readCertificateResponse(response, courseId);
  } catch (error) {
    assertAccountSessionBoundary(boundary);
    switch (errorCode(error)) {
      case 'certificate_revoked':
        return 'revoked';
      case 'certificate_snapshot_invalid':
      case 'certificate_recovery_unavailable':
        return 'unavailable';
      case 'certificate_not_issued':
        return 'not_issued';
      default:
        throw error;
    }
  }
};

const submitCertificateRequest = async (
  courseId: string,
  holderName?: string,
  ownerBoundary?: AccountSessionBoundary,
): Promise<Certificate | null> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(boundary);
  const endpoint = `${certificateStatusPath(courseId)}/issue`;
  const response = holderName
    ? await publicRequest.post(endpoint, {holder_name: holderName})
    : await publicRequest.post(endpoint);
  assertAccountSessionBoundary(boundary);
  return readCertificateResponse(response, courseId);
};

export const issueCertificate = async (
  courseId: string,
  holderName: string,
  ownerBoundary?: AccountSessionBoundary,
): Promise<Certificate | null> => {
  const normalizedHolderName = certificateHolderName(holderName);
  if (!normalizedHolderName) {
    throw new Error('INVALID_CERTIFICATE_HOLDER_NAME');
  }
  return submitCertificateRequest(
    courseId,
    normalizedHolderName,
    ownerBoundary,
  );
};

/** Re-enqueue only an already-reserved immutable credential. */
export const recoverCertificate = async (
  courseId: string,
  ownerBoundary?: AccountSessionBoundary,
): Promise<Certificate | null> =>
  submitCertificateRequest(courseId, undefined, ownerBoundary);
