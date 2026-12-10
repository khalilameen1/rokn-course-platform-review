import type {Course} from '../../types/Course';
import type {components} from './generated/courseWire';

export type CourseTagDto = components['schemas']['CourseTag'];
export type CourseResumeDto = components['schemas']['CourseResume'];
export type CourseSectionDto = components['schemas']['CourseSection'];
export type CourseModuleDto = components['schemas']['CourseModule'];
export type CourseAccessPlanDto = components['schemas']['CourseAccessPlan'];
export type CourseTeacherDto = components['schemas']['CourseTeacher'];
export type CourseDto = components['schemas']['Course'];

export type PublishedCoursesPage = {
  courses: Course[];
  homeRows?: Course['homeRows'];
  page: number;
  hasMore: boolean;
  total: number;
  revision: number;
  reset?: boolean;
};

export type CourseModulePreview = {
  id: string;
  title: string;
  reelCount: number;
  projectCount: number;
  previewReelCount: number;
  items: Array<{
    id: string;
    title: string;
    type: 'reel' | 'project' | 'other';
    requirements?: string;
    isPreview: boolean;
    reelNumber?: number;
    reelId?: string;
  }>;
};

export type CourseAccessPlan = {
  code: string;
  name: string;
  priceEgp?: number | null;
  chatEnabled: boolean;
  chatMessageLimit: number;
  projectFeedbackLevel: 'pass_only' | 'report' | 'enhanced' | string;
  projectsEnabled?: boolean;
  projectReportEnabled: boolean;
  projectFollowupEnabled?: boolean;
  projectFollowupMessageLimit?: number;
  projectFollowupTokenBudget?: number;
  projectOutputEnabled: boolean;
  certificateEnabled: boolean;
};

export type CourseDetails = {
  id: string;
  publishedRevision: number;
  title: string;
  description: string;
  imageUrl?: string;
  price: number | null;
  instructor: string;
  instructorBio: string;
  instructorImage?: string;
  owned: boolean;
  started: boolean;
  modules: CourseModulePreview[];
  reelCount: number;
  projectCount: number;
  previewReelCount: number;
  ratingAverage: number | null;
  ratingsCount: number;
  userRating: number | null;
  ratingVersion?: number;
  ratingEligible?: boolean;
  ratingEligibilityReason?: string;
  studentsCount: number;
  durationMinutes: number | null;
  accessPlans: CourseAccessPlan[];
  fromCache?: boolean;
};

export type CourseProgress = {
  completed: boolean;
  id: string;
  title: string;
  started: boolean;
  imageUrl?: string;
  progress: number;
  completedSections: number;
  totalSections: number;
  category: Course['category'];
  accessType?: string;
  chatAvailable: boolean;
  certificateIncluded?: boolean;
  certificateUpgradeAvailable?: boolean;
  certificateAvailable: boolean;
  lastLessonId?: string;
  lastLessonTitle?: string;
  resumePositionSeconds?: number;
  resumeObservedAtMs?: number;
  resumeDurationSeconds?: number;
  nextSectionId?: string;
  nextSectionTitle?: string;
  nextSectionType?: string;
  /** Canonical course activity, including project completion as well as watching. */
  lastActivityAt?: string;
  lastWatchedAt?: string;
};
