export const ACCOUNT_CHANGED_DURING_REQUEST = 'ACCOUNT_CHANGED_DURING_REQUEST';
export const ACCOUNT_SESSION_CHANGED = 'ACCOUNT_SESSION_CHANGED';

const ownershipErrorCodes = new Set<string>([
  ACCOUNT_CHANGED_DURING_REQUEST,
  ACCOUNT_SESSION_CHANGED,
]);

export const isAccountChangedDuringRequest = (error: unknown): boolean =>
  error instanceof Error && error.message === ACCOUNT_CHANGED_DURING_REQUEST;

export const isAccountSessionBoundaryError = (error: unknown): boolean =>
  error instanceof Error && ownershipErrorCodes.has(error.message);

/** Transport diagnostics can wrap the ownership code in surrounding words. */
export const hasAccountSessionChangeCode = (diagnostic: string): boolean =>
  diagnostic.split(/\s+/).some(word => ownershipErrorCodes.has(word));
