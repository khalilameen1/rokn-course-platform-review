import {z} from 'zod';
import type {
  LearningCourse,
  LearningDashboard,
  LearningPathProgress,
} from './learning';
import {numeric} from './responseDecoding';

export const cachedLearningCourseLimit = 100;

const day = z.string().regex(/^\d{4}-\d{2}-\d{2}$/);
const id = z.string().regex(/^[1-9]\d*$/);
const title = z.string().refine(value => value.trim().length > 0);
const course = z
  .looseObject({
    id,
    title,
    progress: z.number().min(0).max(100),
    completed: z.boolean(),
    completedSections: z.int().nonnegative(),
    totalSections: z.int().positive(),
    category: z.enum(['freelance', 'language', 'religious']),
    accessType: z.string().min(1),
    chatAvailable: z.boolean(),
    certificateIncluded: z.boolean().optional(),
    certificateUpgradeAvailable: z.boolean().optional(),
    certificateAvailable: z.boolean(),
    nextSectionType: z.enum(['lesson', 'project']).optional(),
  })
  .refine(
    value =>
      value.completedSections <= value.totalSections &&
      (value.nextSectionType === undefined ||
        (id.safeParse(value.nextSectionId).success &&
          title.safeParse(value.nextSectionTitle).success)),
  );

const dashboard = z.object({
  courses: z.array(course),
  shelf: z
    .object({
      remainingCourseIds: z.array(id),
      hasActive: z.boolean(),
      allCompleted: z.boolean(),
    })
    .optional(),
  paths: z.array(
    z.looseObject({
      id: z.string().min(1),
      title: z.string(),
      upcomingLevels: z.array(z.unknown()),
      progress: z.number(),
      remainingToNextLevel: z.number(),
    }),
  ),
  badges: z.array(z.looseObject({id: z.string().min(1), title: z.string()})),
  activityDays: z.array(day),
  currentStreakDays: numeric,
  activityWeekStart: day.optional().catch(undefined),
  daysUntilStreakReward: z.int().positive().optional().catch(undefined),
});

export const normalizeCachedLearningDashboard = (
  value: unknown,
): LearningDashboard | null => {
  const {data} = dashboard.safeParse(value);
  if (!data) return null;
  const courses = data.courses as LearningCourse[];
  const paths = data.paths as LearningPathProgress[];
  const {badges, activityDays} = data;
  return {
    courses: courses.slice(0, cachedLearningCourseLimit),
    ...(data.shelf ? {shelf: data.shelf} : {}),
    paths: paths.slice(0, 50),
    badges: badges.slice(0, 200),
    activityDays: Array.from(new Set(activityDays)).slice(-31),
    activityWeekStart: data.activityWeekStart,
    daysUntilStreakReward: data.daysUntilStreakReward,
    currentStreakDays: Math.max(0, Math.floor(data.currentStreakDays)),
  };
};
