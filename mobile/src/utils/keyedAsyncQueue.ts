import pLimit from 'p-limit';

/**
 * Serializes operations for a key within one JS runtime. Each owner creates its
 * own queue; unrelated keys and owners remain independent. This is not a
 * cross-process lock. An operation must not await another operation on its key.
 */
export function createKeyedAsyncQueue() {
  const queues = new Map<
    string,
    {limit: ReturnType<typeof pLimit>; tail: Promise<void>}
  >();

  const run = <T>(key: string, operation: () => Promise<T>): Promise<T> => {
    const queue = queues.get(key) ?? {
      limit: pLimit(1),
      tail: Promise.resolve(),
    };
    const result = queue.limit(operation);
    // A failed operation rejects its caller, not the next operation in line.
    const tail = result.then(
      () => undefined,
      () => undefined,
    );
    queue.tail = tail;
    queues.set(key, queue);
    void tail.then(() => {
      if (queues.get(key)?.tail === tail) queues.delete(key);
    });
    return result;
  };

  return Object.assign(run, {
    // Snapshot the already queued work without reserving a slot for a read.
    // Later operations and other keys do not extend this barrier.
    waitForAllPending: () => Promise.all(Array.from(queues.values(), queue => queue.tail)),
    waitForPending: (key: string): Promise<void> =>
      queues.get(key)?.tail ?? Promise.resolve(),
  });
}
