<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Auth\AdminPermissionMatrix;
use App\Models\Course;
use App\Models\CoursePdf;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Livewire\Attributes\Locked;
use Livewire\Component;

final class CourseAttachmentTable extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions, InteractsWithSchemas, InteractsWithTable;

    #[Locked]
    public int $courseId;

    public function mount(Course $course): void
    {
        $this->courseId = (int) $course->getKey();
    }

    private function allowed(string $operation, string $method): bool
    {
        return app(AdminPermissionMatrix::class)->allows(auth('web')->user(), 'admin.courses.pdfs.'.$operation, $method);
    }

    public function table(Table $table): Table
    {
        abort_unless($this->allowed('index', 'GET'), 403);

        return $table
            ->query(CoursePdf::query()->where('course_id', $this->courseId))
            ->defaultSort('order')
            ->paginated(false)
            ->emptyStateHeading('لا توجد مرفقات حتى الآن')
            ->reorderable('order', $this->allowed('reorder', 'POST'))
            ->columns([
                TextColumn::make('title')->label('المرفق')->wrap()
                    ->description(fn (CoursePdf $record): string => $record->isExternal() ? 'رابط' : (string) $record->formatted_file_size),
                TextColumn::make('platform')->label('الاستخدام')
                    ->formatStateUsing(fn (?string $state): string => $state === 'computer' ? 'للكمبيوتر · نسخ الرابط' : 'للهاتف · تحميل'),
                TextColumn::make('is_active')->label('الحالة')->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'ظاهر للطلاب' : 'مخفي')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
            ])
            ->headerActions([
                Action::make('add')->label('إضافة مرفق')->icon('heroicon-o-plus')
                    ->visible($this->allowed('store', 'POST'))
                    ->alpineClickHandler("\$dispatch('studio-edit-attachment', { id: null })")
                    ->extraAttributes(['data-studio-pdf-add' => '']),
            ])
            ->recordActions([
                Action::make('preview')->label('فتح المرفق')->icon('heroicon-o-arrow-top-right-on-square')->iconButton()
                    ->visible($this->allowed('preview', 'GET'))->openUrlInNewTab()
                    ->url(fn (CoursePdf $record): string => route('admin.courses.pdfs.preview', [$this->courseId, $record])),
                Action::make('toggle')->iconButton()->visible($this->allowed('toggle-status', 'POST'))
                    ->label(fn (CoursePdf $record): string => $record->is_active ? 'إخفاء المرفق' : 'إظهار المرفق')
                    ->icon(fn (CoursePdf $record): string => $record->is_active ? 'heroicon-o-eye-slash' : 'heroicon-o-eye')
                    ->livewireClickHandlerEnabled(false)->extraAttributes(fn (CoursePdf $record): array => ['data-studio-pdf-toggle' => $record->id]),
                Action::make('edit')->label('تعديل المرفق')->icon('heroicon-o-pencil-square')->iconButton()
                    ->visible($this->allowed('update', 'PATCH'))
                    ->alpineClickHandler(fn (CoursePdf $record): string => "\$dispatch('studio-edit-attachment', { id: ".(int) $record->id.' })')
                    ->extraAttributes(fn (CoursePdf $record): array => ['data-studio-pdf-edit' => $record->id]),
            ]);
    }

    public function refreshForRevision(int $revision): bool
    {
        abort_unless($this->allowed('index', 'GET'), 403);

        return Course::query()->whereKey($this->courseId)
            ->where('authoring_version', $revision)->where('is_coming_soon', true)->exists();
    }

    /** The studio serializes all course writes against the same revision, including table reorders. */
    #[Exposed]
    public function reorderTable(array $order, int|string|null $draggedRecordKey = null): void
    {
        abort_unless($this->allowed('reorder', 'POST'), 403);
        $this->dispatch('studio-attachments-reorder', courseId: $this->courseId, order: array_values($order));
    }

    public function render(): string
    {
        return '<div id="studioCoursePdfList">{{ $this->table }}</div>';
    }
}
