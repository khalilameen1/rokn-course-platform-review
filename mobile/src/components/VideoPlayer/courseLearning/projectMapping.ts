import type {CourseProject} from '../types';
import {courseRecord, type CoursePayloadDto} from './coursePayload';
import {
  asArray,
  firstBoolean,
  valueAsBoolean,
  valueAsString,
} from './shared';
import {projectFeedbackLevelFrom, projectResolutionFromSubmission} from './projectRemote';

export const mapCourseProject = (
  section: CoursePayloadDto,
  moduleId: string,
): CourseProject | undefined => {
  const content = courseRecord(section.content);
  const lockReason = valueAsString(section.lock_reason).trim();
  const isLocked = valueAsBoolean(section.is_locked);
  if (
    lockReason === 'course_purchase_required' ||
    (!Object.keys(content).length && !isLocked)
  ) {
    return undefined;
  }

  const submission = courseRecord(content.latest_submission);
  const projectFeedback = courseRecord(content.project_feedback);
  const reportEnabled = valueAsBoolean(projectFeedback.report_enabled);
  const result = submission.id
    ? projectResolutionFromSubmission(submission, true)
    : {
        status: 'draft' as const,
        canSubmit: true,
        canContinue: false,
        feedbackLevel: projectFeedbackLevelFrom(projectFeedback.level),
        reportEnabled,
        reportStatus: reportEnabled ? ('not_requested' as const) : ('not_included' as const),
        replyEnabled: valueAsBoolean(projectFeedback.reply_enabled),
      };

  return {
    id: valueAsString(section.content_id, `${moduleId}-project`),
    sectionId: valueAsString(section.id),
    moduleId,
    title: valueAsString(section.title, 'مشروع العبور'),
    requirements: valueAsString(
      content.requirements_text ?? section.project_brief,
      '',
    ),
    ...result,
    isGraduationProject: valueAsBoolean(content.is_graduation_project),
    isLocked,
    lockReason: lockReason || undefined,
    sectionOrder: Number.isFinite(Number(section.order))
      ? Number(section.order)
      : undefined,
    outputEnabled: valueAsBoolean(projectFeedback.output_enabled),
    canRetryReport: firstBoolean(submission.can_retry_report),
    feedbackThread: 'feedbackThread' in result ? result.feedbackThread || undefined : undefined,
    submissionTextEnabled: valueAsBoolean(content.submission_text_enabled),
    submissionFilesEnabled: valueAsBoolean(content.submission_files_enabled),
    submissionMinimumTextGraphemes:
      typeof content.submission_minimum_text_graphemes === 'number'
        ? content.submission_minimum_text_graphemes
        : undefined,
    submissionReportEnabled: valueAsBoolean(projectFeedback.report_enabled),
    submissionMaxFileBytes:
      Number.isFinite(Number(content.submission_max_file_bytes)) &&
      Number(content.submission_max_file_bytes) > 0
        ? Number(content.submission_max_file_bytes)
        : undefined,
    submissionMaxFiles: Number.isSafeInteger(Number(content.submission_max_files)) && Number(content.submission_max_files) > 0
      ? Number(content.submission_max_files)
      : undefined,
    submissionAllowedMimeTypes: asArray<string>(
      content.submission_allowed_mime_types,
    )
      .map(value => String(value || '').toLowerCase())
      .filter(Boolean),
  };
};
