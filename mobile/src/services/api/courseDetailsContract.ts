import {minimumCoursePrice} from './coursePlanPrice';
import coursePlanCodes from '../../config/contracts/course_plan_codes.json';
import {isLearningAccessType} from './courseContractShared';
import {z} from 'zod';
import {courseDurationMinutes} from '../../utils/courseDetailsPresentation';
import {
  firstBoolean,
  isApiRecord,
  nonNegativeNumber,
  requireNonNegativeNumber,
  resourceList,
  valueAsBoolean,
} from './responseDecoding';
import {
  courseAverageRating,
  courseCount,
  displayImageUrl,
  displayText,
  stableCourseContentId,
} from './courseFields';
import type {
  CourseAccessPlan,
  CourseAccessPlanDto,
  CourseDetails,
  CourseDto,
  CourseModulePreview,
  CourseSectionDto,
} from './courseContractTypes';

const hasLearningAccess = (course: CourseDto): boolean =>
  isLearningAccessType(course.access_type);

const courseUserRating = (value: unknown): number | null => {
  const raw = isApiRecord(value) ? value.rating : value;
  const rating = courseAverageRating(raw);
  return rating !== undefined && Number.isInteger(rating) ? rating : null;
};

const contentIdentifier = z
  .unknown()
  .transform(stableCourseContentId)
  .pipe(z.string().min(1));
const label = z.unknown().refine(value => Boolean(String(value || '').trim()));
const sectionType = z
  .unknown()
  .transform(value => String(value || '').toLowerCase())
  .pipe(z.enum(['lesson', 'project']));

const modulesSchema = z
  .array(
    z.object({
      id: contentIdentifier,
      title: label,
      sections: z
        .array(
          z.object({
            id: contentIdentifier,
            title: label,
            type: sectionType,
            content: z.unknown().optional(),
            content_id: z.unknown().optional(),
          }),
        )
        .min(1),
    }),
  )
  .min(1)
  .refine(modules => {
    const moduleIds = new Set<string>();
    const sectionIds = new Set<string>();
    const contentIds = new Set<string>();
    for (const module of modules) {
      if (moduleIds.has(module.id)) return false;
      moduleIds.add(module.id);
      for (const section of module.sections) {
        if (sectionIds.has(section.id)) return false;
        sectionIds.add(section.id);
        const content = isApiRecord(section.content) ? section.content : {};
        const contentId = stableCourseContentId(
          content.id || section.content_id,
        );
        const key = `${section.type}:${contentId}`;
        if (!contentId || contentIds.has(key)) return false;
        contentIds.add(key);
      }
    }
    return true;
  });

const feature = z.unknown().refine(value => firstBoolean(value) !== undefined);
const accessPlansSchema = z
  .array(
    z
      .object({
        code: z
          .unknown()
          .transform(value =>
            String(value || '')
              .trim()
              .toLowerCase(),
          )
          .pipe(z.enum(coursePlanCodes)),
        name: label,
        price_egp: z.coerce.number().positive().nullish(),
        project_feedback_level: z
          .unknown()
          .transform(value => String(value || ''))
          .pipe(z.enum(['pass_only', 'report', 'enhanced'])),
        chat_enabled: feature,
        project_report_enabled: feature,
        project_thread_reply_enabled: feature,
        project_output_enabled: feature,
        certificate_enabled: feature,
      }),
  )
  .length(3)
  .refine(plans => new Set(plans.map(plan => plan.code)).size === plans.length);

const assertCourseDetailsContract = (course: unknown): CourseDto => {
  if (!isApiRecord(course)) {
    throw new Error('API_CONTRACT_INVALID_COURSE_DETAILS');
  }
  const id = stableCourseContentId(course.id);
  const title = displayText(course.title);
  const comingSoon = firstBoolean(course.is_coming_soon);
  const ratingsCount = courseCount(course.ratings_count);
  const ratingAverageRaw = course.average_rating;
  const ratingAverage =
    ratingAverageRaw === null || ratingAverageRaw === undefined
      ? null
      : courseAverageRating(ratingAverageRaw);
  const studentsCount = courseCount(
    isApiRecord(course.metadata) ? course.metadata.students_count : undefined,
  );
  const publishedRevision = Number(course.published_revision);
  if (
    !id ||
    !title ||
    comingSoon === undefined ||
    ratingsCount === undefined ||
    (ratingsCount === 0 && ratingAverage !== null) ||
    (ratingsCount > 0 &&
      (ratingAverage === null || ratingAverage === undefined)) ||
    studentsCount === undefined ||
    (!comingSoon &&
      (!Number.isSafeInteger(publishedRevision) || publishedRevision < 1))
  ) {
    throw new Error('API_CONTRACT_INVALID_COURSE_DETAILS');
  }

  const duration = courseDurationMinutes(course);
  if (
    !comingSoon &&
    (!accessPlansSchema.safeParse(course.access_plans).success ||
      duration === null ||
      duration <= 0 ||
      !modulesSchema.safeParse(course.modules).success)
  ) {
    throw new Error('API_CONTRACT_INVALID_COURSE_DETAILS');
  }
  return course as CourseDto;
};

