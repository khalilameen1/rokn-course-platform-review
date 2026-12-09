export {
  applyLocalLearningState,
  clearLocalWatchHistory,
  getLocalLearningState,
  isWatchHistoryEnabled,
  migrateGuestLearningState,
  WATCH_HISTORY_ENABLED_KEY,
} from './learningPlayerState';
export {
  loadCourseLearningData,
  mapCoursePayload,
} from '../components/VideoPlayer/courseLearning/mapping';
export {
  flushPendingPlaybackPositions,
  markSectionComplete,
  openPlaybackSession,
  persistLocalPlaybackPosition,
  reportPlaybackSessionEvent,
  retryPendingPlaybackPositions,
  retryPendingSectionCompletions,
  savePlaybackPosition,
  subscribeCourseRevisionChanges,
} from '../components/VideoPlayer/courseLearning/playback';
export type {
  CourseRevisionChange,
  PlaybackClientPreference,
  PlaybackEvidenceContext,
  PlaybackManifest,
  PlaybackSessionEvent,
} from '../components/VideoPlayer/courseLearning/playback';
export {
  createSavedFolderOption,
  deleteSavedFolderOption,
  getSavedFolderOptions,
  getSavedLessonFolderMembership,
  reconcileServerSavedLessons,
  removeLessonFromSavedFolder,
  saveLessonToFolder,
  toggleWatchLater,
} from '../components/VideoPlayer/courseLearning/savedCollections';
export type {
  SavedFolderOption,
  SavedLessonFolderMembership,
} from '../components/VideoPlayer/courseLearning/savedCollections';
export {
  clearCurrentAccountLearningFiles,
  quiesceLearningRuntime,
  retryPendingProjectSubmissions,
  loadProjectFeedbackThread,
  loadProjectResolution,
  retryProjectReport,
  retryProjectReview,
  requestProjectHumanReview,
  watchProjectResolution,
  openProjectInputAttachment,
  sendProjectFeedbackMessage,
  uploadProjectFeedbackAttachment,
  submitProjectAttempt,
} from '../components/VideoPlayer/courseLearning/projects';
export type {
  ProjectSubmissionOutcome,
  ProjectSubmissionRetryOutcome,
} from '../components/VideoPlayer/courseLearning/projects';
export {
  askCourseAssistant,
  courseIncludesAssistant,
  loadCourseAssistantHistory,
  pollCourseAssistantTurn,
  uploadCourseAssistantAttachment,
  cancelCourseAssistantTurn,
  openCourseAssistantAttachment,
} from '../components/VideoPlayer/courseLearning/assistant';
