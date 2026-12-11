import {useCallback, useEffect, useRef, useState} from 'react';
import {CAN_REDEEM_COURSE_ACCESS_CODE} from '../../../constants/distribution';
import {redeemCourseCode} from '../../../services/roknApi';
import {trackProductEvent} from '../../../services/productAnalytics';
import {
  asRecord,
  errorCode,
  errorPayload,
  learnerErrorMessage,
} from '../../../utils/errorPayload';
import {normalizeHumanIdentifier} from '../../../utils/unicodeText';

type Params = {
  checkoutBusy: boolean;
  courseId: string;
  identityKey: string;
  openLogin: () => void;
  session: boolean | null;
  closePurchase: () => void;
  showSuccess: () => void;
  setOwned: (owned: boolean) => void;
};

export function useCourseAccessCode({
  checkoutBusy,
  courseId,
  identityKey,
  openLogin,
  session,
  closePurchase,
  showSuccess,
  setOwned,
}: Params) {
  const [code, setCode] = useState('');
  const [busy, setBusy] = useState(false);
  const [grantOutcome, setGrantOutcome] = useState<
    'activated' | 'already_enrolled'
  >();
  const [notice, setNotice] = useState('');
  const clearNotice = useCallback(() => setNotice(''), []);
  const activeScopeRef = useRef({courseId, identityKey});
  const generationRef = useRef(0);
  const inFlightRef = useRef(false);

  activeScopeRef.current = {courseId, identityKey};

  const ownsOperation = useCallback(
    (expectedCourseId: string, expectedIdentity: string, generation: number) =>
      activeScopeRef.current.courseId === expectedCourseId &&
      activeScopeRef.current.identityKey === expectedIdentity &&
      generationRef.current === generation,
    [],
  );

  useEffect(() => {
    generationRef.current += 1;
    inFlightRef.current = false;
    setCode('');
    setBusy(false);
    setNotice('');
    setGrantOutcome(undefined);
    return () => {
      generationRef.current += 1;
    };
  }, [courseId, identityKey]);

  const redeem = useCallback(async () => {
    if (!CAN_REDEEM_COURSE_ACCESS_CODE || checkoutBusy || inFlightRef.current) {
      return;
    }
    setGrantOutcome(undefined);
    const normalizedCode = normalizeHumanIdentifier(code);
    if (!normalizedCode) {
      setNotice('اكتب الكود أولًا');
      return;
    }
    if (session === false) {
      closePurchase();
      openLogin();
      return;
    }
    const operationCourseId = courseId;
    const operationIdentity = identityKey;
    const operationGeneration = generationRef.current;
    inFlightRef.current = true;
    setBusy(true);
    setNotice('');
    try {
      const result = await redeemCourseCode(normalizedCode, operationCourseId);
      if (
        !ownsOperation(
          operationCourseId,
          operationIdentity,
          operationGeneration,
        )
      ) {
        return;
      }
      if (!result.learningAccess) {
        setNotice('الوصول للكورس غير متاح حاليًا');
        return;
      }
      setOwned(true);
      if (!result.alreadyEnrolled) {
        void trackProductEvent({
          event_name: 'grant_claimed',
          screen_key: 'course_details',
          course_id: operationCourseId,
        });
      }
      setGrantOutcome(
        result.alreadyEnrolled ? 'already_enrolled' : 'activated',
      );
      setCode('');
      showSuccess();
    } catch (error: unknown) {
      if (
        !ownsOperation(
          operationCourseId,
          operationIdentity,
          operationGeneration,
        )
      ) {
        return;
      }
      const data = asRecord(errorPayload(error).data);
      const courseName = asRecord(data?.course)?.name;
      if (
        errorCode(error) === 'course_code_course_mismatch' &&
        typeof courseName === 'string' &&
        courseName.trim()
      ) {
        setNotice(`هذا الكود مخصص لكورس «${courseName.trim()}»`);
        return;
      }
      setNotice(
        learnerErrorMessage(
          error,
          'تعذّر تأكيد تفعيل الكود\nحدّث الصفحة قبل المحاولة مرة أخرى',
        ),
      );
    } finally {
      if (
        ownsOperation(operationCourseId, operationIdentity, operationGeneration)
      ) {
        inFlightRef.current = false;
        setBusy(false);
      }
    }
  }, [
    checkoutBusy,
    code,
    courseId,
    identityKey,
    openLogin,
    ownsOperation,
    session,
    closePurchase,
    showSuccess,
    setOwned,
  ]);

  return {
    busy,
    code,
    grantOutcome,
    notice,
    clearNotice,
    redeem,
    setCode,
  };
}