const courseModules = (course: CourseDto): CourseModulePreview[] => {
  let reelNumber = 0;
  return (Array.isArray(course.modules) ? course.modules : []).flatMap(
    module => {
      const moduleId = String(module.id ?? '').trim();
      if (!moduleId) return [];
      const sections = Array.isArray(module.sections) ? module.sections : [];
      const readSectionType = (section: CourseSectionDto) =>
        String(section.type || '').toLowerCase();
      const lessons = sections.filter(
        section => readSectionType(section) === 'lesson',
      );
      const isPreviewSection = (section: CourseSectionDto) =>
        valueAsBoolean(section.is_preview);
      const items = sections.flatMap(section => {
        const rawType = readSectionType(section);
        const content = section.content || {};
        const type =
          rawType === 'project'
            ? 'project'
            : rawType === 'lesson'
            ? 'reel'
            : 'other';
        if (type === 'other') return [];
        const sectionId = String(section.id ?? '').trim();
        if (!sectionId) return [];
        const currentReelNumber = type === 'reel' ? ++reelNumber : undefined;
        return [
          {
            id: sectionId,
            title: String(section.title),
            type,
            ...(type === 'project'
              ? {requirements: String(section.project_brief || '')}
              : {}),
            isPreview: type === 'reel' && isPreviewSection(section),
            reelNumber: currentReelNumber,
            reelId:
              type === 'reel'
                ? String(content.id || section.content_id)
                : undefined,
          } as CourseModulePreview['items'][number],
        ];
      });
      return [
        {
          id: moduleId,
          title: String(module.title),
          reelCount: lessons.length,
          projectCount: sections.filter(
            section => readSectionType(section) === 'project',
          ).length,
          previewReelCount: lessons.filter(isPreviewSection).length,
          items,
        },
      ];
    },
  );
};

const planOrder = new Map(coursePlanCodes.map((code, index) => [code, index]));

const mapAccessPlans = (course: CourseDto): CourseAccessPlan[] => {
  const seenPlanCodes = new Set<string>();
  return resourceList<CourseAccessPlanDto>(course.access_plans)
    .filter(plan => (nonNegativeNumber(plan.price_egp) ?? 0) > 0)
    .map(plan => {
      const code = String(plan.code).trim().toLowerCase();
      return {
        code,
        name: String(plan.name).trim(),
        priceEgp: requireNonNegativeNumber(plan.price_egp, 'PLAN_PRICE_EGP'),
        chatEnabled: valueAsBoolean(plan.chat_enabled),
        projectsEnabled:
          plan.projects_enabled === undefined
            ? true
            : valueAsBoolean(plan.projects_enabled),
        chatMessageLimit: Math.max(0, Number(plan.chat_message_limit) || 0),
        projectFeedbackLevel: String(
          ['pass_only', 'report', 'enhanced'].includes(
            String(plan.project_feedback_level),
          )
            ? plan.project_feedback_level
            : 'pass_only',
        ) as CourseAccessPlan['projectFeedbackLevel'],
        projectReportEnabled: valueAsBoolean(plan.project_report_enabled),
        projectFollowupEnabled: valueAsBoolean(
          plan.project_thread_reply_enabled,
        ),
        projectFollowupMessageLimit: Math.max(
          0,
          Number(plan.project_message_limit) || 0,
        ),
        projectFollowupTokenBudget: Math.max(
          0,
          Number(plan.project_token_budget) || 0,
        ),
        projectOutputEnabled: valueAsBoolean(plan.project_output_enabled),
        certificateEnabled: valueAsBoolean(plan.certificate_enabled),
      };
    })
    .filter(plan => {
      if (!plan.code || seenPlanCodes.has(plan.code)) return false;
      seenPlanCodes.add(plan.code);
      return true;
    })
    .sort(
      (left, right) =>
        (planOrder.get(left.code) ?? 100) - (planOrder.get(right.code) ?? 100),
    );
};

export const mapCourseDetailsPayload = (value: unknown): CourseDetails => {
  const course = assertCourseDetailsContract(value);
  const modules = valueAsBoolean(course.is_coming_soon)
    ? []
    : courseModules(course);
  const previewReelCount = modules.reduce(
    (total, module) => total + module.previewReelCount,
    0,
  );
  const teacher = Array.isArray(course.teachers) ? course.teachers[0] : null;
  const accessPlans = mapAccessPlans(course);

  return {
    id: String(course.id ?? '').trim(),
    publishedRevision: Math.max(0, Number(course.published_revision) || 0),
    title: displayText(course.title) || 'كورس ركن',
    description: displayText(course.description),
    imageUrl: displayImageUrl(course.image),
    price: minimumCoursePrice(accessPlans),
    instructor: displayText(teacher?.name) || 'فريق ركن',
    instructorBio: displayText(teacher?.bio) || displayText(teacher?.job_title),
    instructorImage: displayImageUrl(teacher?.image),
    owned: hasLearningAccess(course),
    started:
      hasLearningAccess(course) && valueAsBoolean(course.learning_started),
    modules,
    reelCount: modules.reduce((sum, module) => sum + module.reelCount, 0),
    projectCount:
      modules.reduce((sum, module) => sum + module.projectCount, 0) +
      (Array.isArray(course.project_briefs) ? course.project_briefs.length : 0),
    // The authored module graph is also what the player receives. Driving
    // the preview CTA from a second metadata counter could advertise a free
    // sample while the graph contained no playable preview (or hide a real
    // one after a stale counter), ending in an empty player.
    previewReelCount,
    ratingAverage: courseAverageRating(course.average_rating) ?? null,
    ratingsCount: courseCount(course.ratings_count) ?? 0,
    userRating: courseUserRating(course.user_rating),
    ratingVersion: Math.max(0, Number(course.rating_eligibility?.version) || 0),
    ratingEligible: valueAsBoolean(course.rating_eligibility?.can_rate),
    ratingEligibilityReason: String(
      course.rating_eligibility?.reason || 'course_access_required',
    ),
    studentsCount: courseCount(course.metadata?.students_count) ?? 0,
    durationMinutes: courseDurationMinutes(course),
    accessPlans,
  };
};
