import {QueryObserver} from '@tanstack/react-query';
import {queryClient} from '../../../services/query/queryClient';

let visit = 0;

// A visit owns its polling budget. Only the next delay is cached, never a student's report.
export function observeProjectRead(
  key: readonly string[],
  read: (signal: AbortSignal) => Promise<number | false>,
  firstDelay?: number,
) {
  const observer = new QueryObserver<number | false>(queryClient, {
    queryKey: ['project-poll', ...key, ++visit],
    queryFn: ({signal}) => read(signal),
    initialData: firstDelay,
    gcTime: 0,
    staleTime: Infinity,
    retry: false,
    refetchOnReconnect: false,
    refetchOnWindowFocus: false,
    refetchInterval: query =>
      query.state.fetchStatus === 'idle' ? query.state.data ?? false : false,
  });
  return observer.subscribe(() => {});
}
