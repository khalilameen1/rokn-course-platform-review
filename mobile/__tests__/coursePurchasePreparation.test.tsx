import React from 'react';
import TestRenderer, {act} from 'react-test-renderer';
import {createTestQueryClient, withQueryClient} from './helpers/queryClient';

let queryTestClient = createTestQueryClient();
beforeEach(() => {
  queryTestClient = createTestQueryClient();
});
import type {CourseDetails} from '../src/services/roknApi';

const mockWallet = jest.fn();
const mockPackages = jest.fn();
const mockDetails = jest.fn();
jest.mock('../src/services/roknApi', () => ({
  getCourseDetailsSnapshot: (...args: unknown[]) => mockDetails(...args),
  getWallet: (...args: unknown[]) => mockWallet(...args),
  getCoinPackages: (...args: unknown[]) => mockPackages(...args),
  hasSession: async () => true,
  isCourseUnavailableError: () => false,
}));
jest.mock('../src/services/accountStorage', () => ({
  captureAccountSessionBoundary: async () => ({scope: 'learner', epoch: 1}),
  assertAccountSessionBoundary: jest.fn(),
}));
jest.mock('../src/constants/distribution', () => ({
  CAN_RECOVER_STORE_RECEIPTS: false,
  CAN_START_COIN_CHECKOUT: true,
}));
jest.mock('../src/services/coinCheckout', () => ({}));
jest.mock('../src/services/walletSettlement', () => ({
  subscribeWalletSettlements: () => () => undefined,
}));
jest.mock('../src/components/VideoPlayer/courseLearningApi', () => ({
  mapCoursePayload: jest.fn(),
  applyLocalLearningState: jest.fn(),
}));

import {useCourseDetailsData} from '../src/screens/CourseDetails/details/useCourseDetailsData';
import {selectCourseDetailsPresentation} from '../src/screens/CourseDetails/details/selectors';

const course: CourseDetails = {
  id: '3',
  publishedRevision: 1,
  title: 'كورس ركن',
  description: '',
  price: 400,
  instructor: '',
  instructorBio: '',
  owned: false,
  started: false,
  modules: [],
  reelCount: 5,
  projectCount: 0,
  previewReelCount: 1,
  ratingAverage: null,
  ratingsCount: 0,
  userRating: null,
  studentsCount: 0,
  durationMinutes: 5,
  accessPlans: ['basic', 'guided', 'mentor'].map((code, index) => ({
    code,
    name: code,
    priceEgp: 100 + index * 50,
    chatEnabled: index > 0,
    chatMessageLimit: index * 20,
    projectFeedbackLevel: 'pass_only',
    projectReportEnabled: false,
    projectOutputEnabled: false,
    certificateEnabled: index > 0,
  })),
};

describe('course plan entry has no unrelated provider dependency', () => {
  beforeEach(() => {
    jest.clearAllMocks();
    mockDetails.mockResolvedValue({course});
  });

  it('opens paid plans without requesting wallet data on entry or refresh', async () => {
    mockWallet.mockRejectedValue(new Error('offline'));
    let current!: ReturnType<typeof useCourseDetailsData>;
    const Probe = () => {
      current = useCourseDetailsData({courseId: '3', identityKey: 'learner'});
      return null;
    };
    let renderer!: TestRenderer.ReactTestRenderer;
    try {
      await act(async () => {
        renderer = TestRenderer.create(
          withQueryClient(<Probe />, queryTestClient),
        );
      });
      expect(current.course.loading).toBe(false);
      expect(current.course.session).toBe(true);
      await act(async () => current.course.reload());
      expect(current.course.notice).toBe('');
      expect(mockWallet).not.toHaveBeenCalled();
      expect(mockPackages).not.toHaveBeenCalled();
      const presentation = selectCourseDetailsPresentation({
        remoteCourse: current.course.value,
        remoteSession: current.course.session,
        remoteLoading: current.course.loading,
        remoteError: current.course.error,
        selectedPlanCode: 'guided',
      });
      expect(presentation.primaryAction).toEqual({
        kind: 'choose_plan',
        label: 'اشترِ الآن',
      });
      expect(presentation.primaryActionDisabled).toBe(false);
    } finally {
      if (renderer) await act(async () => renderer.unmount());
    }
  });
});
