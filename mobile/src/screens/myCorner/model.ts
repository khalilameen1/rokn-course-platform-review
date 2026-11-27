import {
  roknCalendarDay,
  shiftRoknCalendarDay,
} from '../../constants/roknCalendar';
import type {LearningCourse, LearningDashboard} from '../../services/roknApi';
import {serverNow} from '../../utils/serverClock';

export type LearningBadge = LearningDashboard['badges'][number];

export type LearningResumeTarget =
  | {
      courseId: string;
      lessonId: string;
      initialPositionSeconds?: number;
      initialPositionObservedAtMs?: number;
    }
  | {courseId: string; projectId: string};

/**
 * `next_section` is the server's canonical progression decision. The latest
 * watched lesson only contributes a seek position when it is that same next
 * section; it must never override a project gate or reopen a completed step.
 */
export const learningResumeTarget = (
  course: LearningCourse,
  ownershipIsFresh: boolean,
): LearningResumeTarget | null => {
  if (
    !ownershipIsFresh ||
    !course.started ||
    course.progress >= 100 ||
    !course.nextSectionId
  ) {
    return null;
  }
  if (course.nextSectionType === 'project') {
    return {courseId: course.id, projectId: course.nextSectionId};
  }
  if (course.nextSectionType !== 'lesson') return null;
  const position =
    course.lastLessonId === course.nextSectionId &&
    Number.isSafeInteger(course.resumePositionSeconds) &&
    Number(course.resumePositionSeconds) >= 0
      ? Number(course.resumePositionSeconds)
      : undefined;
  const watchedAt =
    course.resumeObservedAtMs ?? Date.parse(course.lastWatchedAt || '');
  return {
    courseId: course.id,
    lessonId: course.nextSectionId,
    initialPositionSeconds: position,
    ...(position !== undefined && Number.isFinite(watchedAt) && watchedAt > 0
      ? {initialPositionObservedAtMs: watchedAt}
      : {}),
  };
};

const checkinWeek = (activeDays: string[], start = shiftRoknCalendarDay(roknCalendarDay(serverNow()), -6)) =>
  Array.from({length: 7}, (_, index) => {
    const key = shiftRoknCalendarDay(start, index);
    return {
      key,
      day: new Date(`${key}T12:00:00Z`).toLocaleDateString('ar-EG', {
        weekday: 'narrow',
        timeZone: 'Africa/Cairo',
      }),
      complete: activeDays.includes(key),
    };
  });

const currentStreakFromDays = (activeDays: string[]) => {
  const active = new Set(activeDays);
  const today = roknCalendarDay(serverNow());
  let cursor = active.has(today) ? today : shiftRoknCalendarDay(today, -1);
  let count = 0;
  while (active.has(cursor)) {
    count += 1;
    cursor = shiftRoknCalendarDay(cursor, -1);
  }
  return count;
};

const recentActivityTime = (course: LearningCourse): number => {
  const activity = Date.parse(course.lastActivityAt || '');
  if (Number.isFinite(activity)) return activity;
  // Older on-device snapshots contain only the previous stored timestamp.
  // Keep them usable offline; a fresh response supplies canonical activity.
  return Date.parse(course.lastWatchedAt || '') || 0;
};

const orderedByRecentActivity = (courses: LearningCourse[]) =>
  [...courses].sort((first, second) => {
    const firstSeen = recentActivityTime(first);
    const secondSeen = recentActivityTime(second);
    // No enrollment timestamp is supplied. Keep server order for equal or
    // missing activity dates rather than treating progress as recency.
    return secondSeen - firstSeen;
  });

export const buildMyCornerModel = ({
  dashboard,
  selectedPathId,
  signedIn,
}: {
  dashboard: LearningDashboard | null;
  selectedPathId: string | null;
  signedIn: boolean;
}) => {
  const courses = signedIn ? dashboard?.courses || [] : [];
  const orderedCourses = orderedByRecentActivity(courses);
  const hasActiveCourses = orderedCourses.some(
    course => course.started && course.progress < 100,
  );
  const allCoursesCompleted =
    orderedCourses.length > 0 &&
    orderedCourses.every(course => course.progress >= 100);
  const professionalCourses = courses.filter(
    course => course.category === 'freelance',
  );
  const professionalProgress = professionalCourses.length
    ? Math.max(...professionalCourses.map(course => course.progress))
    : 0;
  const learningPaths = dashboard?.paths || [];
  const selectedPath =
    learningPaths.find(path => path.id === selectedPathId) || learningPaths[0];
  const pathProgress = selectedPath?.currentLevelProgress ??
    (selectedPath?.nextLevel
      ? 100 - selectedPath.remainingToNextLevel
      : selectedPath?.progress ?? professionalProgress);
  const nextPathLevel = selectedPath?.nextLevel;
  const professionalCourseIds = new Set(
    professionalCourses.map(course => String(course.id)),
  );
  const earnedBadges: LearningBadge[] = signedIn
    ? (dashboard?.badges || []).filter(
        badge =>
          ['professional', 'freelance'].includes(
            String(badge.track || '').toLowerCase(),
          ) ||
          (badge.courseId
            ? professionalCourseIds.has(String(badge.courseId))
            : false),
      )
    : [];
  const activityDays = dashboard?.activityDays || [];
  const currentStreak =
    signedIn && Number.isFinite(dashboard?.currentStreakDays)
      ? Math.max(0, Number(dashboard?.currentStreakDays))
      : currentStreakFromDays(activityDays);

  return {
    courses,
    currentStreak,
    displayedBadges: earnedBadges.length
      ? earnedBadges
      : ([
          {
            id: 'next-junior-badge',
            title: 'Junior',
            courseTitle: 'أول شارة في مسارك المهني',
          },
        ] as LearningBadge[]),
    earnedProfessionalBadge: earnedBadges.length > 0,
    allCoursesCompleted,
    hasActiveCourses,
    learningPaths,
    nextPathLevel,
    orderedCourses,
    pathProgress,
    professionalCourses,
    selectedPath,
    week: checkinWeek(activityDays, dashboard?.activityWeekStart),
  };
};
