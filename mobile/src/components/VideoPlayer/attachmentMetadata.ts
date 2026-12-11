import mime from 'mime';
import type {CourseAttachment} from './types';
import {safeFilenameStem} from '../../utils/unicodeText';

export type AttachmentMetadata = {
  url: string;
  statusCode: number;
  contentType?: string;
  contentDisposition?: string;
  contentLength?: number;
};

export const attachmentResponseIsHtml = (contentType?: string): boolean =>
  ['text/html', 'application/xhtml+xml'].includes(
    String(contentType || '')
      .split(';')[0]
      .trim()
      .toLowerCase(),
  );

export const attachmentPrefixIsHtml = (prefix: string): boolean => {
  // RNFS ascii reads preserve raw bytes without trying to decode binary files.
  // Keep BOM-prefixed host pages detectable in that bounded byte string too.
  const sample = /^(?:\xFF\xFE|\xFE\xFF)/.test(prefix)
    ? prefix.slice(2).split('\x00').join('')
    : prefix;
  return /^\s*(?:\uFEFF|\xEF\xBB\xBF)?\s*(?:<!doctype\s+html|<html\b|<head\b|<body\b)/i.test(
    sample,
  );
};

/**
 * Quoted-string handling adapted from Mozilla PDF.js, Copyright 2017 Mozilla
 * Foundation, Apache-2.0 (scripts/licenses/pdfjs-LICENSE). Upstream revision
 * cd8c463ed968de8fe10e138fa73e982e11645acd, src/display/content_disposition.js.
 * Walk parameters in order so a semicolon inside a quoted value stays literal.
 * Use decodeURIComponent for UTF-8 extended names on Hermes.
 */
export const attachmentHeaderFilename = (
  disposition?: string,
): string | undefined => {
  if (!disposition || /[\r\n]/.test(disposition)) return undefined;
  const parameters = /(?:^|;)\s*([^;=\s]+)\s*=\s*(?:"((?:[^"\\]|\\.)*)"|([^";]*))/g;
  let plain: string | undefined;
  for (const match of disposition.matchAll(parameters)) {
    const key = match[1].toLowerCase();
    const value = match[2] !== undefined
      ? match[2].replace(/\\(.)/g, '$1')
      : match[3].trim();
    if (key === 'filename' && value) plain ??= value;
    if (key !== 'filename*') continue;
    const encoded = /^utf-8'[^']*'(.+)$/i.exec(value)?.[1];
    if (encoded) {
      try {
        return decodeURIComponent(encoded);
      } catch {
        // Keep looking for the plain name if the extended value is malformed.
      }
    }
  }
  return plain;
};

export const safeAttachmentName = (value: string): string => {
  const basename = value.split(/[\\/]/).pop() || '';
  const extension = /\.([a-z0-9]{1,10})$/i.exec(basename)?.[1];
  const stem = safeFilenameStem(
    extension ? basename.slice(0, -(extension.length + 1)) : basename,
  );
  return `${stem || 'rokn-attachment'}${
    extension ? `.${extension.toLowerCase()}` : ''
  }`;
};

const genericMime = 'application/octet-stream';

const mediaType = (value?: string) =>
  (value || '').split(';', 1)[0].trim().toLowerCase();

const attachmentExtension = (value?: string) => {
  const type = mediaType(value);
  if (!type.includes('/')) {
    const ext = type.replace(/^\./, '');
    if (ext === 'jpeg') return 'jpg';
    if (ext === 'plain') return 'txt';
    return /^[a-z0-9]{1,8}$/.test(ext) ? ext : '';
  }
  if (type === genericMime) return '';
  if (type === 'application/x-zip-compressed') return 'zip';
  const extension = mime.getExtension(type);
  return extension === 'jpeg' ? 'jpg' : extension || '';
};

export const mimeTypeFor = (attachment: CourseAttachment, fileName: string) => {
  const supplied = mediaType(attachment.mimeType || attachment.fileType);
  if (supplied.includes('/') && supplied !== genericMime) return supplied;
  return mime.getType(fileName) || genericMime;
};

export const attachmentDisplayType = (attachment: CourseAttachment): string | undefined => {
  if (attachment.fileType) return attachment.fileType;
  if (!attachment.external || !attachment.sourceUrl) return undefined;
  try {
    const path = new URL(attachment.sourceUrl).pathname;
    const type = mime.getType(path);
    // A link to a host's viewer or download script does not identify the file.
    if (!type || attachmentResponseIsHtml(type) || /php|javascript|cgi|asp/i.test(type)) return undefined;
    return path.match(/\.([a-z\d]{1,5})$/i)?.[1];
  } catch {
    return undefined;
  }
};

export const safeFileName = (attachment: CourseAttachment) => {
  const fromUrl = attachment.url.split(/[?#]/, 1)[0].split('/').pop() || '';
  let name = attachment.fileName;
  if (!name && /\.[a-z0-9]{1,8}$/i.test(fromUrl)) {
    try {
      name = decodeURIComponent(fromUrl);
    } catch {
      name = fromUrl;
    }
  }
  name = name || attachment.title || `rokn-${attachment.id}`;
  if (/\.[a-z0-9]{1,10}$/i.test(name)) return safeAttachmentName(name);
  const extension =
    attachmentExtension(attachment.mimeType) || attachmentExtension(attachment.fileType);
  const stem = safeAttachmentName(name);
  return extension ? `${stem}.${extension}` : stem;
};
