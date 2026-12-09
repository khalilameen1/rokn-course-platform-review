import bundledPages from '../content/publicPages.ar.json';
import {isServerTimestampFresh} from '../utils/serverClock';

export type PublicContentPage = keyof typeof bundledPages;

export type PublicContentDocument = {
  title: string;
  managedHtml?: string;
  intro_title: string;
  intro_text: string;
  sections: {title: string; body: string[]}[];
  closing: string;
  last_updated: string;
  contact_label: string;
};

export type CachedPublicContent = {
  document: PublicContentDocument;
  savedAt: number;
};

export const PUBLIC_CONTENT_MAX_AGE = 24 * 60 * 60 * 1000;

const plainText = (value: unknown): string =>
  typeof value === 'string' ? value.trim() : '';

const record = (value: unknown): Record<string, unknown> =>
  value && typeof value === 'object' && !Array.isArray(value)
    ? (value as Record<string, unknown>)
    : {};

const paragraphs = (value: unknown): string[] =>
  (Array.isArray(value) ? value : [value]).map(plainText).filter(Boolean);

export const bundledPublicContent = (
  page: PublicContentPage,
): PublicContentDocument => parsePublicContent(bundledPages[page])!;

export const parsePublicContent = (
  value: unknown,
): PublicContentDocument | null => {
  const content = record(value);
  const title = plainText(content.title);
  if (!title || !Array.isArray(content.sections)) return null;
  const sections = content.sections.map(sectionValue => {
    const section = record(sectionValue);
    return {
      title: plainText(section.title),
      body: [
        ...paragraphs(section.body),
        ...paragraphs(section.points),
        ...paragraphs(section.footer),
      ],
    };
  });
  if (!sections.length || sections.some(section => !section.body.length)) {
    return null;
  }
  return {
    title,
    managedHtml: plainText(content.managedHtml) || undefined,
    intro_title: plainText(content.intro_title),
    intro_text: plainText(content.intro_text),
    sections,
    closing: plainText(content.closing || content.final_acknowledgement),
    last_updated: plainText(content.last_updated),
    contact_label: plainText(content.contact_label) || 'تواصل معنا',
  };
};

export const responseDocument = (
  value: unknown,
  page: PublicContentPage,
): PublicContentDocument | null => {
  const data = record(value);
  const managedBody = plainText(data.managed_body);
  if (data.source === 'dashboard' && managedBody) {
    return {
      title: plainText(data.title) || bundledPages[page].title,
      managedHtml: plainText(data.managed_html) || undefined,
      intro_title: '',
      intro_text: '',
      sections: [{title: '', body: managedBody.split(/\n+/).filter(Boolean)}],
      closing: '',
      last_updated: '',
      contact_label: 'تواصل معنا',
    };
  }
  return parsePublicContent(data.content);
};

export const revivePublicContent = (
  value: unknown,
): CachedPublicContent | null => {
  const snapshot = record(value);
  const document = parsePublicContent(snapshot.document);
  return document &&
    typeof snapshot.savedAt === 'number' &&
    isServerTimestampFresh(snapshot.savedAt, PUBLIC_CONTENT_MAX_AGE)
    ? {document, savedAt: snapshot.savedAt}
    : null;
};
