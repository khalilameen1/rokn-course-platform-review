<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Masterminds\HTML5;

return new class extends Migration
{
    // Current editors produce plain text. Convert historical rich-text bodies
    // once, so an editor can subsequently publish literal markup as text.
    public function up(): void
    {
        $html = new HTML5;
        $fields = ['about_ar', 'about_en', 'privacy_ar', 'privacy_en', 'policy_ar', 'policy_en'];
        foreach (DB::table('abouts')->get() as $row) {
            foreach ($fields as $field) {
                $original = $row->{$field} ?? '';
                if (! preg_match('~^\s*<(?:p|div|ul|ol|h[1-6]|strong|b|span)\b[^>]*>~iu', $original)
                    && ! preg_match('~<br\s*/?>~i', $original)) {
                    continue;
                }
                $fragment = $html->loadHTMLFragment($original);
                $xpath = new DOMXPath($fragment->ownerDocument);
                foreach ($xpath->query('.//*', $fragment) as $element) {
                    if (in_array($element->localName, ['script', 'style'], true)) {
                        $element->parentNode->removeChild($element);
                    } elseif (in_array($element->localName, ['br', 'p', 'div', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)) {
                        $element->appendChild($fragment->ownerDocument->createTextNode("\n"));
                    }
                }
                DB::table('abouts')->where('id', $row->id)->where($field, $original)
                    ->update([$field => trim($fragment->textContent)]);
            }
        }
    }
};
