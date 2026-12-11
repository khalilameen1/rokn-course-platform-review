<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Auth\AdminPermissionMatrix;
use App\Filament\Support\CommercialReportSchema;
use App\Filament\Support\CourseReportTables;
use App\Models\Course;
use App\Services\AdminCoursePageService;
use App\Support\ReportPeriod;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;
use Livewire\Component;

final class CourseStudioTabs extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    #[Locked]
    public int $courseId;

    #[Locked]
    public string $period;

    #[Locked]
    public int $page;

    #[Locked]
    public bool $reportLoaded;

    protected ?array $pageData = null;

    public function mount(array $initial): void
    {
        $this->pageData = $initial;
        $this->courseId = $initial['course']->getKey();
        $this->period = $initial['reportPeriod']->key;
        $this->reportLoaded = $initial['commercialReport'] !== null;
        $this->page = ($initial['commercialReport']['student_rows'] ?? null)?->currentPage() ?? 1;
    }

    public function content(Schema $schema): Schema
    {
        $permissions = app(AdminPermissionMatrix::class);
        $actor = auth('web')->user();
        abort_unless($permissions->isAdministrator($actor) && $permissions->allows($actor, 'admin.courses.show', 'GET'), 403);
        $data = $this->pageData ??= app(AdminCoursePageService::class)->show(
            Course::findOrFail($this->courseId), true,
            $permissions->allowsCapability($actor, AdminPermissionMatrix::CONTENT_CURATION),
            $this->page, $this->reportLoaded, ReportPeriod::fromKey($this->period)
        );
        if ($data['commercialReport'] !== null) {
            $data['reportSummary'] = CommercialReportSchema::courseSummary(Schema::make($this), $data['commercialReport']);
            $data['reportTables'] = CourseReportTables::forCourse($this, $data['commercialReport']);
        }
        $panel = fn (string $name): View => View::make('admin.courses.partials.show.'.$name)->viewData($data);

        return $schema->components([
            Tabs::make('أقسام استوديو الكورس')->contained(false)->scrollable()
                ->persistTabInQueryString('tab')
                ->activeTab($this->reportLoaded ? 3 : 1)
                ->extraAlpineAttributes(['x-init' => "if (!new URLSearchParams(location.search).has('tab') && getTabs().includes(location.hash.slice(1))) tab = location.hash.slice(1)"])
                ->tabs([
                    Tab::make('بناء الكورس')->id('builder')->key('builder')->schema([$panel('builder')]),
                    Tab::make('أداء الكورس')->id('statistics')->key('statistics')->schema([$panel('statistics')]),
                    Tab::make('الطلاب والدخل')->id('commercial-report')->key('commercial-report')
                        ->schema([$panel($this->reportLoaded ? 'commercial-report' : 'load-commercial-report')]),
                ]),
        ]);
    }

    public function render(): string
    {
        return '<div>{{ $this->content }}</div>';
    }
}
