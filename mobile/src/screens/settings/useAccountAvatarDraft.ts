import {isAccountChangedDuringRequest} from '../../services/accountSessionErrors';
import {useCallback, useRef, useState, type RefObject} from 'react';
import {Alert} from 'react-native';
import {launchImageLibrary} from 'react-native-image-picker';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
} from '../../services/accountStorage';
import {showMediaPickerFailure} from '../../services/mediaPickerErrors';
import {
  cacheLearnerDraftFile,
  removeLearnerDraftFile,
  type LearnerDraftFile,
} from '../../services/learnerDraftFiles';

const discardAvatar = (file: Parameters<typeof removeLearnerDraftFile>[0]) => {
  void removeLearnerDraftFile(file).catch(() => undefined);
};

type AvatarPickerOptions = {
  mountedRef: RefObject<boolean>;
  ownsVisit: () => boolean;
  canChoose: () => boolean;
  onSelect: (uri: string) => void;
};

export function useAccountAvatarDraft({
  mountedRef,
  ownsVisit,
  canChoose,
  onSelect,
}: AvatarPickerOptions) {
  const [preparingAvatar, setPreparingAvatar] = useState(false);
  const avatarUploadRef = useRef<LearnerDraftFile | undefined>(undefined);
  // Keep one native picker/copy flight across focus changes.
  const pickerFlightRef = useRef<symbol | null>(null);
  const currentDraft = useCallback(() => avatarUploadRef.current, []);
  const releaseDraft = useCallback((file: LearnerDraftFile | undefined) => {
    discardAvatar(file);
    if (avatarUploadRef.current === file) avatarUploadRef.current = undefined;
  }, []);

  const chooseAvatar = async () => {
    if (!canChoose() || !ownsVisit() || pickerFlightRef.current) return;
    const token = Symbol('account-avatar-preparation');
    pickerFlightRef.current = token;
    setPreparingAvatar(true);
    const ownsSelection = () =>
      ownsVisit() && pickerFlightRef.current === token;
    let cachedSelection: LearnerDraftFile | undefined;
    try {
      const pickerBoundary = await captureAccountSessionBoundary();
      assertAccountSessionBoundary(pickerBoundary);
      if (!ownsSelection()) return;
      const result = await launchImageLibrary({
        mediaType: 'photo',
        selectionLimit: 1,
        quality: 0.8,
      });
      assertAccountSessionBoundary(pickerBoundary);
      if (!ownsSelection() || result.didCancel) return;
      if (result.errorCode) {
        showMediaPickerFailure(result.errorCode);
        return;
      }
      const asset = result.assets?.[0];
      if (asset?.fileSize && asset.fileSize > 2 * 1024 * 1024) {
        Alert.alert('الصورة كبيرة', 'اختر صورة أصغر من ٢ ميجابايت');
        return;
      }
      if (asset?.uri) {
        const cached = await cacheLearnerDraftFile(
          'avatar',
          {
            uri: asset.uri,
            type: asset.type,
            fileName: asset.fileName,
            size: asset.fileSize,
          },
          2 * 1024 * 1024,
          pickerBoundary,
        );
        cachedSelection = cached;
        assertAccountSessionBoundary(pickerBoundary);
        if (!ownsSelection()) {
          discardAvatar(cached);
          cachedSelection = undefined;
          return;
        }
        const previous = avatarUploadRef.current;
        // Transfer file ownership before React renders or saving is unlocked.
        avatarUploadRef.current = cached;
        onSelect(cached.uri);
        cachedSelection = undefined;
        discardAvatar(previous);
      }
    } catch (error: unknown) {
      discardAvatar(cachedSelection);
      if (isAccountChangedDuringRequest(error))
        return;
      if (ownsSelection()) {
        showMediaPickerFailure(
          typeof error === 'object' && error && 'errorCode' in error
            ? String(error.errorCode)
            : undefined,
        );
      }
    } finally {
      if (pickerFlightRef.current === token) {
        pickerFlightRef.current = null;
        if (mountedRef.current) setPreparingAvatar(false);
      }
    }
  };

  return {
    chooseAvatar,
    preparingAvatar,
    isPicking: () => pickerFlightRef.current !== null,
    currentDraft,
    releaseDraft,
  };
}
