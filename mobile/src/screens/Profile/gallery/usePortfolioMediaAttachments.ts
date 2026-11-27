import {useCallback} from 'react';
import {Alert} from 'react-native';
import {launchImageLibrary, type MediaType} from 'react-native-image-picker';
import {
  assertAccountSessionBoundary,
  type AccountSessionBoundary,
} from '../../../services/accountStorage';
import {assertPortfolioUploadAccess} from '../../../services/roknApi';
import {
  listPortfolioMediaUploads,
  setPortfolioMediaUploadsPaused,
  type PortfolioMediaOutboxEntry,
} from '../../../services/portfolioMediaOutbox';
import {
  stagePortfolioMediaFiles,
  uploadPortfolioMediaFiles,
} from '../../../services/portfolioMediaUpload';
import {showMediaPickerFailure} from '../../../services/mediaPickerErrors';
import {
  showPortfolioUploadGate,
  type PortfolioSubscriptionAction,
} from '../../../components/portfolioUploadGate';
import {learnerErrorMessage} from '../../../utils/errorPayload';
import {secureRandomUuid} from '../../../utils/secureRandom';
import {portfolioMediaSlots} from '../portfolioState';
import {
  isPortfolioAccountChangedError,
  PORTFOLIO_PICKER_IMAGE_OPTIONS,
} from './portfolioModel';
import type {usePortfolioPublication} from './usePortfolioPublication';
import type {usePortfolioProjectSelection} from './usePortfolioProjectSelection';
import type {PortfolioUploadProgress} from '../../../services/portfolioUploadProgress';
import type {usePortfolioUploadSession} from './usePortfolioUploadSession';
import {learnerCopy} from '../../../constants/learnerCopy';

type Options = {
  selection: ReturnType<typeof usePortfolioProjectSelection>;
  uploadSession: ReturnType<typeof usePortfolioUploadSession>;
  finalizeAfterUpload: ReturnType<
    typeof usePortfolioPublication
  >['finalizeAfterUpload'];
  captureBoundary: () => Promise<AccountSessionBoundary>;
  onSubscriptions?: PortfolioSubscriptionAction;
  mountedRef: React.RefObject<boolean>;
  mutationFlightRef: React.RefObject<symbol | null>;
  uploadFlightRef: React.MutableRefObject<symbol | null>;
  beginMutation: (showSaving?: boolean) => symbol | null;
  finishMutation: (flight: symbol) => void;
  saving: boolean;
  setSaving: (saving: boolean) => void;
  setUploadPreparing: (preparing: boolean) => void;
  setMediaUploadProgress: (progress: PortfolioUploadProgress) => void;
};

