<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Auth\AdminPermissionMatrix;
use App\Http\Requests\Admin\CourseIndexRequest;
use App\Models\Course;
use App\Services\AdminCoursePageService;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Locked;

final class CourseCatalogue extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $title = 'الكورسات';
    protected static string|\UnitEnum|null $navigationGroup = 'المحتوى';
    protected static ?int $navigationSort = 10;
    protected string $view = 'filament.pages.course-catalogue';

    #[Locked]
    public array $filters = [];
    private array $pages = [];

    public static function canAccess(): bool
    {
        return app(AdminPermissionMatrix::class)->allows(auth('web')->user(), 'admin.courses.index', 'GET');
    }

    public function mount(): void
    {
        $this->filters = app(CourseIndexRequest::class)->validated();
    }

    public function administrator(): bool
    {
        return app(AdminPermissionMatrix::class)->isAdministrator(auth('web')->user());
    }

    public function catalogue(int $page): array
    {
        abort_unless(static::canAccess(), 403);

        return $this->pages[$page] ??= app(AdminCoursePageService::class)->index($this->filters, $this->administrator(), $page);
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('create')->label('إضافة كورس جديد')->url(route('admin.courses.create'))
            ->visible(fn (): bool => app(AdminPermissionMatrix::class)->allows(auth('web')->user(), 'admin.courses.create', 'GET'))];
    }

    private function records(int $page): LengthAwarePaginator
    {
        $result = $this->catalogue($page);
        $records = clone $result['courses'];

        return $records->setCollection($records->getCollection()->mapWithKeys(function (Course $course) use ($result): array {
            $plans = $course->accessPlans->where('is_active', true);
            $prices = $plans->pluck('price_egp')->filter(fn ($price) => $price !== null)->map(fn ($price): string => number_format((float) $price, 2))->unique();
            $published = $course->published_at !== null || (int) $course->last_published_authoring_version > 0 || ! $course->is_coming_soon;
            $state = match (true) {
                $course->trashed() => 'مؤرشف · محتواه غير متاح للطلاب',
                (bool) $result['courseHasActiveDrafts']->get($course->id) => 'نسخة منشورة · تعديلات محفوظة كمسودة',
                ! $course->is_coming_soon => $course->is_catalog_visible ? 'منشور' : 'منشور للطلاب · مخفي من الاكتشاف',
                default => $course->is_catalog_visible ? 'مُعلن في التطبيق · قريبًا' : 'مسودة',
            };
            $record = [
                'id' => $course->id, 'title' => $course->title, 'image' => $course->image,
                'description' => $course->description, 'status' => $state, 'main' => (bool) $course->is_main_course,
                'classifications' => $course->classifications->pluck('name_ar')->join('، '),
                'price' => $prices->isEmpty() ? 'لا توجد فئة متاحة' : $prices->join(' / ').' جنيه',
                'chat' => $plans->contains(fn ($plan): bool => (bool) $plan->chat_enabled) ? 'Rokn AI في فئات مختارة' : 'Rokn AI متوقف',
                'preview' => (int) $course->getAttribute('preview_steps_count'), 'sections' => (int) $course->sections_count,
                'studio_id' => $result['courseAuthoringEntryIds']->get($course->id) ?? $course->id,
                'archived' => $course->trashed(), 'published' => $published, 'hidden' => $published && ! $course->is_catalog_visible,
                'version' => (int) $course->authoring_version,
            ];
            if ($result['canViewFinance']) {
                $record += [
                    'enrollments' => (int) $course->active_enrollments_count,
                    'rating' => ($course->ratings_count ? number_format((float) $course->getAttribute('ratings_avg_rating'), 1) : '—').' · '.(int) $course->ratings_count,
                    'paid' => (int) $course->getAttribute('paid_coins_spent'), 'reward' => (int) $course->getAttribute('reward_coins_spent'),
                    'total' => (int) $course->getAttribute('total_coins_spent'), 'incomplete' => (int) $course->getAttribute('coin_ledger_incomplete_orders'),
                ];
            }

            return [$course->id => $record];
        }));
    }

    public function table(Table $table): Table
    {
        return $table->records(fn (int $page): LengthAwarePaginator => $this->records($page))
            ->paginated([24])->defaultPaginationPageOption(24)->columns([
                ImageColumn::make('image')->label('الصورة'),
                TextColumn::make('title')->label('الكورس')->description(fn (array $record) => $record['description'])->wrap(),
                TextColumn::make('status')->label('الحالة')->badge()->description(fn (array $record) => $record['main'] ? 'الكورس الرئيسي الوحيد' : null),
                TextColumn::make('classifications')->label('التصنيفات')->toggleable(),
                TextColumn::make('price')->label('سعر الفئات')->description(fn (array $record) => $record['chat']),
                TextColumn::make('sections')->label('الأقسام')->description(fn (array $record) => $record['preview'].' مقاطع مجانية'),
                TextColumn::make('enrollments')->label('طلاب فعليون')->visible(fn () => $this->administrator()),
                TextColumn::make('rating')->label('تقييم')->visible(fn () => $this->administrator()),
                TextColumn::make('total')->label('إجمالي العملات')->visible(fn () => $this->administrator())
                    ->description(fn (array $record) => $record['paid'].' مشتراة · '.$record['reward'].' مكافآت'.($record['incomplete'] ? ' · '.$record['incomplete'].' عملية تحتاج ربط الدفتر' : '')),
                ViewColumn::make('actions')->label('الإجراءات')->view('filament.courses.catalogue-actions'),
            ])->emptyStateHeading(($this->filters['state'] ?? '') === 'archived' ? 'لا توجد كورسات مؤرشفة' : 'لا توجد نتائج');
    }
}
