import memoize from 'lodash/memoize';
import type {AccountSessionBoundary} from '../../../services/accountStorage';

export const createSingleFlight = <T>() => {
  const run = memoize((key: string, operation: () => Promise<T>) => {
    const flight = operation();
    const release = () => {
      if (run.cache.get(key) === flight) run.cache.delete(key);
    };
    flight.then(release, release);
    return flight;
  });
  return run;
};

export const ownerKey = (boundary: AccountSessionBoundary) =>
  `${boundary.scope}:${boundary.epoch}`;
