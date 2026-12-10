import promptCopy from '../../../config/contracts/attachment_prompt_copy.json';
import coachMessageLimits from '../../../config/contracts/coach_message_limits.json';
import {requestCourseDetails} from '../../../services/api/courseDetailsRequest';
import {learnerErrorMessage} from '../../../utils/errorPayload';
import type {
  CourseLearningData,
  CourseLearningModule,
  CourseReel,
  VideoQuality,
} from '../types';
import {
  courseRecord,
  courseSectionType,
  courseVideoUrl,
  hasValidLearningContract,
  mapCourseAttachments,
  stableCourseContentId,
  type CoursePayloadDto,
  uniqueCourseAttachments,
} from './coursePayload';
import {retryPendingSectionCompletions} from './playback';
import {mapCourseProject} from './projectMapping';
import {asArray, firstBoolean, valueAsBoolean, valueAsString} from './shared';

export const mapCoursePayload = (
  rawPayload: unknown,
): CourseLearningData | null => {
  const root = courseRecord(rawPayload);
  const rawCourseValue = root.data;
  if (
    !rawCourseValue ||
    typeof rawCourseValue !== 'object' ||
    Array.isArray(rawCourseValue)
  ) {
    return null;
  }

  const rawCourse = courseRecord(rawCourseValue);
  const courseId = valueAsString(rawCourse.id).trim();
  const rawModules = asArray<CoursePayloadDto>(rawCourse.modules);
  if (!courseId || !hasValidLearningContract(rawModules)) return null;
  const attachments = uniqueCourseAttachments(
    mapCourseAttachments(rawCourse.attachments, 'any', courseId),
  );

  let reelNumber = 0;
  const modules: CourseLearningModule[] = rawModules
    .sort((left, right) => Number(left.order || 0) - Number(right.order || 0))
    .map((module, moduleIndex) => {
      const moduleId = stableCourseContentId(module.id);
      const sections = asArray<CoursePayloadDto>(module.sections).sort(
        (left, right) => Number(left.order || 0) - Number(right.order || 0),
      );
      const reels: CourseReel[] = [];
      const projects = [] as NonNullable<CourseLearningModule['projects']>;

      const projectBriefs: NonNullable<CourseLearningModule['projectBriefs']> =
        [];
      sections.forEach(section => {
        const type = courseSectionType(section);
        if (type === 'project') {
          const project = mapCourseProject(section, moduleId);
          if (project) projects.push(project);
          else if (
            section.lock_reason === 'course_purchase_required' &&
            typeof section.project_brief === 'string'
          ) {
            projectBriefs.push({
              id: stableCourseContentId(section.id),
              title: valueAsString(section.title),
              requirements: section.project_brief,
              order: Number(section.order),
            });
          }
          return;
        }
        if (type !== 'lesson') return;

        const content = courseRecord(section.content);
        const rawDuration =
          Number(content.duration_seconds) ||
          Number(content.duration_minutes) * 60;
        reelNumber += 1;
        reels.push({
          id: stableCourseContentId(section.content_id),
          lessonId: stableCourseContentId(section.content_id),
          sectionId: stableCourseContentId(section.id),
          moduleId,
          title: valueAsString(section.title, `المقطع ${reelNumber}`),
          caption: valueAsString(content.description),
          videoUrl: courseVideoUrl(content),
          thumbnailUrl: valueAsString(content.thumbnail_url) || undefined,
          durationSeconds:
            Number.isFinite(rawDuration) && rawDuration > 0
              ? rawDuration
              : undefined,
          availableQualities: ['auto'] as VideoQuality[],
          isPreview: valueAsBoolean(section.is_preview),
          isLocked: valueAsBoolean(section.is_locked),
          lockReason: valueAsString(section.lock_reason).trim() || undefined,
          isCompleted: valueAsBoolean(section.is_completed),
          reelNumber,
          sectionOrder: Number.isFinite(Number(section.order))
            ? Number(section.order)
            : undefined,
        });
      });

      // Older payloads could mark an entire module locked based on its first
      // lesson. The server's explicit section flags own availability.
      const isLocked = sections.every(
        section =>
          valueAsBoolean(section.is_locked) &&
          !valueAsBoolean(section.is_preview),
      );
      return {
        id: moduleId,
        title: valueAsString(module.title, `الوحدة ${moduleIndex + 1}`),
        order: Number(module.order || moduleIndex + 1),
        isLocked,
        lockReason: isLocked
          ? valueAsString(module.lock_reason).trim() ||
            valueAsString(sections[0]?.lock_reason).trim() ||
            undefined
          : undefined,
        reels,
        projects,
        projectBriefs,
      };
    })
    .filter(
      module =>
        module.reels.length ||
        Boolean(module.projects?.length || module.projectBriefs?.length),
    );

  if (!modules.some(module => module.reels.length)) return null;

  for (const brief of asArray<CoursePayloadDto>(rawCourse.project_briefs)) {
    const moduleId = stableCourseContentId(brief.module_id);
    const id = stableCourseContentId(brief.id);
    if (!id || !moduleId) continue;
    let module = modules.find(item => item.id === moduleId);
    if (!module) {
      module = {
        id: moduleId,
        title: valueAsString(brief.module_title),
        order: Number(brief.module_order),
        isLocked: false,
        reels: [],
        projects: [],
      };
      modules.push(module);
    }
    (module.projectBriefs ??= []).push({
      id,
      title: valueAsString(brief.title),
      requirements: valueAsString(brief.requirements),
      order: Number(brief.order),
    });
  }
  modules.sort((a, b) => a.order - b.order);

  const hasAttachmentPrompt =
    rawCourse.attachment_prompt !== null &&
    typeof rawCourse.attachment_prompt === 'object' &&
    !Array.isArray(rawCourse.attachment_prompt);
  const attachmentPrompt = courseRecord(rawCourse.attachment_prompt);
  const certificateAvailable = firstBoolean(rawCourse.certificate_available);
  const certificateIncluded = firstBoolean(rawCourse.certificate_included);
  const resume = courseRecord(rawCourse.resume);
  const lessonId = stableCourseContentId(resume.lesson_id);
  const position = resume.position_seconds;
  const observedAt = resume.observed_at_ms;

  return {
    id: courseId,
    title: valueAsString(rawCourse.title, 'الكورس'),
    image: valueAsString(rawCourse.image) || undefined,
    totalReels: reelNumber,
    attachments,
    modules,
    ...(lessonId &&
    typeof position === 'number' &&
    Number.isSafeInteger(position) &&
    position >= 0
      ? {
          resume: {
            lessonId,
            positionSeconds: position,
            observedAtMs:
              typeof observedAt === 'number' &&
              Number.isSafeInteger(observedAt) &&
              observedAt > 0
                ? observedAt
                : undefined,
          },
        }
      : {}),
    accessType:
      valueAsString(rawCourse.access_type).trim().toLowerCase() || undefined,
    hasProjectOffer: Array.isArray(rawCourse.access_plans)
      ? rawCourse.access_plans.some(value =>
          valueAsBoolean(courseRecord(value).projects_enabled),
        )
      : undefined,
    hasChatOffer: Array.isArray(rawCourse.access_plans)
      ? rawCourse.access_plans.some(
          value =>
            valueAsBoolean(courseRecord(value).chat_enabled) &&
            Number(courseRecord(value).chat_message_limit) > 0,
        )
      : undefined,
    chatAvailable: firstBoolean(rawCourse.chat_available),
    chatEntitlementRevision:
      valueAsString(rawCourse.chat_entitlement_revision).trim() || undefined,
    chatAttachmentsEnabled: firstBoolean(rawCourse.chat_attachments_enabled),
    chatAttachmentMaxBytes:
      Number(rawCourse.chat_attachment_max_bytes) || undefined,
    chatAttachmentMaxFiles: Math.min(
      coachMessageLimits.attachments_per_message,
      Math.max(0, Number(rawCourse.chat_attachment_max_files ?? 0) || 0),
    ),
    certificateAvailable,
    certificateRevoked: firstBoolean(rawCourse.certificate_revoked),
    certificateUpgradeAvailable: firstBoolean(
      rawCourse.certificate_upgrade_available,
    ),
    certificateIncluded:
      certificateIncluded === undefined
        ? certificateAvailable
        : certificateIncluded,
    attachmentPrompt: hasAttachmentPrompt
      ? {
          enabled: valueAsBoolean(attachmentPrompt.enabled),
          atSeconds: Math.max(0, Number(attachmentPrompt.at_seconds) || 0),
          title: valueAsString(attachmentPrompt.title, promptCopy.title),
          body: valueAsString(attachmentPrompt.body, promptCopy.body),
          buttonText: valueAsString(
            attachmentPrompt.button_text,
            promptCopy.button_text,
          ),
          frequency: 'once_per_course',
        }
      : undefined,
  };
};

export const loadCourseLearningData = async (
  courseId?: string | number,
  options: {reconcilePending?: boolean; signal?: AbortSignal} = {},
): Promise<{course: CourseLearningData}> => {
  const requestedCourseId = String(courseId ?? '').trim();
  if (!requestedCourseId) throw new Error('COURSE_ID_MISSING');
  if (!/^\d+$/.test(requestedCourseId)) {
    throw new Error('COURSE_ID_INVALID');
  }

  if (options.reconcilePending !== false) {
    void retryPendingSectionCompletions().catch(() => undefined);
  }

  try {
    const response = await requestCourseDetails(requestedCourseId, {
      signal: options.signal,
    });
    const course = mapCoursePayload(response.data);
    if (!course) throw new Error('COURSE_CONTENT_UNPUBLISHED');
    return {course};
  } catch (caught: unknown) {
    const error = new Error('COURSE_LEARNING_UNAVAILABLE') as Error & {
      cause?: unknown;
      learnerMessage?: string;
    };
    error.cause = caught;
    error.learnerMessage = learnerErrorMessage(
      caught,
      'تعذّر تحميل الكورس الآن',
    );
    throw error;
  }
};
