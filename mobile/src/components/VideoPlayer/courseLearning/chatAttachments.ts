import {cleanUnicodeText} from '../../../utils/unicodeText';
import type {ChatAttachmentDraft} from '../types';
import {asArray, type DataRecord, valueAsString} from './shared';

export const attachmentDownloadLink = (file: DataRecord) => ({
  downloadUrl: valueAsString(file.download_url) || undefined,
  downloadExpiresAt: valueAsString(file.download_url_expires_at) || undefined,
});

export const readChatAttachments = (value: unknown): ChatAttachmentDraft[] =>
  asArray<DataRecord>(value).map(file => ({
    uri: '',
    name: cleanUnicodeText(valueAsString(file.name, 'مرفق'), false),
    type: valueAsString(file.mime_type, 'application/octet-stream'),
    size: Number(file.size_bytes) || undefined,
    uploadId: valueAsString(file.id),
    serverId: valueAsString(file.id),
    ...attachmentDownloadLink(file),
  }));
