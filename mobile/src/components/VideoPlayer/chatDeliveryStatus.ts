export const remoteChatStatuses = [
  'queued',
  'sent',
  'streaming',
  'completed',
  'failed',
  'cancelled',
] as const;

export type RemoteChatStatus = (typeof remoteChatStatuses)[number];
const knownStatuses = new Set<string>(remoteChatStatuses);

export const isRemoteChatStatus = (value: string): value is RemoteChatStatus =>
  knownStatuses.has(value);
