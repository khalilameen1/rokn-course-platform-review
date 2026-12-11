import {isAccountChangedDuringRequest} from '../../services/accountSessionErrors';
import policy from '../../config/contracts/feedback_screenshot.json';
import {toArabicDigits} from '../../constants/arabicFormatting';
import {Alert} from 'react-native';
import {launchImageLibrary, PhotoQuality} from 'react-native-image-picker';

import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
} from '../../services/accountStorage';
import {
  cacheLearnerDraftFile,
  removeLearnerDraftFile,
} from '../../services/learnerDraftFiles';
import {showMediaPickerFailure} from '../../services/mediaPickerErrors';
import type {FeedbackAttachment} from '../../services/productFeedback';

const MAX_SCREENSHOT_BYTES = policy.max_kib * 1024;

export const pickFeedbackScreenshot = async (
  isCurrent: () => boolean = () => true,
): Promise<FeedbackAttachment | undefined> => {
  let cachedSelection: FeedbackAttachment | undefined;
  try {
    if (!isCurrent()) return undefined;
    const boundary = await captureAccountSessionBoundary();
    assertAccountSessionBoundary(boundary);
    if (!isCurrent()) return undefined;
    const result = await launchImageLibrary({
      mediaType: 'photo',
      quality: 0.8 as PhotoQuality,
      selectionLimit: 1,
    });
    assertAccountSessionBoundary(boundary);
    if (!isCurrent()) return undefined;
    if (result.didCancel) return undefined;
    if (result.errorCode) {
      showMediaPickerFailure(result.errorCode);
      return undefined;
    }

    const asset = result.assets?.[0];
    if (!asset?.uri) return undefined;
    const size = Number(asset.fileSize);
    if (size > MAX_SCREENSHOT_BYTES) {
      Alert.alert('الصورة كبيرة', 'الحد الأقصى ' + toArabicDigits(policy.max_kib / 1024) + ' ميجابايت');
      return undefined;
    }

    if (size > 0 && size < policy.min_kib * 1024) {
      Alert.alert('الصورة صغيرة جدًا', 'اختر لقطة شاشة أخرى');
      return undefined;
    }
    const type = asset.type?.toLowerCase().replace(/^image\/jpg$/, 'image/jpeg');
    if (type?.startsWith('image/') && !Object.values(policy.formats).includes(type)) {
      Alert.alert('صيغة الصورة غير مدعومة', 'الصيغ المقبولة ' + Object.keys(policy.formats).join(' أو ').toUpperCase());
      return undefined;
    }
    if ((asset.width ?? 0) > policy.max_width || (asset.height ?? 0) > policy.max_height) {
      Alert.alert('أبعاد الصورة كبيرة', 'الحد الأقصى ' + toArabicDigits(policy.max_width) + ' × ' + toArabicDigits(policy.max_height) + ' بكسل');
      return undefined;
    }

    cachedSelection = await cacheLearnerDraftFile(
      'feedback',
      {
        fileName: asset.fileName,
        size: asset.fileSize,
        type: asset.type,
        uri: asset.uri,
      },
      MAX_SCREENSHOT_BYTES,
      boundary,
    );
    assertAccountSessionBoundary(boundary);
    if (!isCurrent()) {
      await removeLearnerDraftFile(cachedSelection).catch(() => undefined);
      return undefined;
    }

    return cachedSelection;
  } catch (error: unknown) {
    await removeLearnerDraftFile(cachedSelection).catch(() => undefined);
    if (!isCurrent()) return undefined;
    if (isAccountChangedDuringRequest(error)) {
      return undefined;
    }
    showMediaPickerFailure(
      typeof error === 'object' && error && 'errorCode' in error
        ? String(error.errorCode)
        : undefined,
    );
    return undefined;
  }
};
