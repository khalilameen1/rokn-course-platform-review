import {useFocusEffect, useIsFocused} from '@react-navigation/native';
import {useCallback, useEffect, useId, useRef, useState} from 'react';
import {Alert} from 'react-native';
import {queryClient} from '../../../services/query/queryClient';
import {useInfiniteQuery} from '@tanstack/react-query';
import {useSelector} from 'react-redux';
import {
  getCertificates,
  getCachedCertificates,
  cacheCertificateInventory,
  getLearningCourses,
  hasSession,
  issueCertificate,
  recoverCertificate,
  type Certificate as CertificateDto,
  type CertificateInventory,
  type CourseProgress,
} from '../../../services/roknApi';
import {openExternalUrlOnce, shareOnce} from '../../../services/systemActions';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  extractUserProfile,
  sessionIdentityKey,
} from '../../../services/accountStorage';
import type {RootState} from '../../../store/store';
import certificateShelf from '../../../config/contracts/certificate_shelf.json';
import {certificateHolderName} from '../../../utils/certificateHolderName';
import {learnerErrorMessage} from '../../../utils/errorPayload';
import {openCourseAttachment} from '../../../components/VideoPlayer/attachmentActions';
import {useAttachmentDownloadCancellation} from '../../../components/VideoPlayer/attachmentDownloadNotice';
import type {CourseAttachment} from '../../../components/VideoPlayer/types';
import {useAppForegroundState} from '../../../hooks/useAppActiveState';
import {settleWithin} from '../../../utils/settleWithin';
import {learnerCopy} from '../../../constants/learnerCopy';
import {remainingServerMilliseconds} from '../../../utils/serverClock';

type CertificateMutationFlight = {
  presentation: number;
  dispatched: boolean;
};

const isCertificatePreparing = (certificate: CertificateDto) =>
  certificate.status === 'pending' && !certificate.retryScheduledAt;

