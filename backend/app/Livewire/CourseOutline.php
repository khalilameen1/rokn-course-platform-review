<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Auth\AdminPermissionMatrix;
use App\Data\CourseSectionEdit;
use App\Http\Requests\Admin\CourseSectionRequest;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseSection;
use App\Services\AdminAuthoringCreateIntentService;
use App\Services\AdminCourseModuleEditor;
use App\Services\AdminCourseOutlinePresenter;
use App\Services\AdminCourseSectionEditor;
use App\Support\UnicodeText;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

final class CourseOutline extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions, InteractsWithSchemas;

    #[Locked]
    public int $courseId;

    #[Locked]
    public int $revision;

    #[Locked]
    public int $sortAttempt = 0;

    #[Locked]
    public int $editingRevision;

    #[Locked]
    public string $creationIntent;

    public function mount(Course $course): void
    {
        $this->courseId = $course->getKey();
        $this->revision = (int) $course->authoring_version;
    }

    #[Computed]
    public function course(): Course
    {
        $this->authorizeRoute('show', 'GET');

        return Course::findOrFail($this->courseId);
    }

    #[Computed]
    public function outline(): array
    {
        return app(AdminCourseOutlinePresenter::class)->graph($this->course)['modules'];
    }

    public function moduleAction(): Action
    {
        return Action::make('module')->label('وحدة')->modalHeading(fn (array $arguments) => isset($arguments['id']) ? 'تعديل الوحدة' : 'وحدة جديدة')
            ->closeModalByClickingAway(false)
            ->schema([TextInput::make('title_ar')->label('عنوان الوحدة')->maxLength(255),
                TextInput::make('order')->label('الترتيب')->integer()->minValue(1)->required()])
            ->mountUsing(function (Schema $form, array $arguments) {
                $module = $this->module($arguments['id'] ?? null);
                $this->openEditor('modules', $module !== null);
                $form->fill(['title_ar' => $module?->title_ar, 'order' => $module?->order ?? count($this->outline) + 1]);
            })
            ->action(function (array $arguments, array $data) {
                $module = $this->module($arguments['id'] ?? null);
                $this->assertWrite('modules', $module !== null);
                $title = UnicodeText::clean($data['title_ar'] ?? '', false);
                $data['title_ar'] = $title === '' ? null : $title;
                $editor = app(AdminCourseModuleEditor::class);
                $this->save(function () use ($module, $editor, $data) {
                    if ($module) {
                        $editor->update($this->course, $module, $data, $this->editingRevision);

                        return;
                    }
                    $this->createWithReceipt('modules', CourseModule::class, $data, fn ($complete) => $editor->store($this->course, $data, $this->editingRevision, $complete));
                });
            });
    }

    public function reelAction(): Action
    {
        return $this->sectionAction('reel', 'lesson', 'الريل');
    }

    public function projectAction(): Action
    {
        return $this->sectionAction('project', 'project', 'مشروع العبور');
    }

    private function sectionAction(string $name, string $type, string $label): Action
    {
        $isReel = $type === 'lesson';

        return Action::make($name)->label($label)->modalHeading(fn (array $arguments) => (isset($arguments['id']) ? 'تعديل ' : 'إضافة ').$label)
            ->closeModalByClickingAway(false)
            ->schema(function (array $arguments) use ($isReel) {
                $section = $this->section($arguments['id'] ?? null);
                $common = [
                    TextInput::make('title_ar')->label('العنوان')->mutateStateForValidationUsing(fn ($state) => UnicodeText::clean($state, false))->required()->maxLength(CourseSection::TITLE_MAX_LENGTH),
                    Select::make('module_id')->label('الوحدة')->required()->options(collect($this->outline)->pluck('title', 'id')->all()),
                ];

                return [...$common, ...($isReel ? [
                    TextInput::make('order')->label('الترتيب داخل الوحدة')->integer()->minValue(1)->required(),
                    ViewField::make('bunny_video_claim')->label('الفيديو')->required(blank($section?->sectionable?->bunny_video_id))
                        ->notIn(['upload-pending'])->validationMessages(['not_in' => 'انتظر اكتمال رفع الفيديو قبل الحفظ'])
                        ->view('filament.forms.course-reel-video', ['courseId' => $this->courseId, 'sectionId' => $section?->id]),
                    Textarea::make('lesson_description_ar')->label('الكابشن')->maxLength(12000),
                    FileUpload::make('lesson_thumbnail')->label('صورة الغلاف')->acceptedFileTypes(array_values(CourseSectionRequest::THUMBNAIL_TYPES))
                        ->maxSize(CourseSectionRequest::THUMBNAIL_MAX_KB)->storeFiles(false),
                    TextInput::make('lesson_duration_minutes')->label('المدة بالدقائق')->integer()->minValue(1),
                    Toggle::make('is_opened')->label('معاينة مجانية'),
                ] : [
                    Textarea::make('project_requirements_ar')->label('المطلوب من الطالب')->mutateStateForValidationUsing(fn ($state) => UnicodeText::clean($state))->required()->maxLength(12000),
                    CheckboxList::make('project_submission_types')->label('طرق التسليم')->required()->minItems(1)
                        ->options(collect(config('projects.submission_types'))->map(fn (array $definition) => $definition['label'])->all()),
                    Toggle::make('is_graduation_project')->label('مشروع التخرج'),
                ])];
            })
            ->mountUsing(function (Schema $form, array $arguments) use ($type) {
                $section = $this->section($arguments['id'] ?? null, $type);
                $this->openEditor('sections', $section !== null);
                if ($section) {
                    $form->fill(app(AdminCourseOutlinePresenter::class)->section($this->course, $section));

                    return;
                }
                $module = $this->module($arguments['module'] ?? 0);
                $form->fill([
                    'module_id' => $module->id,
                    'order' => $arguments['order'] ?? $module->sections()->count() + 1,
                    'project_submission_types' => array_keys(config('projects.submission_types')),
                ]);
            })
            ->action(function (array $data, array $arguments) use ($type) {
                $section = $this->section($arguments['id'] ?? null, $type);
                $this->assertWrite('sections', $section !== null);
                $this->module((int) $data['module_id']);
                foreach (['title_ar', 'lesson_description_ar', 'project_requirements_ar'] as $field) {
                    if (array_key_exists($field, $data)) {
                        $data[$field] = UnicodeText::clean($data[$field], $field !== 'title_ar');
                    }
                }
                $data['section_type'] = $type;
                $data['authoring_version'] = $this->editingRevision;
                $edit = CourseSectionEdit::fromValidated($data, $section);
                $writer = app(AdminCourseSectionEditor::class);
                $actor = auth('web')->user();
                $this->save(function () use ($writer, $section, $edit, $data, $actor) {
                    if ($section) {
                        $writer->update($this->course, $section, $edit, $actor);

                        return;
                    }
                    $this->createWithReceipt('sections', CourseSection::class, $data, fn ($complete) => $writer->store($this->course, $edit, $actor, $complete));
                });
            });
    }

    public function deleteItemAction(): Action
    {
        return Action::make('deleteItem')->label('حذف')->color('danger')->requiresConfirmation()
            ->modalHeading(fn (array $arguments) => isset($arguments['module']) ? 'حذف الوحدة ومحتواها' : 'حذف العنصر')
            ->mountUsing(function () { $this->editingRevision = $this->revision; })
            ->action(function (array $arguments) {
                $module = isset($arguments['module']);
                $this->authorizeRoute(($module ? 'modules' : 'sections').'.destroy', 'DELETE');
                $this->save(fn () => $module
                    ? app(AdminCourseModuleEditor::class)->destroy($this->course, $this->module($arguments['module']), $this->editingRevision)
                    : app(AdminCourseSectionEditor::class)->delete($this->course, $this->section($arguments['section']), $this->editingRevision));
            });
    }

    public function moveModule(int $id, int $position): void
    {
        $this->authorizeRoute('modules.reorder', 'POST');
        $this->sort(fn () => app(AdminCourseModuleEditor::class)->update($this->course, $this->module($id), ['order' => $position + 1], $this->revision));
    }

    public function moveSection(int $id, int $position, int $moduleId): void
    {
        $this->authorizeRoute('sections.reorder', 'POST');
        $section = $this->section($id);
        $this->module($moduleId);
        $edit = CourseSectionEdit::fromValidated(['module_id' => $moduleId, 'order' => $position + 1, 'authoring_version' => $this->revision], $section);
        $this->sort(fn () => app(AdminCourseSectionEditor::class)->update($this->course, $section, $edit, auth('web')->user()));
    }

    private function sort(Closure $mutation): void
    {
        try {
            $this->save($mutation);
        } catch (ValidationException) {
            // Livewire already moved the row in the browser. Re-render its authoritative order.
            $this->refreshOutline($this->courseId);
            $this->sortAttempt++;
        }
    }

    #[On('course-outline-updated')]
    public function refreshOutline(int $courseId): void
    {
        if ($courseId === $this->courseId) {
            unset($this->course, $this->outline);
            $this->revision = (int) $this->course->authoring_version;
        }
    }

    private function openEditor(string $group, bool $editing): void
    {
        $this->assertWrite($group, $editing);
        $this->creationIntent = (string) Str::uuid();
        $this->editingRevision = $this->revision;
    }

    private function assertWrite(string $group, bool $editing): void
    {
        $this->authorizeRoute($group.($editing ? '.update' : '.store'), $editing ? 'PATCH' : 'POST');
        abort_unless($this->course->allowsContentEditing(), 403);
    }

    private function authorizeRoute(string $name, string $method): void
    {
        abort_unless(app(AdminPermissionMatrix::class)->allows(auth('web')->user(), 'admin.courses.'.$name, $method), 403);
    }

    private function module(?int $id): ?CourseModule
    {
        return $id === null ? null : $this->course->modules()->findOrFail($id);
    }

    private function section(?int $id, ?string $type = null): ?CourseSection
    {
        if ($id === null) {
            return null;
        }
        $section = $this->course->sections()->with('sectionable')->findOrFail($id);
        abort_if($type !== null && $section->getSectionType() !== $type, 404);

        return $section;
    }

    private function createWithReceipt(string $group, string $model, array $data, Closure $create): void
    {
        app(AdminAuthoringCreateIntentService::class)->createResource('admin.courses.'.$group.'.store', $this->creationIntent,
            $model, ['course' => $this->courseId, 'revision' => $this->editingRevision, 'data' => $data],
            function (Closure $ack) use ($create) {
                $record = null;
                $create(function (Course $course, $created) use (&$record, $ack) {
                    $record = $created;
                    $ack($created);
                });

                return $record;
            });
    }

    private function save(Closure $mutation): void
    {
        try {
            $mutation();
        } catch (ValidationException $exception) {
            Notification::make()->title(collect($exception->errors())->flatten()->first())->danger()->send();
            if ($exception->status === 409) {
                $this->refreshOutline($this->courseId);
            }
            throw $exception;
        }
        $this->refreshOutline($this->courseId);
        $this->dispatch('course-outline-saved', courseId: $this->courseId, revision: $this->revision);
    }

    public function render(): View
    {
        return view('livewire.course-outline');
    }
}
