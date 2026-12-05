import {queryOptions} from '@tanstack/react-query';
import {hasSession} from '../roknApi';
import {accountQueryKeys} from './queryKeys';

export const accountSessionQuery = (
  scope: string | null,
  surface: 'account' | 'course' = 'account',
) =>
  queryOptions({
    queryKey: accountQueryKeys(scope).session(),
    enabled: scope !== null,
    staleTime: 0,
    ...(surface === 'course'
      ? {queryFn: () => hasSession().catch(() => false)}
      : {queryFn: () => hasSession(), refetchOnWindowFocus: false}),
  });
