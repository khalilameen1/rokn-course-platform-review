import {httpFailureOf} from '../../../constants/apiHttpError';
import {learnerCopy} from '../../../constants/learnerCopy';

export function savedActionError(error: unknown, action = 'معرفناش نحدّث المحفوظات') {
  if (error instanceof Error && error.message === 'FOLDER_NAME_REQUIRED') return 'اكتب اسم القائمة';
  const {status, data} = httpFailureOf(error);
  if (status >= 400 && status < 500 && status !== 408) {
    return typeof data.message === 'string' && /[\u0600-\u06ff]/u.test(data.message)
      ? data.message : action;
  }
  return action + '\n' + learnerCopy.networkRetry;
}
