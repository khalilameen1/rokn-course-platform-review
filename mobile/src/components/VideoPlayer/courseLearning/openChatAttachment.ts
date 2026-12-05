import {getAiInputAttachment} from '../../../services/api/courseChat';
import {
  assertAccountSessionBoundary,
  type AccountSessionBoundary,
} from '../../../services/accountStorage';
import {openExternalUrlOnce} from '../../../services/systemActions';
import type {ChatAttachmentDraft} from '../types';
import {attachmentDownloadLink} from './chatAttachments';
import {asRecord} from './shared';

export async function openChatAttachment(
  file: ChatAttachmentDraft,
  boundary: AccountSessionBoundary,
  scope: 'course' | 'project',
  validateId?: (id: string) => string,
): Promise<void> {
  const unavailable =
    scope === 'course'
      ? 'CHAT_ATTACHMENT_UNAVAILABLE'
      : 'PROJECT_ATTACHMENT_UNAVAILABLE';
  const expiresAt = Date.parse(file.downloadExpiresAt || '');
  let url = file.downloadUrl;
  if (!url || !Number.isFinite(expiresAt) || expiresAt <= Date.now() + 15_000) {
    if (!file.serverId) throw new Error(unavailable);
    const response = await getAiInputAttachment(
      validateId ? validateId(file.serverId) : file.serverId,
    );
    assertAccountSessionBoundary(boundary);
    url = attachmentDownloadLink(
      asRecord(asRecord(response?.data).data),
    ).downloadUrl;
  }
  if (!url) throw new Error(unavailable);
  assertAccountSessionBoundary(boundary);
  const prefix =
    scope === 'course' ? 'course-chat-attachment' : 'project-input-attachment';
  await openExternalUrlOnce(
    url,
    undefined,
    `${prefix}:${file.serverId || file.uploadId || url}`,
  );
}
