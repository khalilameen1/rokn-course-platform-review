import React from 'react';
import TestRenderer, {act} from 'react-test-renderer';
import {useCourseAccessCode} from '../src/screens/CourseDetails/details/useCourseAccessCode';

const mockRedeem = jest.fn();
const mockTrack = jest.fn();
jest.mock('../src/services/roknApi', () => ({
  redeemCourseCode: (...args: unknown[]) => mockRedeem(...args),
}));
jest.mock('../src/services/productAnalytics', () => ({
  trackProductEvent: (...args: unknown[]) => mockTrack(...args),
}));
jest.mock('../src/constants/distribution', () => ({
  CAN_REDEEM_COURSE_ACCESS_CODE: true,
}));

describe('grant activation presentation', () => {
  beforeEach(() => jest.clearAllMocks());

  it.each([
    ['scholarship', false, true, 'activated'],
    ['scholarship', true, true, 'already_enrolled'],
    ['course_code', true, true, 'already_enrolled'],
    ['paid', true, true, 'already_enrolled'],
    ['none', false, false, undefined],
  ])(
    'uses actual access %s on replay %s with learning access %s',
    async (accessType, alreadyEnrolled, learningAccess, grantOutcome) => {
      mockRedeem.mockResolvedValue({
        courseId: '3',
        accessType,
        alreadyEnrolled,
        learningAccess,
      });
      const setOwned = jest.fn();
      const showSuccess = jest.fn();
      let state!: ReturnType<typeof useCourseAccessCode>;
      function Harness() {
        state = useCourseAccessCode({
          checkoutBusy: false,
          courseId: '3',
          identityKey: 'learner-1',
          session: true,
          setOwned,
          showSuccess,
          closePurchase: jest.fn(),
          openLogin: jest.fn(),
        });
        return null;
      }
      let renderer!: TestRenderer.ReactTestRenderer;
      await act(() => {
        renderer = TestRenderer.create(<Harness />);
      });
      await act(() => state.setCode('GRANT-REPLAY'));
      await act(() => state.redeem());
      expect(state.grantOutcome).toBe(grantOutcome);
      if (learningAccess) {
        expect(setOwned).toHaveBeenCalledWith(true);
        expect(showSuccess).toHaveBeenCalledTimes(1);
      } else {
        expect(setOwned).not.toHaveBeenCalled();
        expect(showSuccess).not.toHaveBeenCalled();
        expect(state.notice).toBe('الوصول للكورس غير متاح حاليًا');
      }
      expect(mockTrack).toHaveBeenCalledTimes(
        learningAccess && !alreadyEnrolled ? 1 : 0,
      );
      await act(() => renderer.unmount());
    },
  );

  it('uses the course name from a rejected redemption and ignores replies after switching accounts', async () => {
    const mismatch = {
      response: {
        data: {
          code: 'course_code_course_mismatch',
          message: 'هذا الكود مخصص لكورس آخر',
          data: {course: {id: 9, name: 'إضاءة الاستوديو'}},
        },
      },
    };
    const setOwned = jest.fn();
    const showSuccess = jest.fn();
    let state!: ReturnType<typeof useCourseAccessCode>;
    function Harness({identity}: {identity: string}) {
      state = useCourseAccessCode({
        checkoutBusy: false,
        courseId: '3',
        identityKey: identity,
        session: true,
        setOwned,
        showSuccess,
        closePurchase: jest.fn(),
        openLogin: jest.fn(),
      });
      return null;
    }
    let renderer!: TestRenderer.ReactTestRenderer;
    await act(() => {
      renderer = TestRenderer.create(<Harness identity="a" />);
    });
    mockRedeem.mockRejectedValueOnce(mismatch);
    await act(() => state.setCode('OTHER'));
    await act(() => state.redeem());
    expect(state.notice).toBe('هذا الكود مخصص لكورس «إضاءة الاستوديو»');
    let reject!: (value: unknown) => void;
    mockRedeem.mockImplementationOnce(
      () =>
        new Promise((_, fail) => {
          reject = fail;
        }),
    );
    let request!: Promise<void>;
    await act(() => {
      request = state.redeem();
    });
    await act(() => renderer.update(<Harness identity="b" />));
    await act(async () => {
      reject(mismatch);
      await request;
    });
    expect(state.notice).toBe('');
    expect(state.code).toBe('');
    expect(showSuccess).not.toHaveBeenCalled();
    expect(setOwned).not.toHaveBeenCalled();
    await act(() => renderer.unmount());
  });

  it('shows the recovery message without granting access or clearing the entered code', async () => {
    const message =
      'الإجراء ده مش متاح مؤقتًا بسبب الصيانة\nتقدر تتابع تصفح المحتوى';
    mockRedeem.mockRejectedValueOnce({
      response: {status: 503, data: {code: 'recovery_in_progress', message}},
    });
    const setOwned = jest.fn();
    const showSuccess = jest.fn();
    let state!: ReturnType<typeof useCourseAccessCode>;
    function Harness() {
      state = useCourseAccessCode({
        checkoutBusy: false,
        courseId: '3',
        identityKey: 'learner-1',
        session: true,
        setOwned,
        showSuccess,
        closePurchase: jest.fn(),
        openLogin: jest.fn(),
      });
      return null;
    }
    let renderer!: TestRenderer.ReactTestRenderer;
    await act(() => {
      renderer = TestRenderer.create(<Harness />);
    });
    await act(() => state.setCode('GRANT-RECOVERY'));
    await act(() => state.redeem());
    expect(state.notice).toBe(message);
    expect(state.code).toBe('GRANT-RECOVERY');
    expect(setOwned).not.toHaveBeenCalled();
    expect(showSuccess).not.toHaveBeenCalled();
    await act(() => renderer.unmount());
  });
});
