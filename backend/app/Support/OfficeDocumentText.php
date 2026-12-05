<?php

declare(strict_types=1);

namespace App\Support;

use DOMDocument;
use DOMXPath;
use Symfony\Component\Process\Process;
use XMLReader;

/** Extracts text from Office packages already bounded by the upload service. */
final class OfficeDocumentText
{
    private static function namespaceMatches(XMLReader $reader, string $vocabulary): bool
    {
        return in_array($reader->namespaceURI, [
            "http://schemas.openxmlformats.org/{$vocabulary}/2006/main",
            "http://purl.oclc.org/ooxml/{$vocabulary}/main",
        ], true);
    }

    public static function hasPackageRoot(string $xml, bool $word): bool
    {
        if ($xml === '') {
            return false;
        }
        $reader = XMLReader::fromString($xml, flags: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::DOC_TYPE) {
                return false;
            }
            if ($reader->nodeType === XMLReader::ELEMENT) {
                return $reader->localName === ($word ? 'document' : 'presentation')
                    && self::namespaceMatches($reader, $word ? 'wordprocessingml' : 'presentationml');
            }
        }

        return false;
    }

    public static function hasSubmissionText(string $xml): bool
    {
        if ($xml === '') {
            return false;
        }
        $reader = XMLReader::fromString($xml, flags: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::DOC_TYPE) {
                return false;
            }
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 't'
                && (self::namespaceMatches($reader, 'wordprocessingml') || self::namespaceMatches($reader, 'drawingml'))
                && trim($reader->readString()) !== '') {
                return true;
            }
        }

        return false;
    }

    public static function word(string $path): string
    {
        return trim(self::tikaOutput($path, '-t'));
    }

    /** Read visible slide content in presentation order from Tika's XHTML. */
    public static function presentation(string $path, int $maxSlides, bool $full): string
    {
        $xml = self::tikaOutput($path, '-x');
        if ($xml === '') {
            return '';
        }
        $document = new DOMDocument;
        if (! $document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return '';
        }
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('x', 'http://www.w3.org/1999/xhtml');
        $slides = $xpath->query('//x:div[@class="slide-content"]');
        if ($slides === false) {
            return '';
        }
        if ($full && $slides->length > $maxSlides) {
            throw new \UnexpectedValueException('The whole presentation exceeds the review extraction limit.');
        }
        $lines = [];
        foreach ($slides as $index => $slide) {
            if ($index >= $maxSlides) {
                break;
            }
            $lines[] = trim($slide->textContent);
        }

        return trim(implode("\n", $lines));
    }

    private static function tikaOutput(string $path, string $format): string
    {
        $jar = base_path('vendor/bin/tika-app-3.4.0.jar');
        if (! is_readable($jar)) {
            throw new \RuntimeException('The Apache Tika runtime is missing.');
        }
        $process = new Process(['java', '-Xmx192m', '-Djava.awt.headless=true', '-jar', $jar,
            '--config='.resource_path('document-tools/tika.xml'), $format, '-eUTF-8', $path], timeout: 15);
        $process->start();
        $output = '';
        foreach ($process as $type => $chunk) {
            if ($type === Process::OUT) {
                $output .= $chunk;
                if (strlen($output) > 16 * 1024 * 1024) {
                    $process->stop(0);
                    throw new \UnexpectedValueException('Office document text exceeds the extraction limit.');
                }
            }
        }

        return $process->isSuccessful() ? $output : '';
    }
}
