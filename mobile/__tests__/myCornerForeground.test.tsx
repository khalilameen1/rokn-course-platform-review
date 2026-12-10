import React from 'react';
import {AppState, Platform} from 'react-native';
import TestRenderer, {act} from 'react-test-renderer';
import {createTestQueryClient, withQueryClient} from './helpers/queryClient';

let queryTestClient = createTestQueryClient();
beforeEach(() => {
  queryTestClient = createTestQueryClient();
});

const mockGetDashboard = jest.fn();
const mockGetCourses = jest.fn();
jest.mock('@react-navigation/native', () => ({
  useFocusEffect: (effect: () => void) => {
    const ReactModule = require('react');
    ReactModule.useEffect(effect, [effect]);
  },
}));
jest.mock('../src/services/accountStorage', () => ({
  captureAccountSessionBoundary: async () => ({scope: 'learner', epoch: 1}),
  assertAccountSessionBoundary: jest.fn(),
}));
jest.mock('../src/services/roknApi', () => ({
  hasSession: async () => true,
  getLearningDashboard: (options: unknown) => mockGetDashboard(options),
  LEARNING_SHELF_PAGE_SIZE: 24,
  getLearningCourses: (options: unknown) => mockGetCourses(options),
}));
import {persistedQueryPolicy} from '../src/services/query/persistedQueryPolicies';
import {useMyCornerData} from '../src/screens/myCorner/useMyCornerData';

describe('MyCorner foreground data ownership', () => {
  it('restores the 25th card after a page arrives before the secondary panels', async () => {
    const previousState = AppState.currentState;
    AppState.currentState = 'active';
    const course = (id: string) => ({
      id,
      title: id,
      progress: 20,
      completed: false,
      completedSections: 1,
      totalSections: 5,
      category: 'freelance',
      accessType: 'paid',
      chatAvailable: true,
      certificateAvailable: true,
    });
    const courses = Array.from({length: 24}, (_, index) =>
      course(String(index + 1)),
    );
    const shelf = {
      remainingCourseIds: ['25'],
      hasActive: true,
      allCompleted: false,
    };
    const dashboard = {
      courses,
      shelf,
      paths: [],
      badges: [],
      activityDays: [],
      currentStreakDays: 0,
    };
    let finish!: () => void;
    mockGetDashboard.mockImplementation(({onCoursesReady}) => {
      onCoursesReady(courses, shelf);
      return new Promise(resolve => {
        finish = () => resolve(dashboard);
      });
    });
    mockGetCourses.mockResolvedValue([course('25')]);
    let latest!: ReturnType<typeof useMyCornerData>;
    const Harness = () => {
      latest = useMyCornerData('learner');
      return null;
    };
    let renderer!: TestRenderer.ReactTestRenderer;
    try {
      await act(async () => {
        renderer = TestRenderer.create(
          withQueryClient(<Harness />, queryTestClient),
        );
      });
      expect(latest.dashboard?.courses).toHaveLength(24);
      await act(async () => {
        latest.loadMore();
        latest.loadMore();
      });
      expect(mockGetCourses).toHaveBeenCalledTimes(1);
      await act(async () => {
        finish();
      });
      const key = ['user-a', 'learning-dashboard'];
      const policy = persistedQueryPolicy(key)!;
      const cached = JSON.parse(
        JSON.stringify(policy.dehydrate!(latest.dashboard)),
      );
      expect(policy.revive(cached, key)).toMatchObject({
        courses: [...courses, course('25')],
        shelf: {...shelf, remainingCourseIds: []},
      });
    } finally {
      if (renderer) await act(async () => renderer.unmount());
      AppState.currentState = previousState;
      queryTestClient.clear();
    }
  });

  it('accepts an in-flight dashboard behind a native modal without refetching on window focus', async () => {
    const previousPlatform = Platform.OS;
    const previousState = AppState.currentState;
    Platform.OS = 'android';
    AppState.currentState = 'active';
    const listeners = new Map<string, (...args: any[]) => void>();
    const subscription = jest
      .spyOn(AppState, 'addEventListener')
      .mockImplementation((event, listener) => {
        listeners.set(event, listener);
        return {
          remove: () => {
            listeners.delete(event);
          },
        };
      });
    let finish!: (value: unknown) => void;
    mockGetDashboard.mockReset().mockImplementation(
      () =>
        new Promise(resolve => {
          finish = resolve;
        }),
    );
    let latest!: ReturnType<typeof useMyCornerData>;
    const Harness = () => {
      latest = useMyCornerData('learner');
      return null;
    };
    let renderer!: TestRenderer.ReactTestRenderer;
    try {
      await act(async () => {
        renderer = TestRenderer.create(
          withQueryClient(<Harness />, queryTestClient),
        );
      });
      expect(mockGetDashboard).toHaveBeenCalledTimes(1);
      await act(async () => {
        listeners.get('blur')?.();
      });
      const dashboard = {
        courses: [{id: '3', title: 'كورس الطالب'}],
        paths: [],
        badges: [],
        activityDays: [],
        currentStreakDays: 0,
      };
      await act(async () => {
        finish(dashboard);
      });
      expect(latest.dashboard).toBe(dashboard);
      expect(latest.learningOwnershipFresh).toBe(true);
      await act(async () => {
        listeners.get('focus')?.();
      });
      expect(mockGetDashboard).toHaveBeenCalledTimes(1);
      await act(async () => {
        AppState.currentState = 'background';
        listeners.get('change')?.('background');
      });
      await act(async () => {
        AppState.currentState = 'active';
        listeners.get('change')?.('active');
      });
      expect(mockGetDashboard).toHaveBeenCalledTimes(2);
    } finally {
      if (renderer) await act(async () => renderer.unmount());
      subscription.mockRestore();
      Platform.OS = previousPlatform;
      AppState.currentState = previousState;
    }
  });
});