/** A course-scoped caller must key its controller by account + course. */
export function useCertificatesController(
  resolvedDisplayName?: string,
  courseId?: string,
) {
  const cancellationForAttachment = useAttachmentDownloadCancellation();
  const screenFocused = useIsFocused();
  const appIsActive = useAppForegroundState();
  const storedUser = useSelector((state: RootState) => state.auth.userData);
  const user = extractUserProfile(storedUser);
  const displayName = resolvedDisplayName || user?.name || '';
  const identityKey = sessionIdentityKey(storedUser);
  const [loading, setLoading] = useState(true);
  const [eligibilityLoading, setEligibilityLoading] = useState(true);
  const [loadError, setLoadError] = useState('');
  const [certificatePending, setCertificatePending] = useState(false);
  const [selectedId, setSelectedId] = useState<string | null>(null);
  const [certificates, setCertificates] = useState<CertificateDto[]>([]);
  const [unavailableCertificateCount, setUnavailableCertificateCount] = useState(0);
  const [readyCourses, setReadyCourses] = useState<CourseProgress[]>([]);
  const shelfId = useId();
  const [shelf, setShelf] = useState<{
    owner: string;
    generation: number;
    ids: string[];
  } | null>(null);
  const [grantCourses, setGrantCourses] = useState<CourseProgress[]>([]);
  const [selectedGrantId, setSelectedGrantId] = useState<string | null>(null);
  const [serverSession, setServerSession] = useState<boolean | null>(null);
  const [issueCourseId, setIssueCourseId] = useState<string | null>(null);
  const [issueName, setIssueName] = useState('');
  const [issuing, setIssuing] = useState(false);
  const loadGeneration = useRef(0);
  const issueFlight = useRef<CertificateMutationFlight | null>(null);
  const presentationGeneration = useRef(0);
  // Null until a fresh inventory confirms which artifacts can be retried.
  const retryableArtifacts = useRef<Map<string, string> | null>(null);
  const eligibilityReadReady = useRef(false);
  const certificateReadSettled = useRef(false);
  const pendingPollAttempts = useRef(0);
  const acceptedIssueCourseIds = useRef(new Set<string>());
  const identityOwnerRef = useRef(identityKey);
  const activeIdentityRef = useRef(identityKey);
  const presentationActiveRef = useRef(screenFocused && appIsActive);
  const mountedRef = useRef(true);
  activeIdentityRef.current = identityKey;
  presentationActiveRef.current = screenFocused && appIsActive;

  const ownsIdentity = useCallback(
    (expectedIdentity: string) =>
      mountedRef.current &&
      activeIdentityRef.current === expectedIdentity &&
      identityOwnerRef.current === expectedIdentity,
    [],
  );
  const ownsPresentation = useCallback(
    (expectedIdentity: string) =>
      ownsIdentity(expectedIdentity) && presentationActiveRef.current,
    [ownsIdentity],
  );
  const ownsFlight = useCallback(
    (flight: CertificateMutationFlight, expectedIdentity: string) =>
      ownsIdentity(expectedIdentity) && issueFlight.current === flight,
    [ownsIdentity],
  );
  const ownsIssue = useCallback(
    (flight: CertificateMutationFlight, expectedIdentity: string) =>
      ownsFlight(flight, expectedIdentity) &&
      ownsPresentation(expectedIdentity) &&
      presentationGeneration.current === flight.presentation,
    [ownsFlight, ownsPresentation],
  );

  useEffect(() => {
    mountedRef.current = true;
    return () => {
      mountedRef.current = false;
      loadGeneration.current += 1;
      retryableArtifacts.current = null;
      eligibilityReadReady.current = false;
      certificateReadSettled.current = false;
      issueFlight.current = null;
    };
  }, []);

  useEffect(() => {
    loadGeneration.current += 1;
    retryableArtifacts.current = null;
    eligibilityReadReady.current = false;
    certificateReadSettled.current = false;
    issueFlight.current = null;
    pendingPollAttempts.current = 0;
    acceptedIssueCourseIds.current.clear();
    setLoading(true);
    setEligibilityLoading(true);
    setLoadError('');
    setCertificatePending(false);
    setSelectedId(null);
    setCertificates([]);
    setUnavailableCertificateCount(0);
    setReadyCourses([]);
    setGrantCourses([]);
    setSelectedGrantId(null);
    setServerSession(null);
    setIssueCourseId(null);
    setIssueName('');
    setIssuing(false);
    identityOwnerRef.current = identityKey;
  }, [identityKey]);

  useEffect(() => {
    setShelf(null);
  }, [courseId, identityKey]);

  const loadCertificates = useCallback(async () => {
    if (!ownsPresentation(identityKey)) return;
    const generation = ++loadGeneration.current;
    retryableArtifacts.current = null;
    eligibilityReadReady.current = false;
    certificateReadSettled.current = false;
    const isCurrent = () =>
      loadGeneration.current === generation && ownsPresentation(identityKey);
    setLoading(true);
    setEligibilityLoading(true);
    setLoadError('');
    let learningStarted = false;
    if (acceptedIssueCourseIds.current.size > 0) setCertificatePending(true);
    try {
      const boundary = await captureAccountSessionBoundary();
      assertAccountSessionBoundary(boundary);
      if (!isCurrent()) return;
      const sessionAvailable = await hasSession();
      assertAccountSessionBoundary(boundary);
      if (!isCurrent()) return;
      if (isCurrent()) setServerSession(sessionAvailable);
      if (sessionAvailable) {
        const certificatesFlight = getCertificates(boundary, courseId);
        let certificatesResult: PromiseSettledResult<CertificateInventory> | null =
          null;
        let learningResult: PromiseSettledResult<CourseProgress[]> | null =
          null;
        let remoteCertificates: CertificateDto[] = [];
        const unavailable = new Set<string>();
        const deferredIssued = new Set<string>();
        const publishReadError = () => {
          if (!isCurrent()) return;
          if (
            certificatesResult?.status === 'rejected' &&
            learningResult?.status === 'rejected'
          ) {
            setLoadError('تعذّر التحقق من شهاداتك الآن\nشهاداتك محفوظة');
          } else if (
            certificatesResult?.status === 'rejected' ||
            learningResult?.status === 'rejected'
          ) {
            setLoadError('نعرض المتاح الآن وسنحدّث الباقي عند عودة الاتصال');
          }
        };
        const publishEligibility = () => {
          if (!isCurrent()) return;
          eligibilityReadReady.current = learningResult?.status === 'fulfilled';
          if (learningResult?.status === 'fulfilled') {
            setGrantCourses(
              learningResult.value.filter(
                course =>
                  (!courseId || course.id === courseId) &&
                  !deferredIssued.has(course.id) &&
                  !unavailable.has(course.id) &&
                  course.accessType === 'scholarship' &&
                  !course.certificateAvailable &&
                  (course.progress >= 100 ||
                    (course.totalSections > 0 &&
                      course.completedSections >= course.totalSections)),
              ),
            );
          }
          if (
            certificatesResult?.status !== 'fulfilled' ||
            learningResult?.status !== 'fulfilled'
          ) {
            if (
              certificatesResult?.status === 'rejected' ||
              learningResult?.status === 'rejected'
            ) {
              setReadyCourses([]);
            }
            return;
          }
          const certificateByCourse = new Map(
            remoteCertificates.map(item => [item.courseId, item]),
          );
          // A progress percentage is never an eligibility or issuance verdict.
          setReadyCourses(
            learningResult.value
              .filter(course => !courseId || course.id === courseId)
              .filter(course => course.certificateAvailable)
              .filter(
                course =>
                  !certificateByCourse.has(course.id) &&
                  !deferredIssued.has(course.id) &&
                  !unavailable.has(course.id) &&
                  !acceptedIssueCourseIds.current.has(course.id),
              ),
          );
        };
        const publishLearningResult = (
          result: PromiseSettledResult<CourseProgress[]>,
        ) => {
          if (!isCurrent()) return;
          assertAccountSessionBoundary(boundary);
          learningResult = result;
          setEligibilityLoading(false);
          publishEligibility();
          publishReadError();
        };
        learningStarted = true;
        // Eligibility enriches this visit independently. Its late result cannot
        // mutate a newer visit, while existing artifacts need only their read.
        void getLearningCourses({includeEarnedCertificates: true, courseId})
          .then(
            value => publishLearningResult({status: 'fulfilled', value}),
            reason => publishLearningResult({status: 'rejected', reason}),
          )
          .catch(() => {
            if (!isCurrent()) return;
            eligibilityReadReady.current = false;
            setEligibilityLoading(false);
          });
        void settleWithin(getCachedCertificates(boundary, courseId), [])
          .then(cached => {
            if (!isCurrent() || retryableArtifacts.current !== null) return;
            assertAccountSessionBoundary(boundary);
            const scoped = cached.filter(
              item => !courseId || item.courseId === courseId,
            );
            if (!scoped.length) return;
            setCertificates(scoped.filter(item => item.status !== 'revoked'));
            setCertificatePending(
              acceptedIssueCourseIds.current.size > 0 ||
                scoped.some(isCertificatePreparing),
            );
          })
          .catch(() => undefined);
        certificatesResult = await certificatesFlight.then(
          value => ({status: 'fulfilled' as const, value}),
          reason => ({status: 'rejected' as const, reason}),
        );
        assertAccountSessionBoundary(boundary);
        if (!isCurrent()) return;
        if (certificatesResult.status === 'fulfilled') {
          const remaining = certificatesResult.value.remainingCourseIds ?? [];
          setShelf({owner: identityKey, generation, ids: remaining});
          remaining.forEach(id => deferredIssued.add(id));
          remoteCertificates = certificatesResult.value.certificates.filter(
            item => !courseId || item.courseId === courseId,
          );
          retryableArtifacts.current = new Map(remoteCertificates
            .filter(item => item.status === 'pending' && item.canRetry === true)
            .map(item => [item.publicId, item.courseId]));
          for (const id of certificatesResult.value.unavailableCourseIds) {
            if (!courseId || id === courseId) {
              unavailable.add(id);
              acceptedIssueCourseIds.current.delete(id);
            }
          }
          remoteCertificates.forEach(item => {
            acceptedIssueCourseIds.current.delete(item.courseId);
          });
          const hasPendingCertificate =
            acceptedIssueCourseIds.current.size > 0 ||
            remoteCertificates.some(isCertificatePreparing);
          if (isCurrent()) {
            setCertificatePending(hasPendingCertificate);
            setUnavailableCertificateCount(unavailable.size);
            if (!hasPendingCertificate) pendingPollAttempts.current = 0;
            setCertificates(
              remoteCertificates.filter(item => item.status !== 'revoked'),
            );
          }
        }
        publishEligibility();
        publishReadError();
        return;
      }
      if (isCurrent()) {
        setGrantCourses([]);
        setReadyCourses([]);
        setCertificatePending(false);
        setCertificates([]);
        setShelf(null);
        setUnavailableCertificateCount(0);
      }
    } catch (error: unknown) {
      if (isCurrent()) {
        if (
          error instanceof Error &&
          error.message === 'ACCOUNT_CHANGED_DURING_REQUEST'
        ) {
          return;
        }
        setLoadError('تعذّر التحقق من شهاداتك الآن\nشهاداتك محفوظة');
      }
    } finally {
      if (isCurrent()) {
        if (!learningStarted) setEligibilityLoading(false);
        certificateReadSettled.current = true;
        setLoading(false);
      }
    }
  }, [courseId, identityKey, ownsPresentation]);

  const finishIssueFlight = useCallback(
    async (flight: CertificateMutationFlight) => {
      if (!ownsFlight(flight, identityKey)) return;
      // Blur cannot undo a dispatched request. Keep its lock through the
      // response and reconcile under the current presentation before another
      // mutation; an earlier GET is not proof of this POST's outcome.
      if (
        flight.dispatched &&
        !ownsIssue(flight, identityKey) &&
        ownsPresentation(identityKey)
      ) {
        await loadCertificates();
      }
      if (ownsFlight(flight, identityKey)) {
        issueFlight.current = null;
        setIssuing(false);
      }
    },
    [identityKey, loadCertificates, ownsFlight, ownsIssue, ownsPresentation],
  );

  const extraPages = useInfiniteQuery({
    queryKey: ['certificate-shelf', identityKey, courseId ?? null, shelfId, shelf?.generation],
    enabled: false,
    gcTime: 0,
    retry: false,
    initialPageParam: 0,
    queryFn: async ({pageParam}) => {
      const generation = loadGeneration.current;
      if (!shelf || shelf.owner !== identityKey || !ownsPresentation(identityKey)) throw new Error('Certificate shelf expired');
      const boundary = await captureAccountSessionBoundary();
      assertAccountSessionBoundary(boundary);
      if (generation !== loadGeneration.current || !ownsPresentation(identityKey)) {
        throw new Error('Certificate shelf expired');
      }
      const ids = shelf.ids.slice(pageParam, pageParam + certificateShelf.course_ids_per_request);
      const inventory = await getCertificates(boundary, undefined, ids);
      assertAccountSessionBoundary(boundary);
      if (generation !== loadGeneration.current || !ownsPresentation(identityKey)) {
        throw new Error('Certificate shelf expired');
      }
      return {boundary, inventory, generation, offset: pageParam + ids.length};
    },
    getNextPageParam: last => shelf && last.offset < shelf.ids.length ? last.offset : undefined,
  }, queryClient);

  const pages = extraPages.data?.pages;
  const lastPage = pages?.[pages.length - 1];
  const appliedPage = useRef<typeof lastPage>(undefined);
  useEffect(() => {
    if (!lastPage || lastPage === appliedPage.current || shelf?.owner !== identityKey ||
        lastPage.generation !== loadGeneration.current || !ownsPresentation(identityKey)) return;
    appliedPage.current = lastPage;
    const page = lastPage.inventory;
    const visible = page.certificates.filter(item => item.status !== 'revoked');
    const merged = [...new Map([...certificates, ...visible].map(item => [item.publicId, item])).values()];
    setCertificates(merged);
    void cacheCertificateInventory(lastPage.boundary, merged).catch(() => undefined);
    for (const item of visible) {
      if (item.status === 'pending' && item.canRetry) retryableArtifacts.current?.set(item.publicId, item.courseId);
    }
    if (visible.some(isCertificatePreparing)) setCertificatePending(true);
    setUnavailableCertificateCount(count => count + page.unavailableCourseIds.length);
  }, [certificates, identityKey, lastPage, ownsPresentation, shelf]);

  const hasMoreCertificates = !!shelf && shelf.owner === identityKey &&
    (lastPage?.offset ?? 0) < shelf.ids.length;
  const loadMoreCertificates = () => {
    if (hasMoreCertificates && certificateReadSettled.current && ownsPresentation(identityKey)) {
      return extraPages.fetchNextPage({cancelRefetch: false});
    }
  };

  useFocusEffect(
    useCallback(() => {
      if (!appIsActive) return () => undefined;
      setIssuing(Boolean(issueFlight.current));
      loadCertificates();
      return () => {
        loadGeneration.current += 1;
        presentationGeneration.current += 1;
        retryableArtifacts.current = null;
        eligibilityReadReady.current = false;
        certificateReadSettled.current = false;
      };
    }, [appIsActive, loadCertificates]),
  );


  useEffect(() => {
    if (!screenFocused || !appIsActive || loading) {
      return undefined;
    }
    const pollPreparing = certificatePending && pendingPollAttempts.current < 5;
    const nextScheduledRead = certificates.reduce((next, certificate) => {
      const waitMs = remainingServerMilliseconds(certificate.retryScheduledAt);
      if (waitMs === null) return next;
      return Math.min(next, waitMs > 0 ? Math.max(3000, waitMs) : 30_000);
    }, Infinity);
    const delayMs = Math.min(
      nextScheduledRead,
      pollPreparing
        ? Math.min(20000, 3000 * Math.pow(1.7, pendingPollAttempts.current))
        : Infinity,
    );
    if (!Number.isFinite(delayMs)) return undefined;
    const timer = setTimeout(() => {
      if (pollPreparing) pendingPollAttempts.current += 1;
      // Polling is a read journey. Re-enqueueing certificate generation is a
      // write and remains behind the learner's explicit retry action below.
      void loadCertificates();
    }, delayMs);
    return () => clearTimeout(timer);
  }, [
    appIsActive,
    certificatePending,
    certificates,
    loadCertificates,
    loading,
    screenFocused,
  ]);

  const selectedCertificate =
    certificates.find(certificate => certificate.publicId === selectedId) ||
    null;
  const selectedGrantCourse =
    grantCourses.find(course => course.id === selectedGrantId) || null;
  const issueCourse =
    readyCourses.find(course => course.id === issueCourseId) || null;
  const activeCourseTitle = selectedCertificate?.courseName || '';
  const activeCredential = selectedCertificate?.publicId || '';
  const activeCertificateLink = selectedCertificate?.verificationUrl || '';
  const activeCertificateQrDestination =
    selectedCertificate?.qrDestination || null;
  const openCertificate = async () => {
    if (!selectedCertificate || !activeCertificateLink) return;
    const owner = identityKey;
    try {
      await openExternalUrlOnce(activeCertificateLink);
    } catch {
      if (!ownsIdentity(owner)) return;
      Alert.alert('تعذّر فتح الشهادة', learnerCopy.retry);
    }
  };

  const shareCertificate = async () => {
    if (!selectedCertificate || !activeCertificateLink) return;
    const owner = identityKey;
    try {
      await shareOnce(`certificate:${activeCredential}`, {
        message: `شهادتي على رُكن`,
        url: activeCertificateLink,
      });
    } catch {
      if (!ownsIdentity(owner)) return;
      Alert.alert('تعذّرت المشاركة', learnerCopy.retry);
    }
  };

  const asPdf = Boolean(selectedCertificate?.certificatePdfUrl);
  const certificateAttachment: CourseAttachment | null =
    selectedCertificate &&
    (selectedCertificate.certificatePdfUrl ||
      selectedCertificate.certificateUrl)
      ? {
          id: `certificate-${selectedCertificate.publicId}`,
          title: `شهادة ${selectedCertificate.courseName}`,
          url:
            selectedCertificate.certificatePdfUrl ||
            selectedCertificate.certificateUrl ||
            '',
          fileType: asPdf ? 'pdf' : 'image/png',
          mimeType: asPdf ? 'application/pdf' : 'image/png',
          downloadVersion: selectedCertificate.publicId,
          external: false,
          platform: 'mobile',
          temporary: false,
        }
      : null;
  const cancelCertificateDownload = cancellationForAttachment(
    certificateAttachment,
  );
  const saveCertificate = () => {
    if (certificateAttachment) void openCourseAttachment(certificateAttachment);
  };

  const openIssueCertificate = (course: CourseProgress) => {
    if (
      !ownsPresentation(identityKey) ||
      !certificateReadSettled.current ||
      retryableArtifacts.current === null ||
      !eligibilityReadReady.current ||
      issuing ||
      issueFlight.current
    )
      return;
    setIssueName(displayName);
    setIssueCourseId(course.id);
  };

  const closeIssueCertificate = () => {
    if (issuing || !ownsPresentation(identityKey)) return;
    setIssueCourseId(null);
    setIssueName('');
  };

  const confirmIssueCertificate = async () => {
    if (
      !issueCourse ||
      issuing ||
      issueFlight.current ||
      !certificateReadSettled.current ||
      retryableArtifacts.current === null ||
      !eligibilityReadReady.current ||
      !ownsPresentation(identityKey)
    )
      return;
    const holderName = certificateHolderName(issueName);
    if (!holderName) {
      Alert.alert('اكتب اسمك الثلاثي بالعربي', 'هذا الاسم سيظهر على الشهادة');
      return;
    }
    const flight = {
      presentation: presentationGeneration.current,
      dispatched: false,
    };
    issueFlight.current = flight;
    setIssuing(true);
    try {
      const boundary = await captureAccountSessionBoundary();
      assertAccountSessionBoundary(boundary);
      if (!ownsIssue(flight, identityKey)) return;
      flight.dispatched = true;
      const issued = await issueCertificate(
        issueCourse.id,
        holderName,
        boundary,
      );
      assertAccountSessionBoundary(boundary);
      if (!ownsFlight(flight, identityKey)) return;
      if (issued?.status !== 'active') {
        // A positive receipt belongs to this account even after blur. Preserve
        // the marker until a canonical read observes the reserved credential.
        acceptedIssueCourseIds.current.add(issueCourse.id);
      }
      if (!ownsIssue(flight, identityKey)) return;
      setReadyCourses(current =>
        current.filter(course => course.id !== issueCourse.id),
      );
      setIssueCourseId(null);
      setIssueName('');
      if (issued?.status === 'active') {
        setCertificates(current => [
          issued,
          ...current.filter(
            certificate => certificate.publicId !== issued.publicId,
          ),
        ]);
        setSelectedId(issued.publicId);
      } else {
        pendingPollAttempts.current = 0;
        setCertificatePending(true);
        // Keep ownership until the read endpoint has observed the accepted
        // issue. Otherwise a fast second tap can POST the same issue again.
        await loadCertificates();
      }
    } catch (error: unknown) {
      if (!ownsIssue(flight, identityKey)) return;
      if (
        error instanceof Error &&
        error.message === 'ACCOUNT_CHANGED_DURING_REQUEST'
      ) {
        return;
      }
      Alert.alert(
        'تعذّر إصدار الشهادة',
        learnerErrorMessage(error, learnerCopy.retry),
      );
      // A timed-out POST has an unknown outcome. Keep the issue single-flight
      // until the authoritative list has been reconciled so a fast second tap
      // cannot request the same credential again.
      await loadCertificates();
    } finally {
      await finishIssueFlight(flight);
    }
  };

  const canRetryCertificate = (certificate: CertificateDto) =>
    retryableArtifacts.current?.get(certificate.publicId) === certificate.courseId;

  const retryPendingCertificate = async (certificate: CertificateDto) => {
    if (
      issueFlight.current ||
      !certificateReadSettled.current ||
      !ownsPresentation(identityKey)
    )
      return;
    if (!canRetryCertificate(certificate)) return;
    const flight = {
      presentation: presentationGeneration.current,
      dispatched: false,
    };
    issueFlight.current = flight;
    setIssuing(true);
    try {
      const boundary = await captureAccountSessionBoundary();
      assertAccountSessionBoundary(boundary);
      if (!ownsIssue(flight, identityKey)) return;
      // The original issue already froze the learner name. Reissuing without
      // a name addresses the same canonical row and only asks the backend to
      // recover its missing artifact; it cannot create a second credential.
      flight.dispatched = true;
      await recoverCertificate(certificate.courseId, boundary);
      assertAccountSessionBoundary(boundary);
      if (!ownsIssue(flight, identityKey)) return;
      pendingPollAttempts.current = 0;
      await loadCertificates();
    } catch (error: unknown) {
      if (!ownsIssue(flight, identityKey)) return;
      if (
        error instanceof Error &&
        error.message === 'ACCOUNT_CHANGED_DURING_REQUEST'
      ) {
        return;
      }
      Alert.alert(
        'تعذّر تجهيز الشهادة',
        learnerErrorMessage(error, learnerCopy.retry),
      );
    } finally {
      await finishIssueFlight(flight);
    }
  };

  return {
    moreError: hasMoreCertificates && extraPages.isError,
    hasMoreCertificates,
    loadMoreCertificates,
    activeCertificateQrDestination,
    activeCourseTitle,
    activeCredential,
    issueReady:
      retryableArtifacts.current !== null &&
      eligibilityReadReady.current &&
      certificateReadSettled.current &&
      !loading &&
      !issuing &&
      !issueFlight.current &&
      ownsPresentation(identityKey),
    mutationReady:
      certificateReadSettled.current &&
      !loading &&
      !issuing &&
      !issueFlight.current &&
      ownsPresentation(identityKey),
    certificatePending,
    eligibilityLoading,
    certificates,
    closeIssueCertificate,
    closeSelectedCertificate: () => setSelectedId(null),
    confirmIssueCertificate,
    grantCourses,
    identityOwned: identityOwnerRef.current === identityKey,
    issueCourse,
    issueName,
    issuing,
    loadCertificates,
    loadError,
    loading,
    openCertificate,
    openIssueCertificate,
    readyCourses,
    canRetryCertificate,
    retryPendingCertificate,
    saveCertificate,
    cancelCertificateDownload,
    selectCertificate: setSelectedId,
    selectedCertificate,
    selectedGrantCourse,
    selectGrantCourse: setSelectedGrantId,
    shareCertificate,
    setIssueName,
    serverSession,
    unavailableCertificateCount,
  };
}
