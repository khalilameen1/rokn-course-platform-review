import {useCallback, useEffect, useMemo, useRef, useState} from 'react';
import {Alert, NativeModules, Platform} from 'react-native';

import {
  PROJECT_SUBMISSION_FORMATS_LABEL,
  PROJECT_SUBMISSION_MAX_BYTES,
  projectFileMatchesAllowedTypes,
  validateProjectFile,
} from '../../../config/projects';
import {assertAccountSessionBoundary} from '../../../services/accountStorage';
import {removeLearnerDraftFile} from '../../../services/learnerDraftFiles';
import {cacheProjectDraftFile} from '../../../services/projectSubmissionDraft';
import {errorStatus, learnerErrorMessage} from '../../../utils/errorPayload';
import {countGraphemes} from 'unicode-segmenter/grapheme';
import textLimits from '../../../config/contracts/project_submission_text.json';
import {cleanUnicodeText, truncateToCodePointLimit} from '../../../utils/unicodeText';
import {resolveProjectJourneyState} from '../courseLearning/projectJourney';
import type {ProjectSubmissionOutcome} from '../courseLearningApi';
import type {CourseProject, ProjectStatus, SelectedProjectFile} from '../types';
import {pickProjectFilesOwned} from './pickers';
import {formatArabicNumber} from '../../../constants/arabicFormatting';
import {publishCourseRevisionChange} from '../courseLearning/playbackRevision';

import {useProjectDraftEditor} from './useProjectDraftEditor';
import {
  projectDraftRevision,
  resolveLatestProjectDraftRevision,
  prepareProjectDraftDestination,
  type DraftRevision,
  type DraftReplacementConfirmation,
} from './projectDraftRevision';
import {learnerCopy} from '../../../constants/learnerCopy';

const EMPTY_MIME_TYPES: string[] = [];
type SubmissionFlight = {phase: 'preparing' | 'dispatched' | 'revision'};

