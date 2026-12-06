<?php

declare(strict_types=1);

namespace App\Filament\Forms;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;

final class TextLength
{
    /** Browser text limits use UTF-16 units; Laravel validates Unicode code points. */
    public static function attributes(TextInput|Textarea $component): array
    {
        $min = $component->getMinLength();
        $max = $component->getMaxLength();
        if ($min === null && $max === null) {
            return [];
        }
        if ($component instanceof TextInput) {
            $name = $component->getName();
            $prose = str_ends_with($name, '_ar') || str_ends_with($name, '_en')
                || in_array($name, ['name', 'job_title', 'action_label', 'q', 'search', 'course_search', 'user_search'], true);
            if (! $prose || ! in_array($component->getType(), ['text', 'search'], true)) {
                return [];
            }
        }

        return ['minlength' => false, 'maxlength' => false, 'data-min-codepoints' => $min, 'data-max-codepoints' => $max];
    }
}
