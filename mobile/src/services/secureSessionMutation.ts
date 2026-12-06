import pLimit from 'p-limit';

export let serializeSecureSessionMutation = pLimit(1);

export const resetSecureSessionMutationForTests = () => {
  serializeSecureSessionMutation = pLimit(1);
};