const allowedFileTypesLabel = (mimeTypes: string[]) => {
  const labels: string[] = [];
  if (mimeTypes.some(type => type.startsWith('image/'))) labels.push('صور');
  if (mimeTypes.includes('application/pdf')) labels.push('PDF');
  if (
    mimeTypes.includes(
      'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    )
  ) {
    labels.push('Word');
  }
  if (
    mimeTypes.includes(
      'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    )
  ) {
    labels.push('PowerPoint');
  }
  if (mimeTypes.includes('text/plain')) labels.push('ملف نصي');
  return labels.join(' أو ');
};

export const useProjectSubmission = ({
  active = true,
  appIsActive,
  project,
  status,
  submissionAllowed,
  onSubmit,
  onOutcome,
}: {
  active?: boolean;
  appIsActive: boolean;
  project: CourseProject;
  status: ProjectStatus;
  submissionAllowed: boolean;
  onSubmit: (
    files: SelectedProjectFile[],
    note?: string,
  ) => Promise<ProjectSubmissionOutcome>;
  onOutcome: (outcome: ProjectSubmissionOutcome) => void;
}) => {
  const revisionVisitRef = useRef({active});
  if (revisionVisitRef.current.active !== active) {
    revisionVisitRef.current = {active};
  }
  // The feed already receives React Navigation's focus state. Like its focus
  // cleanup, a departed visit cannot resume preparation on a later visit.
  // Keep this separate from the picker owner: a native picker backgrounds us.
  const interactive = active && appIsActive;
  const submissionVisitRef = useRef({interactive});
  if (submissionVisitRef.current.interactive !== interactive) {
    submissionVisitRef.current = {interactive};
  }
  const identityRef = useRef({id: project.id, generation: 0});
  if (identityRef.current.id !== project.id) {
    identityRef.current = {
      id: project.id,
      generation: identityRef.current.generation + 1,
    };
  }
  const pickerFlightRef = useRef(false);
  const submissionFlightRef = useRef<SubmissionFlight | null>(null);
  const {
    session: draftSession,
    files: selectedFiles,
    setFiles: setSelectedFiles,
    note,
    setNote,
    ready: draftReady,
    saveError: draftSaveError,
    restoreError: draftRestoreError,
    retryRestore: retryDraftRestore,
  } = useProjectDraftEditor({
    projectId: project.id,
    status,
    active,
    appIsActive,
  });
  const [sending, setSending] = useState(false);
  const [editingRetry, setEditingRetry] = useState(false);
  const [syncNote, setSyncNote] = useState('');
  const [revision, setRevision] = useState<DraftRevision | null>(null);
  const [revisionUpdating, setRevisionUpdating] = useState(false);
  const [revisionError, setRevisionError] = useState('');

  const normalizedNote = cleanUnicodeText(note);
  const textSubmissionEnabled = project.submissionTextEnabled !== false;
  const minimumGraphemes =
    project.submissionMinimumTextGraphemes ?? textLimits.minimum_graphemes;
  const reportMinimum = (project.submissionReportEnabled ?? project.reportEnabled)
    ? textLimits.report_minimum_code_points
    : 0;
  const hasEnoughText = useMemo(
    () => Boolean(normalizedNote) &&
      countGraphemes(normalizedNote) >= minimumGraphemes &&
      Array.from(normalizedNote).length >= reportMinimum,
    [minimumGraphemes, normalizedNote, reportMinimum],
  );
  const hasTextSubmission = textSubmissionEnabled && hasEnoughText;
  const fileSubmissionEnabled = project.submissionFilesEnabled !== false;
  const allowedMimeTypesKey = Array.from(
    new Set(
      (project.submissionAllowedMimeTypes ?? EMPTY_MIME_TYPES)
        .map(value =>
          String(value || '')
            .trim()
            .toLowerCase(),
        )
        .filter(Boolean),
    ),
  )
    .sort()
    .join('\n');
  // Course reloads rebuild API arrays. Keep an equivalent submission contract
  // referentially stable so a refresh cannot restart draft hydration and wipe
  // text typed since the last debounced local save.
  const allowedMimeTypes = useMemo(
    () =>
      allowedMimeTypesKey ? allowedMimeTypesKey.split('\n') : EMPTY_MIME_TYPES,
    [allowedMimeTypesKey],
  );
  const fileTypesLabel = allowedFileTypesLabel(allowedMimeTypes);
  const maximumFiles = Math.max(
    1,
    Math.min(5, project.submissionMaxFiles || 3),
  );
  const maximumFileBytes =
    project.submissionMaxFileBytes ?? PROJECT_SUBMISSION_MAX_BYTES;
  const maximumFileSizeLabel = `${formatArabicNumber(
    maximumFileBytes / (1024 * 1024),
    {maximumFractionDigits: 2},
  )} ميجابايت`;
  const incompatibleDraft =
    (!textSubmissionEnabled && Boolean(note.trim())) ||
    selectedFiles.length > maximumFiles ||
    selectedFiles.some(
      file =>
        !fileSubmissionEnabled ||
        !projectFileMatchesAllowedTypes(file, allowedMimeTypes) ||
        Number(file.size || 0) > maximumFileBytes,
    );
  const filePickerDisabled =
    !fileSubmissionEnabled ||
    !submissionAllowed ||
    !draftReady ||
    sending ||
    revisionUpdating ||
    Boolean(revision) ||
    selectedFiles.length >= maximumFiles;
  const submitDisabled =
    !interactive ||
    !submissionAllowed ||
    !draftReady ||
    sending ||
    revisionUpdating ||
    Boolean(revision) ||
    incompatibleDraft ||
    ((!fileSubmissionEnabled || selectedFiles.length === 0) &&
      !hasTextSubmission);
  const journeyState = resolveProjectJourneyState({
    status,
    draftReady,
    submitting: sending,
    editingRetry,
  });

  const ownsProject = useCallback(
    (id: string, generation: number) =>
      identityRef.current.id === id &&
      identityRef.current.generation === generation,
    [],
  );

  useEffect(() => {
    setEditingRetry(false);
    setSyncNote('');
    submissionFlightRef.current = null;
    pickerFlightRef.current = false;
    setSending(false);
    setRevision(null);
    setRevisionError('');
    setRevisionUpdating(false);
  }, [project.id]);

  useEffect(() => {
    if (!interactive && submissionFlightRef.current?.phase === 'preparing') {
      submissionFlightRef.current = null;
      setSending(false);
    }
    // Dispatched work belongs to the durable submission service, not this visit.
  }, [interactive]);

  useEffect(
    () => () => {
      identityRef.current.generation += 1;
    },
    [],
  );

  useEffect(() => {
    if (status !== 'evaluating') setSyncNote('');
  }, [status]);

  const submitSelectedFiles = useCallback(
    async (files: SelectedProjectFile[], flight: SubmissionFlight) => {
      const {id, generation} = identityRef.current;
      const visit = submissionVisitRef.current;
      const boundary = draftSession.boundary;
      if (!boundary) return;
      const ownsPreparation = () => {
        if (
          !visit.interactive ||
          submissionVisitRef.current !== visit ||
          submissionFlightRef.current !== flight ||
          !ownsProject(id, generation)
        ) return false;
        try {
          assertAccountSessionBoundary(boundary);
          return true;
        } catch {
          return false;
        }
      };
      if (!ownsPreparation()) return;
      try {
        const validated = await Promise.all(
          files.map(async file => {
            if (!projectFileMatchesAllowedTypes(file, allowedMimeTypes)) {
              throw new Error('PROJECT_FILE_TYPE_UNSUPPORTED');
            }
            return {
              ...file,
              maximumBytes: maximumFileBytes,
              size: await validateProjectFile(file, maximumFileBytes),
            };
          }),
        );
        if (!ownsPreparation()) return;
        setSelectedFiles(validated);
      } catch (error: unknown) {
        if (!ownsPreparation()) return;
        const code = error instanceof Error ? error.message : '';
        Alert.alert(
          code === 'LEARNER_DRAFT_STORAGE_FULL'
            ? 'اكتملت مساحة الملفات المعلّقة'
            : code === 'PROJECT_FILE_TOO_LARGE'
            ? 'حجم الملف كبير'
            : code === 'PROJECT_FILE_TYPE_UNSUPPORTED'
            ? 'صيغة الملف غير مدعومة'
            : 'تعذّر قراءة حجم الملف',
          code === 'LEARNER_DRAFT_STORAGE_FULL'
            ? `اتصل بالإنترنت لإرسال الملفات المعلّقة\nو${learnerCopy.retry}`
            : code === 'PROJECT_FILE_TOO_LARGE'
            ? `الحد الأقصى ${maximumFileSizeLabel}\nاختر نسخة أصغر`
            : code === 'PROJECT_FILE_TYPE_UNSUPPORTED'
            ? `اختر ${PROJECT_SUBMISSION_FORMATS_LABEL}`
            : 'اختر الملف مرة أخرى أو نسخة أصغر',
        );
        return;
      }

      if (
        Platform.OS === 'android' &&
        NativeModules.RoknMediaInspector?.inspect &&
        !hasTextSubmission &&
        files.length > 0 &&
        files.every(file => file.type.startsWith('image/'))
      ) {
        try {
          let allBlank = true;
          for (const file of files) {
            const inspection = await NativeModules.RoknMediaInspector.inspect(file.uri);
            if (!ownsPreparation()) return;
            if (inspection?.isBlank !== true) {
              allBlank = false;
              break;
            }
          }
          if (allBlank) {
            Alert.alert('الصورة غير واضحة', 'اختر صورة واضحة لعملك');
            return;
          }
        } catch {
          // A failed local hint never blocks a real project submission.
        }
      }

      if (!ownsPreparation()) return;
      setSyncNote('');
      try {
        // Commit the editor snapshot before resolving an older uncertain
        // attempt: its result may refresh the project and close this screen.
        await draftSession.persist({files, note});
        if (!ownsPreparation()) return;
        assertAccountSessionBoundary(boundary);
        // This handoff gives the durable service delivery ownership. A later blur must
        // neither cancel it nor let a second tap replace its uncertain attempt.
        flight.phase = 'dispatched';
        const outcome = await onSubmit(
          fileSubmissionEnabled ? files : [],
          textSubmissionEnabled ? normalizedNote : undefined,
        );
        if (!ownsProject(id, generation)) return;
        assertAccountSessionBoundary(boundary);
        onOutcome(outcome);
        if (outcome.accepted && !outcome.preserveDraft) {
          setEditingRetry(false);
          draftSession.consume(outcome.submissionStatus, files);
        }
        if (!ownsPreparation()) return;
        if (!outcome.accepted && outcome.submissionStatus === 'draft') {
          Alert.alert(
            'لم يكتمل الإرسال',
            `محاولتك محفوظة على هذا الجهاز\n${learnerCopy.retry} لما الاتصال يستقر`,
          );
        }
        if (outcome.submissionStatus === 'evaluating') {
          setSyncNote(
            outcome.accepted
              ? 'استلمنا مشروعك\nسنفتح المقطع التالي بعد المراجعة'
              : 'محاولتك محفوظة\nسنرسلها عند استقرار الاتصال',
          );
        }
      } catch (error: unknown) {
        if (!ownsPreparation()) return;
        try {
          assertAccountSessionBoundary(boundary);
        } catch {
          return;
        }
        const changed = projectDraftRevision(error, id);
        if (changed) {
          setRevision(changed);
          setRevisionError('');
          return;
        }
        if (
          error instanceof Error &&
          error.message === 'PROJECT_SUBMISSION_RATE_LIMITED'
        ) {
          const seconds = Math.max(
            1,
            Number(
              (error as Error & {retryAfterSeconds?: number})
                .retryAfterSeconds || 60,
            ),
          );
          Alert.alert(
            'انتظر قليلًا قبل الإرسال',
            `يمكنك إعادة المحاولة بعد ${formatArabicNumber(
              seconds,
            )} ثانية\nملفاتك وتعديلاتك محفوظة على هذا الجهاز`,
          );
          return;
        }
        if (
          error instanceof Error &&
          error.message === 'PROJECT_SUBMISSION_PREVIOUS_ATTEMPT_PENDING'
        ) {
          Alert.alert(
            'نتحقق من المحاولة السابقة',
            `تعديلاتك الجديدة محفوظة على هذا الجهاز\nانتظر تأكيد حالة المحاولة السابقة و${learnerCopy.retry}`,
          );
          return;
        }
        const responseStatus = errorStatus(error);
        setSyncNote('');
        Alert.alert(
          'لم يكتمل التسليم',
          responseStatus === 401
            ? `سجّل الدخول و${learnerCopy.retry}`
            : responseStatus === 403
            ? 'لم يعد هذا المشروع متاحًا لحسابك'
            : responseStatus === 409
            ? `أكمل المحتوى السابق و${learnerCopy.retry}`
            : responseStatus === 422
            ? learnerErrorMessage(error, `راجع تسليمك و${learnerCopy.retry}`)
            : 'حاول تسليم المشروع مرة أخرى',
        );
      }
    },
    [
      draftSession,
      allowedMimeTypes,
      fileSubmissionEnabled,
      normalizedNote,
      hasTextSubmission,
      note,
      maximumFileBytes,
      maximumFileSizeLabel,
      onOutcome,
      onSubmit,
      ownsProject,
      setSelectedFiles,
      textSubmissionEnabled,
    ],
  );

  const submit = useCallback(async () => {
    if (
      !submissionVisitRef.current.interactive ||
      !submissionAllowed ||
      revision ||
      incompatibleDraft ||
      !draftReady ||
      submissionFlightRef.current ||
      pickerFlightRef.current
    ) {
      return;
    }
    const hasFiles = fileSubmissionEnabled && selectedFiles.length > 0;
    if (!hasFiles && !hasTextSubmission) {
      Alert.alert(
        'أضف محاولتك',
        textSubmissionEnabled && fileSubmissionEnabled
          ? 'اكتب ما نفذته أو أضف ملفًا يوضحه'
          : textSubmissionEnabled
          ? 'اكتب ما نفذته'
          : 'أضف ملفًا من الأنواع المطلوبة',
      );
      return;
    }
    const {id, generation} = identityRef.current;
    const flight: SubmissionFlight = {phase: 'preparing'};
    submissionFlightRef.current = flight;
    setSending(true);
    try {
      await submitSelectedFiles(selectedFiles, flight);
    } finally {
      if (ownsProject(id, generation) && submissionFlightRef.current === flight) {
        submissionFlightRef.current = null;
        setSending(false);
      }
    }
  }, [
    draftReady,
    incompatibleDraft,
    revision,
    fileSubmissionEnabled,
    hasTextSubmission,
    ownsProject,
    selectedFiles,
    submissionAllowed,
    submitSelectedFiles,
    textSubmissionEnabled,
  ]);

  const chooseProjectFile = useCallback(async () => {
    if (
      !submissionAllowed ||
      !fileSubmissionEnabled ||
      !draftReady ||
      revision ||
      pickerFlightRef.current ||
      submissionFlightRef.current
    ) {
      return;
    }
    const visit = revisionVisitRef.current;
    if (!visit.active) return;
    const {id, generation} = identityRef.current;
    const ownsPicker = () =>
      revisionVisitRef.current === visit && ownsProject(id, generation);
    const cached: SelectedProjectFile[] = [];
    pickerFlightRef.current = true;
    try {
      const {files, ownerBoundary} = await pickProjectFilesOwned(
        allowedMimeTypes,
        ownsPicker,
        {limit: Math.max(1, maximumFiles - selectedFiles.length)},
      );
      assertAccountSessionBoundary(ownerBoundary);
      if (
        draftSession.boundary?.scope !== ownerBoundary.scope ||
        draftSession.boundary.epoch !== ownerBoundary.epoch
      ) {
        return;
      }
      if (!files.length || !ownsPicker()) return;
      const available = files.slice(
        0,
        Math.max(0, maximumFiles - selectedFiles.length),
      );
      for (const file of available) {
        if (!ownsPicker()) break;
        if (!projectFileMatchesAllowedTypes(file, allowedMimeTypes)) {
          throw new Error('PROJECT_FILE_TYPE_UNSUPPORTED');
        }
        const size = await validateProjectFile(file, maximumFileBytes);
        assertAccountSessionBoundary(ownerBoundary);
        if (!ownsPicker()) break;
        cached.push(
          await cacheProjectDraftFile({...file, size, maximumBytes: maximumFileBytes}, ownerBoundary),
        );
        assertAccountSessionBoundary(ownerBoundary);
      }
      if (!ownsPicker()) {
        await Promise.all(cached.map(removeLearnerDraftFile));
        return;
      }
      setSelectedFiles(current =>
        [...current, ...cached].slice(0, maximumFiles),
      );
    } catch (error: unknown) {
      await Promise.all(cached.map(removeLearnerDraftFile));
      if (!ownsPicker()) return;
      const code = error instanceof Error ? error.message : '';
      if (code === 'ACCOUNT_CHANGED_DURING_REQUEST') return;
      Alert.alert(
        code === 'PROJECT_FILE_TOO_LARGE'
          ? 'حجم الملف كبير'
          : code === 'PROJECT_FILE_TYPE_UNSUPPORTED'
          ? 'صيغة الملف غير مدعومة'
          : 'تعذّر قراءة الملف',
        code === 'PROJECT_FILE_TOO_LARGE'
          ? `الحد الأقصى ${maximumFileSizeLabel}\nاختر نسخة أصغر`
          : code === 'PROJECT_FILE_TYPE_UNSUPPORTED'
          ? `اختر ${PROJECT_SUBMISSION_FORMATS_LABEL}`
          : 'اختر الملف مرة أخرى أو نسخة أصغر',
      );
    } finally {
      if (ownsProject(id, generation)) pickerFlightRef.current = false;
    }
  }, [
    allowedMimeTypes,
    draftSession,
    fileSubmissionEnabled,
    maximumFiles,
    maximumFileBytes,
    maximumFileSizeLabel,
    draftReady,
    ownsProject,
    selectedFiles.length,
    setSelectedFiles,
    revision,
    submissionAllowed,
  ]);

  const removeSubmissionFile = useCallback(
    (file: SelectedProjectFile) => {
      if (!draftSession.ready || submissionFlightRef.current) return;
      setSelectedFiles(current =>
        current.filter(candidate => candidate.uri !== file.uri),
      );
      void removeLearnerDraftFile(file);
    },
    [draftSession, setSelectedFiles],
  );

  const changeNote = useCallback(
    (value: string) => {
      if (draftSession.ready && !submissionFlightRef.current) {
        setNote(truncateToCodePointLimit(value, textLimits.maximum_code_points));
      }
    },
    [draftSession, setNote],
  );

  const reviewUpdatedProject = useCallback(
    async (confirmation?: DraftReplacementConfirmation): Promise<void> => {
      if (!revision || submissionFlightRef.current || pickerFlightRef.current)
        return;
      const visit = revisionVisitRef.current;
      if (!visit.active) return;
      const {id, generation} = identityRef.current;
      const ownsRevisionAction = () =>
        revisionVisitRef.current === visit && ownsProject(id, generation);
      const boundary = draftSession.boundary;
      if (!boundary) return;
      const flight: SubmissionFlight = {phase: 'revision'};
      submissionFlightRef.current = flight;
      setRevisionUpdating(true);
      setRevisionError('');
      try {
        const currentRevision = await resolveLatestProjectDraftRevision(
          id,
          boundary,
        );
        if (!ownsRevisionAction()) return;
        setRevision(currentRevision);
        const result = await prepareProjectDraftDestination({
          sourceProjectId: id,
          revision: currentRevision,
          snapshot: draftSession.snapshot,
          boundary,
          confirmation,
        });
        if (!ownsRevisionAction()) return;
        if (result.kind === 'conflict' && currentRevision.currentProjectId) {
          const destinationId = currentRevision.currentProjectId;
          Alert.alert(
            'توجد مسودة للمشروع المحدّث',
            'هل تريد استبدالها بهذه المسودة\nستبقى نسختك الأصلية محفوظة',
            [
              {text: 'إلغاء', style: 'cancel'},
              {
                text: 'استبدال المسودة',
                onPress: () => {
                  if (ownsRevisionAction())
                    void reviewUpdatedProject({
                      projectId: destinationId,
                      snapshot: result.destinationSnapshot,
                    });
                },
              },
            ],
          );
          return;
        }
        // The original remains durable; only a prepared destination permits the
        // existing course owner to navigate to the current project requirements.
        publishCourseRevisionChange(currentRevision.response);
      } catch {
        if (!ownsRevisionAction()) return;
        try {
          assertAccountSessionBoundary(boundary);
        } catch {
          return;
        }
        setRevisionError(
          `تعذّر تجهيز المسودة\nاترك الصفحة مفتوحة و${learnerCopy.retry}`,
        );
      } finally {
        if (ownsProject(id, generation) && submissionFlightRef.current === flight) {
          submissionFlightRef.current = null;
          setRevisionUpdating(false);
        }
      }
    },
    [draftSession, ownsProject, revision],
  );

  return {
    maximumFileSizeLabel,
    shortNoteMinimum:
      textSubmissionEnabled && note && !hasEnoughText && (!fileSubmissionEnabled || !selectedFiles.length)
        ? Math.max(1, minimumGraphemes, reportMinimum)
        : undefined,
    revisionMessage: revision
      ? revisionError ||
        (revision.currentProjectId
          ? 'تغيّرت متطلبات المشروع\nراجع النسخة المحدّثة قبل التسليم'
          : 'لم يعد هذا المشروع ضمن الكورس\nراجع مسودتك هنا قبل فتح الكورس المحدّث')
      : '',
    revisionUpdating,
    canReviewUpdatedProject: Boolean(revision),
    revisionActionLabel: revision?.currentProjectId
      ? 'راجع المشروع المحدّث'
      : 'افتح الكورس المحدّث',
    reviewUpdatedProject: () => reviewUpdatedProject(),
    draftCompatibilityMessage: incompatibleDraft
      ? 'بعض محتوى المسودة لا يناسب المتطلبات الحالية\nعدّل النص أو أزل الملفات غير المناسبة قبل التسليم'
      : '',
    changeNote,
    chooseProjectFile,
    draftSaveError,
    draftRestoreError,
    retryDraftRestore,
    editRetry: () => setEditingRetry(true),
    filePickerDisabled,
    fileTypesLabel,
    journeyState,
    fileSubmissionEnabled,
    maximumFiles,
    note,
    removeSubmissionFile,
    selectedFiles,
    sending,
    submissionAllowed,
    submit,
    submitDisabled,
    syncNote,
    textSubmissionEnabled,
  };
};
