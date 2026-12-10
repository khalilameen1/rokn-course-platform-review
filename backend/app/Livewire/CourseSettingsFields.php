<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Http\Requests\Admin\CourseRequest;
use App\Models\Course;
use App\Support\CourseBadge;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** These controls post with the studio's cover, pricing and current authoring revision in one mutation. */
final class CourseSettingsFields extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public array $data = [];

    #[Locked]
    public array $choices = [];

    #[Locked]
    public bool $canManageHero = false;

    public function mount(Course $course, array $choices, bool $canManageHero, bool $catalogVisible, bool $mainCourse): void
    {
        $this->canManageHero = $canManageHero;
        $this->choices = $choices;
        $initial = $course->only([
            'path_id', 'level_id', 'badge_track', 'awards_badge', 'home_sort_order', 'catalog_badge_ar', 'catalog_badge_en',
            'attachment_prompt_enabled', 'attachment_prompt_at_seconds', 'attachment_prompt_frequency',
            'attachment_prompt_title', 'attachment_prompt_body', 'attachment_prompt_button_text',
        ]);
        $initial['is_catalog_visible'] = $catalogVisible;
        $initial['is_main_course'] = $mainCourse;
        $initial['catalog_badge_tone'] = CourseBadge::tone($course->catalog_badge_tone);
        $initial['teacher_ids'] = old('teacher_ids_present') === null ? $course->teachers->modelKeys() : [];
        $initial['classification_ids'] = old('classification_ids_present') === null ? $course->classifications->modelKeys() : [];
        $initial['home_sort_order'] ??= 100;
        $initial['attachment_prompt_at_seconds'] ??= config('course_attachments.prompt.at_seconds');
        $initial['attachment_prompt_frequency'] ??= config('course_attachments.prompt.default_frequency');
        foreach (['title', 'body', 'button_text'] as $suffix) {
            $key = 'attachment_prompt_'.$suffix;
            $initial[$key] = $initial[$key] ?: config('learner_contracts.attachment_prompt_copy.'.$suffix);
        }
        $this->fields->fill(collect($initial)->map(fn ($value, $name) => old($name, $value))->all());
    }

    public function fields(Schema $schema): Schema
    {
        $choice = fn (string $key, string $label, array $options): Select => Select::make($key)->label($label)
            ->native()->options($options)->extraInputAttributes(['name' => $key]);
        $multiple = fn (string $key, string $label): CheckboxList => CheckboxList::make($key)->label($label)
            ->searchable()->columns(2)->options($this->choices[$key])->extraInputAttributes(['name' => $key.'[]']);
        $check = fn (string $key, string $label): Checkbox => Checkbox::make($key)->label($label)
            ->extraInputAttributes(fn (): array => ['name' => $key, 'value' => '1', 'checked' => (bool) ($this->data[$key] ?? false)]);
        $text = fn (string $key, string $label, int $limit): TextInput => TextInput::make($key)->label($label)
            ->maxLength($limit)->extraInputAttributes(['name' => $key]);

        return $schema->statePath('data')->components([
            Section::make('تصنيف الكورس والمدرب')->schema([
                $multiple('teacher_ids', 'المدربون'), $multiple('classification_ids', 'تصنيفات الكورس'),
                $choice('path_id', 'المسار', $this->choices['path_id']),
                $choice('level_id', 'المستوى', $this->choices['level_id']),
                $check('awards_badge', 'منح شارة مهنية'),
                $choice('badge_track', 'مسار الشارة', Course::BADGE_TRACKS),
            ])->columns(2),
            Section::make('الظهور في الرئيسية')->schema([
                $check('is_catalog_visible', 'إظهار الكورس في التطبيق والبحث'),
                $check('is_main_course', 'الكورس البطل')->visible($this->canManageHero),
                TextInput::make('home_sort_order')->label('الترتيب داخل صفوف الرئيسية')->integer()
                    ->required()->minValue(0)->maxValue(10000)->extraInputAttributes(['name' => 'home_sort_order']),
                $text('catalog_badge_ar', 'شارة البطاقة', CourseRequest::CATALOG_BADGE_MAX_LENGTH),
                $text('catalog_badge_en', 'الشارة بالإنجليزية', CourseRequest::CATALOG_BADGE_MAX_LENGTH),
                $choice('catalog_badge_tone', 'لون الشارة', CourseBadge::TONES),
            ])->columns(2),
            Section::make('تنبيه المرفقات أثناء المشاهدة')->schema([
                $check('attachment_prompt_enabled', 'إظهار تنبيه المرفقات'),
                TextInput::make('attachment_prompt_at_seconds')->label('وقت الظهور بالثواني')->integer()->minValue(0)
                    ->maxValue(3600)->extraInputAttributes(['name' => 'attachment_prompt_at_seconds']),
                $choice('attachment_prompt_frequency', 'التكرار', config('course_attachments.prompt.frequencies')),
                $text('attachment_prompt_title', 'عنوان التنبيه', CourseRequest::ATTACHMENT_TITLE_MAX_LENGTH),
                Textarea::make('attachment_prompt_body')->label('نص التنبيه')->maxLength(CourseRequest::ATTACHMENT_BODY_MAX_LENGTH)
                    ->extraInputAttributes(['name' => 'attachment_prompt_body']),
                $text('attachment_prompt_button_text', 'نص الزر', CourseRequest::ATTACHMENT_BUTTON_MAX_LENGTH),
            ])->columns(2),
        ]);
    }

    public function render(): string
    {
        return '<div>{{ $this->fields }}</div>';
    }
}
