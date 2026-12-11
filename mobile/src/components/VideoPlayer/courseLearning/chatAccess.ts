const unavailableCodes = [
  'student_coach_paused',
  'course_not_available',
  'course_access_required',
  'chat_disabled_for_course',
];

export const courseChatUnavailable = (code: string) => unavailableCodes.includes(code);
export const courseChatBlockCodes = new Set([
  ...unavailableCodes,
  'chat_upgrade_required',
  'chat_plan_limit_reached',
]);
