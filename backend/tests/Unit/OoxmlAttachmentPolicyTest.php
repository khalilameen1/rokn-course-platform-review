<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\AiInputAttachmentService;
use App\Services\ProjectSubmissionEffortGuard;
use App\Support\DownloadFilename;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpWord\IOFactory as WordIOFactory;
use PhpOffice\PhpWord\PhpWord;
use Tests\TestCase;
use ZipArchive;

final class OoxmlAttachmentPolicyTest extends TestCase
{
    public function test_zip_detected_docx_is_canonicalized_only_when_structure_is_genuine(): void
    {
        if (! class_exists(ZipArchive::class)) {
            self::markTestSkipped('ZIP extension unavailable.');
        }
        $valid = $this->officePackage('docx', true);
        $fake = $this->officePackage('docx', false);
        $word = $this->wordDocument();
        try {
            $service = app(AiInputAttachmentService::class);

            self::assertSame(
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                $service->canonicalMime(new UploadedFile($valid, 'project.docx', 'application/zip', null, true))
            );
            self::assertSame('valid', app(ProjectSubmissionEffortGuard::class)->assess(null, [
                new UploadedFile($valid, 'project.docx', 'application/zip', null, true),
            ]));
            // Estimate tokens from the text Tika reads from a real Word package.
            $octetStream = new class($word, 'project.docx', 'application/octet-stream', null, true) extends UploadedFile
            {
                public function getMimeType(): ?string
                {
                    return 'application/octet-stream';
                }
            };
            self::assertSame(
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                $service->canonicalMime($octetStream)
            );
            self::assertGreaterThanOrEqual(100, $service->estimatedUploadedFileTokens($octetStream));
            self::assertSame('docx', $service->canonicalExtension(
                (string) $service->canonicalMime($octetStream)
            ));
            self::assertSame(
                'project.docx',
                DownloadFilename::safe('project.docx', 'project', 'docx')
            );
            self::assertNull(
                $service->canonicalMime(new UploadedFile($fake, 'project.docx', 'application/zip', null, true))
            );
            self::assertNull(
                $service->canonicalMime(new UploadedFile($valid, 'project.zip', 'application/zip', null, true))
            );
        } finally {
            @unlink($valid);
            @unlink($fake);
            @unlink($word);
        }
    }

    public function test_zip_detected_pptx_is_canonicalized_from_its_own_main_part(): void
    {
        if (! class_exists(ZipArchive::class)) {
            self::markTestSkipped('ZIP extension unavailable.');
        }
        $path = $this->officePackage('pptx', true);
        try {
            $service = app(AiInputAttachmentService::class);
            self::assertSame(
                'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                $service->canonicalMime(new UploadedFile($path, 'slides.pptx', 'application/zip', null, true))
            );
        } finally {
            @unlink($path);
        }
    }

    private function wordDocument(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'rokn-ooxml-');
        self::assertIsString($path);
        $document = new PhpWord;
        $document->addSection()->addText('محاولة مشروع مكتوبة بوضوح');
        WordIOFactory::createWriter($document, 'Word2007')->save($path);

        return $path;
    }

    private function officePackage(string $type, bool $genuine): string
    {
        $path = tempnam(sys_get_temp_dir(), 'rokn-ooxml-');
        self::assertIsString($path);
        $zip = new ZipArchive;
        self::assertTrue($zip->open($path, ZipArchive::OVERWRITE) === true);
        $main = $type === 'docx' ? 'word/document.xml' : 'ppt/presentation.xml';
        $root = $type === 'docx'
            ? '<doc:document xmlns:doc="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><doc:p><doc:r><doc:t>محاولة مشروع مكتوبة بوضوح</doc:t></doc:r></doc:p></doc:document>'
            : '<presentation xmlns="http://schemas.openxmlformats.org/presentationml/2006/main"/>';
        $zip->addFromString(
            '_rels/.rels',
            "<Relationships><Relationship Type=\"officeDocument\" Target=\"{$main}\"/></Relationships>"
        );
        $marker = $type === 'docx'
            ? 'wordprocessingml.document.main+xml'
            : 'presentationml.presentation.main+xml';
        $zip->addFromString('[Content_Types].xml', $genuine ? "<Types>{$marker}</Types>" : '<Types/>');
        $zip->addFromString($main, $root);
        $zip->close();

        return $path;
    }
}
