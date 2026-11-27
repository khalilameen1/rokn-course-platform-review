import {getCurrentAccountStorageScope} from '../../../services/accountStorage';
import {clearAccountLearnerDraftFiles} from '../../../services/learnerDraftFiles';
import {resetPlaybackRuntimeState} from './playback';
import {quiesceProjectSubmissionRuntime} from './projectSubmissionOutbox';
import {learningNavigationHandoff} from './navigationHandoff';

export const quiesceLearningRuntime = () => {
  learningNavigationHandoff.clear();
  resetPlaybackRuntimeState();
  quiesceProjectSubmissionRuntime();
};

export const clearCurrentAccountLearningFiles = async (
  accountScope?: string,
) => {
  quiesceLearningRuntime();
  const scope = accountScope || (await getCurrentAccountStorageScope());
  if (!/^[a-z0-9_-]+$/i.test(scope)) {
    throw new Error('INVALID_ACCOUNT_STORAGE_SCOPE');
  }
  await clearAccountLearnerDraftFiles(scope);
};
