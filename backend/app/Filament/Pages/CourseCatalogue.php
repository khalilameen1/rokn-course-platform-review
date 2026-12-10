<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Auth\AdminPermissionMatrix;
use App\Http\Requests\Admin\CourseIndexRequest;
use App\Models\Classification;
use App\Models\Course;
use App\Services\AdminCoursePageService;
use App\Support\CourseCatalogueStatus;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;

final class CourseCatalogue extends Page implements HasTable
{
    use InteractsWithTable {
        updatedTableSearch as private updateSearchResults;
    }

    protected static ?string $title = 'الكورسات';

    protected static string|\UnitEnum|null $navigationGroup = 'المحتوى';

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.pages.course-catalogue';

    protected function queryString(): array
    {
        return [
            'tableSearch' => ['as' => 'search', 'except' => ''],
            'tableFilters.classification_id.value' => ['as' => 'classification_id'],
            'tableFilters.state.value' => ['as' => 'state', 'except' => 'active'],
        ];
    }

    public static function canAccess(): bool
    {
        return app(AdminPermissionMatrix::class)->allows(auth('web')->user(), 'admin.courses.index', 'GET');
    }

    public function mount(): void
    {
        $filters = app(CourseIndexRequest::class)->validated();
        $this->tableSearch = $filters['search'] ?? '';
        $this->tableFilters = [
            'classification_id' => ['value' => $filters['classification_id'] ?? null],
            'state' => ['value' => $this->administrator() ? ($filters['state'] ?? 'active') : 'active'],
        ];
    }

    public function updatedTableSearch(): void
    {
        $this->tableSearch = mb_substr((string) $this->tableSearch, 0, CourseIndexRequest::SEARCH_MAX_LENGTH);
        $this->updateSearchResults();
    }

    public function administrator(): bool
    {
        return app(AdminPermissionMatrix::class)->isAdministrator(auth('web')->user());
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('create')->label('إضافة كورس جديد')->url(route('admin.courses.create'))
            ->visible(fn (): bool => app(AdminPermissionMatrix::class)->allows(auth('web')->user(), 'admin.courses.create', 'GET'))];
    }

    private function records(int $page, ?string $search, ?array $filters): LengthAwarePaginator
    {
        abort_unless(self::canAccess(), 403);
        $criteria = validator([
            'search' => $search,
            'classification_id' => $filters['classification_id']['value'] ?? null,
            'state' => $filters['state']['value'] ?? 'active',
        ], (new CourseIndexRequest)->rules())->validate();
        $result = app(AdminCoursePageService::class)->index($criteria, $this->administrator(), $page);
        $records = clone $result['courses'];

        return $records->setCollection($records->getCollection()->mapWithKeys(function (Course $course) use ($result): array {
            $plans = $course->accessPlans->where('is_active', true);
            $prices = $plans->pluck('price_egp')->filter(fn ($price) => $price !== null)->map(fn ($price): string => number_format((float) $price, 2))->unique();
            $published = $course->published_at !== null || (int) $course->last_published_authoring_version > 0 || ! $course->is_coming_soon;
            $state = CourseCatalogueStatus::label($course, (bool) $result['courseHasActiveDrafts']->get($course->id));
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
                $rating = $course->loadedRatingSummary();
                $record += [
                    'enrollments' => (int) $course->active_enrollments_count,
                    'rating' => ($rating['average'] !== null ? number_format($rating['average'], 1) : '—').' · '.$rating['count'],
                    'paid' => (int) $course->getAttribute('paid_coins_spent'), 'reward' => (int) $course->getAttribute('reward_coins_spent'),
                    'total' => (int) $course->getAttribute('total_coins_spent'), 'incomplete' => (int) $course->getAttribute('coin_ledger_incomplete_orders'),
                ];
            }

            return [$course->id => $record];
        }));
    }

    public function table(Table $table): Table
    {
        return $table->records(fn (int $page, ?string $search, ?array $filters): LengthAwarePaginator => $this->records($page, $search, $filters))
            ->searchable()->searchPlaceholder('البحث في الكورسات')
            ->deferFilters(false)->filters([
                SelectFilter::make('classification_id')->label('التصنيف')->placeholder('جميع التصنيفات')
                    ->options(fn (): array => Classification::query()->orderBy('home_order')->orderBy('name_ar')->orderBy('id')->pluck('name_ar', 'id')->all()),
                SelectFilter::make('state')->label('الحالة')->default('active')->selectablePlaceholder(false)
                    ->options(['active' => 'الكورسات الحالية', 'archived' => 'الأرشيف', 'all' => 'الكل'])
                    ->visible(fn (): bool => $this->administrator()),
            ])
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
            ])->emptyStateHeading(fn (): string => $this->administrator() && ($this->tableFilters['state']['value'] ?? '') === 'archived' ? 'لا توجد كورسات مؤرشفة' : 'لا توجد نتائج');
    }
}
