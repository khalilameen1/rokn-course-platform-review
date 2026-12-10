import {
  attachmentDisplayType,
  attachmentHeaderFilename,
  attachmentPrefixIsHtml,
  attachmentResponseIsHtml,
  mimeTypeFor,
  safeAttachmentName,
  safeFileName,
} from '../src/components/VideoPlayer/attachmentMetadata';
import {mapCourseAttachments} from '../src/components/VideoPlayer/courseLearning/coursePayload';

describe('attachment source and download metadata', () => {
  const externalFile = {
    id: '7',
    title: 'صورة الدرس',
    platform: 'mobile' as const,
    url: 'https://files.example/download/7',
  };

  it('shows the extension of an external design file but leaves opaque host links unlabelled', () => {
    const file = {...externalFile, external: true};
    expect(
      attachmentDisplayType({
        ...file,
        sourceUrl: 'https://files.example/design.psd?token=1',
      }),
    ).toBe('psd');
    expect(
      attachmentDisplayType({
        ...file,
        sourceUrl: 'https://drive.google.com/file/d/7/view',
      }),
    ).toBeUndefined();
  });

  it.each([
    ['IMAGE/WEBP; version=1', 'webp'],
    ['application/x-zip-compressed', 'zip'],
    ['image/jpeg', 'jpg'],
    [
      'application/vnd.openxmlformats-officedocument.presentationml.presentation',
      'pptx',
    ],
  ])('names a download from its reported MIME type %s', (mimeType, ext) => {
    expect(safeFileName({...externalFile, mimeType})).toBe('صورة-الدرس.' + ext);
  });

  it('opens WebP and ZIP by their standard types when the host omits a useful type', () => {
    expect(mimeTypeFor(externalFile, 'lesson.webp')).toBe('image/webp');
    expect(
      mimeTypeFor(
        {...externalFile, mimeType: 'application/octet-stream'},
        'lesson.zip',
      ),
    ).toBe('application/zip');
    expect(
      safeFileName({...externalFile, mimeType: 'application/octet-stream'}),
    ).toBe('صورة-الدرس');
    expect(mimeTypeFor(externalFile, 'unknown.rokn')).toBe(
      'application/octet-stream',
    );
  });

  it('maps source independently of device and preserves unknown external metadata', () => {
    const [external, computer, uploaded] = mapCourseAttachments(
      [
        {
          id: 1,
          download_url: 'https://api.example/1',
          download_only: true,
          source_type: 'external',
          external: true,
          external_url: 'https://drive.google.com/file/d/1/view',
          file_type: null,
          mime_type: null,
          file_size_bytes: null,
          file_size: null,
        },
        {
          id: 2,
          download_url: 'https://api.example/2',
          download_only: true,
          source_type: 'external',
          platform: 'computer',
        },
        {
          id: 3,
          download_url: 'https://api.example/3',
          download_only: true,
          file_name: 'original.xlsx',
          mime_type:
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        },
      ],
      '31',
    );
    expect(external).toMatchObject({
      platform: 'mobile',
      external: true,
      sourceUrl: 'https://drive.google.com/file/d/1/view',
    });
    expect(external.fileType).toBeUndefined();
    expect(external.mimeType).toBeUndefined();
    expect(external.fileSizeBytes).toBeUndefined();
    expect(external.fileSize).toBeUndefined();
    expect(computer).toMatchObject({platform: 'computer', external: true});
    expect(uploaded).toMatchObject({
      platform: 'mobile',
      external: false,
      fileName: 'original.xlsx',
    });
  });

  it('uses the source type rather than a stale external flag and keeps desktop links distinct', () => {
    const [uploaded, external] = mapCourseAttachments(
      [
        {
          id: 1,
          download_only: true,
          download_url: 'https://api.example/file',
          source_type: 'upload',
          external: true,
          external_url: 'https://old.example/file',
          platform: 'mobile',
        },
        {
          id: 2,
          download_only: true,
          download_url: 'https://api.example/file2',
          source_type: 'external',
          external: false,
          external_url: 'https://host.example/file',
          platform: 'computer',
        },
        {id: 3, url: 'https://old.example/unrenewable'},
      ],
      '31',
    );
    expect(uploaded).toMatchObject({
      external: false,
      platform: 'mobile',
      courseId: '31',
    });
    expect(uploaded.sourceUrl).toBeUndefined();
    expect(external).toMatchObject({
      external: true,
      platform: 'computer',
      sourceUrl: 'https://host.example/file',
    });
    expect(
      mapCourseAttachments(
        [{id: 3, url: 'https://old.example/unrenewable'}],
        '31',
      ),
    ).toEqual([]);
  });

  it('honors RFC 5987 names and removes file path traversal without inventing an extension', () => {
    expect(
      attachmentHeaderFilename(
        "attachment; filename=wrong.pdf; filename*=UTF-8''lesson%20files.zip",
      ),
    ).toBe('lesson files.zip');
    expect(
      attachmentHeaderFilename('attachment; filename="workbook.xlsx"'),
    ).toBe('workbook.xlsx');
    expect(safeAttachmentName('../../lesson files.zip')).toBe(
      'lesson-files.zip',
    );
    expect(safeAttachmentName('lesson files')).toBe('lesson-files');
  });

  it('keeps the extension when a downloaded name has quoted punctuation', () => {
    const fileName = attachmentHeaderFilename(
      'attachment; filename="Lesson \\"Final\\"; revision.pdf"',
    );
    expect(fileName).toBe('Lesson "Final"; revision.pdf');
    expect(safeFileName({...externalFile, fileName})).toMatch(/\.pdf$/);
  });

  it('honors Arabic extended names and recovers a plain name after malformed encoding', () => {
    const arabic = 'درس رُكن.pdf';
    expect(
      attachmentHeaderFilename(
        "attachment; filename*=UTF-8'ar'" +
          encodeURIComponent(arabic) +
          '; filename=lesson.pdf',
      ),
    ).toBe(arabic);
    expect(
      attachmentHeaderFilename(
        "attachment; filename*=UTF-8''%E0%A4; filename=fallback.pdf",
      ),
    ).toBe('fallback.pdf');
    expect(
      attachmentHeaderFilename(
        'attachment; note="example; filename=wrong.zip"; filename=right.pdf',
      ),
    ).toBe('right.pdf');
  });

  it('rejects HTML by MIME or bounded prefix while accepting a binary prefix', () => {
    expect(attachmentResponseIsHtml('text/html; charset=UTF-8')).toBe(true);
    expect(attachmentResponseIsHtml('application/xhtml+xml')).toBe(true);
    expect(attachmentPrefixIsHtml('\uFEFF  <!DOCTYPE html><html>Sign in')).toBe(
      true,
    );
    expect(attachmentPrefixIsHtml('%PDF-1.7')).toBe(false);
  });
});
