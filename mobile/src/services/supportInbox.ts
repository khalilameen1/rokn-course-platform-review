import {publicRequest} from '../constants/api';
import {payload} from './api/responseDecoding';
import {captureAccountSessionBoundary, assertAccountSessionBoundary} from './accountStorage';

export async function openSupportInbox(signal: AbortSignal): Promise<string> {
  const owner = await captureAccountSessionBoundary();
  assertAccountSessionBoundary(owner);
  if (!owner.scope.startsWith('user-')) throw new Error('SUPPORT_REQUIRES_ACCOUNT');
  const response = await publicRequest.post('support/widget-session', {}, {signal});
  assertAccountSessionBoundary(owner);
  const {open_url} = payload<{open_url?: string}>(response);
  if (!open_url) throw new Error('INVALID_SUPPORT_SESSION');
  const url = new URL(open_url);
  const local = __DEV__ && ['localhost', '127.0.0.1', '10.0.2.2'].includes(url.hostname) && url.protocol === 'http:';
  if ((!local && url.protocol !== 'https:') || url.username || url.password || !/\/support\/open\/[A-Za-z0-9]{64}$/.test(url.pathname)) {
    throw new Error('INVALID_SUPPORT_SESSION');
  }
  return url.href;
}