export function usePortfolioMediaAttachments({
  selection,
  uploadSession,
  finalizeAfterUpload,
  captureBoundary,
  onSubscriptions,
  mountedRef,
  mutationFlightRef,
  uploadFlightRef,
  beginMutation,
  finishMutation,
  saving,
  setSaving,
  setUploadPreparing,
  setMediaUploadProgress,
}: Options) {
  const {
    applyUploadedMedia,
    closeSelection,
    detailGenerationRef,
    reconcileProject,
    selectedRef,
  } = selection;
  const {begin: beginUpload, end: endUpload} = uploadSession;
  const beginUploadMutation = useCallback(
    (showSaving = true) => {
      const flight = beginMutation(showSaving);
      if (flight) {
        uploadFlightRef.current = flight;
        setUploadPreparing(true);
      }
      return flight;
    },
    [beginMutation, uploadFlightRef, setUploadPreparing],
  );

  const ownsSelectedUpload = useCallback(
    (projectId: string, generation: number, flight: symbol) =>
      mountedRef.current &&
      mutationFlightRef.current === flight &&
      uploadFlightRef.current === flight &&
      detailGenerationRef.current === generation &&
      selectedRef.current?.id === projectId,
    [
      detailGenerationRef,
      mountedRef,
      mutationFlightRef,
      selectedRef,
      uploadFlightRef,
    ],
  );

  const uploadSelectedEntries = useCallback(
    async (
      projectId: string,
      entries: PortfolioMediaOutboxEntry[],
      boundary: AccountSessionBoundary,
      generation: number,
      flight: symbol,
    ) => {
      assertAccountSessionBoundary(boundary);
      if (!ownsSelectedUpload(projectId, generation, flight)) return;
      beginUpload(projectId, boundary);
      const {
        discardedFiles,
        interrupted,
        paused: pausedResult,
      } = await uploadPortfolioMediaFiles({
        boundary,
        entries,
        onProgress: progress => {
          assertAccountSessionBoundary(boundary);
          if (
            mountedRef.current &&
            mutationFlightRef.current === flight &&
            detailGenerationRef.current === generation &&
            selectedRef.current?.id === projectId
          )
            setMediaUploadProgress(progress);
        },
        onUploaded: (uploadedProjectId, uploaded) =>
          applyUploadedMedia(uploadedProjectId, uploaded, generation),
      });
      const paused = (await endUpload()) || pausedResult === true;
      if (interrupted && !paused && mountedRef.current)
        Alert.alert(
          'لم يكتمل الرفع',
          'احتفظنا بالملفات وسنكملها عند فتح المشروع',
        );
      else if (discardedFiles && mountedRef.current)
        Alert.alert(
          'لم تُرفع بعض الملفات',
          `اختر صورة أو فيديو آخر و${learnerCopy.retry}`,
        );
      if (!interrupted && !paused) {
        try {
          await finalizeAfterUpload(projectId, boundary, {
            ownsMutation: true,
          });
        } catch (error) {
          if (isPortfolioAccountChangedError(error)) throw error;
          await reconcileProject(projectId, boundary, generation).catch(
            () => undefined,
          );
          assertAccountSessionBoundary(boundary);
          if (mountedRef.current)
            Alert.alert(
              'اكتمل رفع الملفات',
              'تعذّر تجهيز المشروع للمشاركة\nاضغط إتمام المشروع',
            );
        }
      }
    },
    [
      beginUpload,
      mutationFlightRef,
      setMediaUploadProgress,
      endUpload,
      applyUploadedMedia,
      detailGenerationRef,
      finalizeAfterUpload,
      mountedRef,
      ownsSelectedUpload,
      reconcileProject,
      selectedRef,
    ],
  );

  const resumeSelectedUploads = useCallback(async () => {
    const current = selectedRef.current;
    if (!current || saving || mutationFlightRef.current) return;
    const flight = beginUploadMutation();
    if (!flight) return;
    const projectId = current.id;
    const generation = detailGenerationRef.current;
    try {
      const boundary = await captureBoundary();
      if (!ownsSelectedUpload(projectId, generation, flight)) return;
      await assertPortfolioUploadAccess(boundary);
      assertAccountSessionBoundary(boundary);
      if (!ownsSelectedUpload(projectId, generation, flight)) return;
      await setPortfolioMediaUploadsPaused(projectId, false, boundary);
      const entries = await listPortfolioMediaUploads(projectId, boundary);
      assertAccountSessionBoundary(boundary);
      await uploadSelectedEntries(
        projectId,
        entries,
        boundary,
        generation,
        flight,
      );
    } catch (error) {
      if (!isPortfolioAccountChangedError(error) && mountedRef.current) {
        if (showPortfolioUploadGate(error, onSubscriptions, closeSelection))
          return;
        Alert.alert(
          'تعذّر استكمال الرفع',
          learnerErrorMessage(error, learnerCopy.retry),
        );
      }
    } finally {
      await endUpload();
      finishMutation(flight);
    }
  }, [
    beginUploadMutation,
    mutationFlightRef,
    captureBoundary,
    closeSelection,
    detailGenerationRef,
    finishMutation,
    mountedRef,
    onSubscriptions,
    ownsSelectedUpload,
    saving,
    selectedRef,
    uploadSelectedEntries,
    endUpload,
  ]);

  const addSelectedMedia = useCallback(async () => {
    const current = selectedRef.current;
    if (!current || saving || mutationFlightRef.current) return;
    const flight = beginUploadMutation(false);
    if (!flight) return;
    const projectId = current.id;
    const generation = detailGenerationRef.current;
    try {
      const boundary = await captureBoundary();
      if (!ownsSelectedUpload(projectId, generation, flight)) return;
      await assertPortfolioUploadAccess(boundary);
      assertAccountSessionBoundary(boundary);
      if (!ownsSelectedUpload(projectId, generation, flight)) return;
      if ((await listPortfolioMediaUploads(projectId, boundary)).length) {
        if (mountedRef.current)
          Alert.alert('الرفع غير مكتمل', 'أكمل رفع الملفات أولاً');
        return;
      }
      if (!ownsSelectedUpload(projectId, generation, flight)) return;
      const result = await launchImageLibrary({
        mediaType: 'mixed' as MediaType,
        selectionLimit: Math.max(1, portfolioMediaSlots(current)),
        ...PORTFOLIO_PICKER_IMAGE_OPTIONS,
      });
      assertAccountSessionBoundary(boundary);
      if (!ownsSelectedUpload(projectId, generation, flight)) return;
      if (result.errorCode) {
        showMediaPickerFailure(result.errorCode);
        return;
      }
      const assets = (result.assets || []).filter(asset => asset.uri);
      if (!assets.length) return;
      setSaving(true);
      const staged = await stagePortfolioMediaFiles({
        boundary,
        projectId,
        requestIdAt: () => secureRandomUuid(),
        sources: assets.map(asset => ({
          uri: String(asset.uri),
          type: asset.type,
          fileName: asset.fileName,
          size: asset.fileSize,
        })),
      });
      await uploadSelectedEntries(
        projectId,
        staged,
        boundary,
        generation,
        flight,
      );
    } catch (error: unknown) {
      if (!isPortfolioAccountChangedError(error) && mountedRef.current) {
        if (showPortfolioUploadGate(error, onSubscriptions, closeSelection))
          return;
        Alert.alert(
          'تعذّر رفع الملف',
          learnerErrorMessage(error, learnerCopy.retry),
        );
      }
    } finally {
      await endUpload();
      finishMutation(flight);
    }
  }, [
    beginUploadMutation,
    mutationFlightRef,
    captureBoundary,
    closeSelection,
    detailGenerationRef,
    finishMutation,
    mountedRef,
    onSubscriptions,
    ownsSelectedUpload,
    saving,
    setSaving,
    selectedRef,
    uploadSelectedEntries,
    endUpload,
  ]);

  return {addSelectedMedia, resumeSelectedUploads};
}
