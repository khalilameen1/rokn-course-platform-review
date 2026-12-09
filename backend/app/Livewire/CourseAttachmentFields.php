<?php

declare(strict_types=1);

namespace App\Livewire;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Livewire\Component;

final class CourseAttachmentFields extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public array $data = ['source_type' => 'upload', 'platform' => 'mobile', 'is_active' => true];

    public function fields(Schema $schema): Schema
    {
        $sections = [];
        foreach (['' => 'المحتوى العربي', '_en' => 'المحتوى الإنجليزي (اختياري)'] as $suffix => $heading) {
            $title = 'title'.$suffix;
            $description = 'description'.$suffix;
            $sections[] = Section::make($heading)->compact()->schema([
                TextInput::make($title)->id('pdf-'.$title)->label($suffix === '' ? 'العنوان' : 'Title (English)')
                    ->required($suffix === '')->maxLength(config('course_attachments.title_length'))->extraInputAttributes(['name' => $title]),
                Textarea::make($description)->id('pdf-'.$description)->label($suffix === '' ? 'الوصف' : 'Description (English)')
                    ->rows(3)->maxLength(config('course_attachments.description_length'))->extraInputAttributes(['name' => $description]),
            ]);
        }

        return $schema->statePath('data')->components($sections);
    }

    public function render(): View
    {
        return view('admin.course-pdfs.partials.form');
    }
}
