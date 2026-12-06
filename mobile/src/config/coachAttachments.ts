/** Older servers omitted the trainer upload limit and accepted up to 8 MiB. */
export const coachAttachmentByteLimit = (value?: number) =>
  typeof value === 'number' && Number.isSafeInteger(value) && value >= 1024
    ? Math.floor(value / 1024) * 1024
    : 8 * 1024 * 1024;
