import AsyncStorage from '@react-native-async-storage/async-storage';

const mockGet = jest.fn();
const mockGetLearningCourses = jest.fn();
const mockPeekSession = jest.fn(() => ({
  ready: true,
  session: {user: {id: 44}, api_token: 'user-token'},
  epoch: 7,
}));

jest.mock('expo-crypto', () => ({
  randomUUID: jest.fn(() => '11111111-1111-4111-8111-111111111111'),
  digestStringAsync: jest.fn(async () => 'a'.repeat(64)),
  CryptoDigestAlgorithm: {SHA256: 'SHA-256'},
}));
jest.mock('../src/constants/api', () => ({
  publicRequest: {get: (...args: unknown[]) => mockGet(...args)},
}));
jest.mock('../src/services/api/courses', () => ({
  getLearningCourses: (...args: unknown[]) => mockGetLearningCourses(...args),
}));
jest.mock('../src/services/secureSession', () => {
  const actual = jest.requireActual('../src/services/secureSession');
  return {...actual, peekSecureSession: () => mockPeekSession()};
});

import {
  getLearningDashboard,
  type LearningDashboard,
} from '../src/services/api/learning';

describe('learning dashboard partial read', () => {
  beforeEach(async () => {
    jest.clearAllMocks();
    await AsyncStorage.clear();
  });

  const previous = {
    courses: [
      {
        id: '1',
        title: 'قديم',
        progress: 20,
        completed: false,
        completedSections: 1,
        totalSections: 5,
        category: 'freelance',
        accessType: 'paid',
        chatAvailable: false,
        certificateAvailable: true,
      },
    ],
    paths: [
      {
        id: '8',
        title: 'المسار',
        upcomingLevels: [],
        progress: 40,
        remainingToNextLevel: 60,
        completedSections: 2,
        totalSections: 5,
      },
    ],
    badges: [{id: '9', title: 'شارة'}],
    activityDays: ['2026-09-01'],
    currentStreakDays: 3,
  } as unknown as LearningDashboard;

  it('keeps the last known secondary panels instead of partial empties', async () => {
    mockGetLearningCourses.mockResolvedValue([
      {
        id: '2',
        title: 'حديث',
        progress: 10,
        completed: false,
        completedSections: 1,
        totalSections: 10,
        category: 'technology',
      },
    ]);
    mockGet.mockRejectedValue(new Error('secondary endpoint unavailable'));
    const delivered = jest.fn();

    await expect(
      getLearningDashboard({previous, onCoursesReady: delivered}),
    ).resolves.toMatchObject({
      courses: [{id: '2', title: 'حديث'}],
      paths: previous.paths,
      badges: previous.badges,
      activityDays: previous.activityDays,
      currentStreakDays: 3,
      partialError: expect.stringContaining('نعرض آخر نسخة متاحة'),
    });
    // Courses are published before the secondary panels settle.
    expect(delivered).toHaveBeenCalledWith([
      expect.objectContaining({id: '2'}),
    ]);
    // The read itself never writes device storage; the query snapshot does.
    await expect(AsyncStorage.getAllKeys()).resolves.toEqual([]);
  });

  it('preserves both the level and overall progress reported for a path', async () => {
    mockGetLearningCourses.mockResolvedValue([]);
    mockGet.mockImplementation(async (route: string) => ({
      data: {
        data:
          route === 'user/paths'
            ? [
                {
                  path: {id: 1, title: 'مسار'},
                  levels: [],
                  progress_percentage: 33.33,
                  current_level_progress_percentage: 50,
                  required_progress_percentage: 50,
                },
              ]
            : [],
      },
    }));
    const {paths} = await getLearningDashboard();
    expect(paths).toMatchObject([{progress: 33.33, currentLevelProgress: 50}]);
  });

  it('maps the server window and countdown and drops an old reward when disabled', async () => {
    mockGetLearningCourses.mockResolvedValue([]);
    let daysUntil: number | null = 2;
    mockGet.mockImplementation(
      async (route: string, options: {params?: unknown}) => {
        if (route !== 'streaks') return {data: {data: []}};
        expect(options.params).toBeUndefined();
        return {
          data: {
            data: {
              current_streak: 2,
              days_until_reward: daysUntil,
              week: {
                start: '2026-11-23',
                days: [
                  {date: '2026-11-27', has_streak: false},
                  {date: '2026-11-28', has_streak: true},
                  {date: '2026-11-29', has_streak: true},
                ],
              },
            },
          },
        };
      },
    );
    const dashboard = await getLearningDashboard();
    expect(dashboard).toMatchObject({
      activityWeekStart: '2026-11-23',
      currentStreakDays: 2,
      daysUntilStreakReward: 2,
      activityDays: ['2026-11-28', '2026-11-29'],
    });
    daysUntil = null;
    const disabled = await getLearningDashboard({previous: dashboard});
    expect(disabled.daysUntilStreakReward).toBeUndefined();
  });

  it('never uses the last broken streak as the active streak in Rukni', async () => {
    mockGetLearningCourses.mockResolvedValue([]);
    mockGet.mockImplementation(async (route: string) => ({
      data: {
        data:
          route === 'streaks'
            ? {last_streak_before_gap: 5, status: 'broken'}
            : [],
      },
    }));

    const dashboard = await getLearningDashboard();
    expect(dashboard.currentStreakDays).toBe(0);
  });

  it('rejects before delivering courses when the learning library fails', async () => {
    mockGetLearningCourses.mockRejectedValue(new Error('offline'));
    mockGet.mockResolvedValue({data: {data: {}}});
    const delivered = jest.fn();
    await expect(
      getLearningDashboard({previous, onCoursesReady: delivered}),
    ).rejects.toThrow('offline');
    expect(delivered).not.toHaveBeenCalled();
  });
});
