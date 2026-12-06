<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\Auth\EditStaffProfile;
use App\Filament\Forms\TextLength;
use App\Filament\Pages\Dashboard;
use App\Http\Middleware\ApplyLocale;
use App\Http\Middleware\AuditAdminMutation;
use App\Http\Middleware\RequireAdminMfa;
use App\Http\Middleware\VerifyDashboardSession;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Actions\Action;
use Filament\FontProviders\LocalFontProvider;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\View\PanelsRenderHook;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Illuminate\Routing\Route as HttpRoute;
use Illuminate\Support\Facades\Route;
use Livewire\Component;
use Livewire\Livewire;

final class OperationsPanelProvider extends PanelProvider
{
    public function boot(): void
    {
        if (! $this->app->routesAreCached()) {
            // Persistent middleware replays the initial GET for authorization.
            // The recorder must wrap the POST that actually executes actions.
            Livewire::setUpdateRoute(static fn (array $handler, string $path): HttpRoute => Route::post($path, $handler)
                ->middleware(['web', AuditAdminMutation::class])
                ->name(AuditAdminMutation::LIVEWIRE_ROUTE));
        }

        // The SSR page can paint before Livewire attaches its handlers.
        // Let Livewire expose server actions when it initializes each element.
        Action::configureUsing(static function (Action $action): void {
            $action->extraAttributes(
                static fn (Action $renderedAction): array => $renderedAction->getLivewireClickHandler() !== null
                    ? ['wire:cloak' => 'wire:cloak']
                    : [],
                merge: true
            );
        });

        foreach ([TextInput::class, Textarea::class] as $type) {
            $type::configureUsing(static fn (TextInput|Textarea $component) => $component->extraAlpineAttributes(
                static fn (TextInput|Textarea $component): array => TextLength::attributes($component),
                merge: true
            ));
        }

        // FilePond's async initial reads must start after draft restoration.
        // Otherwise their older Livewire snapshots can replace restored values.
        FileUpload::configureUsing(static function (FileUpload $field): void {
            $field->visibleJs(static fn (Component $livewire): ?string => method_exists($livewire, 'authoringDraftConfig')
                && $livewire->authoringDraftConfig()['fields'] !== [] ? '$wire.authoringDraftReady' : null);
        });
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('operations')
            ->renderHook(PanelsRenderHook::BODY_END, fn () => view('shared.text-length'))
            ->path('operations')
            ->authGuard('web')
            ->profile(EditStaffProfile::class, isSimple: false)
            ->plugin(FilamentShieldPlugin::make()->navigationGroup('الإدارة')->navigationLabel('الأدوار')->navigationSort(40))
            ->login(fn () => redirect()->route('login'))
            ->brandName('رُكن')
            ->userMenuItems(['logout' => fn (Action $action): Action => $action->visible(false)])
            ->renderHook(PanelsRenderHook::TOPBAR_END, fn () => view('filament.staff-notifications'))
            // Filament uses shade 500 for light-mode filled-button hover.
            // Blue 500 with white 14px text is only 3.76:1; retain the normal
            // approved blue (600) for that state rather than weakening contrast.
            ->colors(['primary' => array_replace(Color::Blue, [500 => Color::Blue[600]])])
            ->font('Cairo', url: asset('css/operations-font.css'), provider: LocalFontProvider::class)
            ->sidebarCollapsibleOnDesktop()
            ->navigationGroups(['المحتوى', 'الطلبة', 'المراجعة', 'التجارة', 'التطبيق', 'التشغيل', 'الإدارة'])
            ->globalSearchKeyBindings(['command+k', 'ctrl+k'])
            ->resourceCreatePageRedirect('index')
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([Dashboard::class])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->middleware(['web', ApplyLocale::class, DisableBladeIconComponents::class, DispatchServingFilamentEvent::class])
            ->authMiddleware([
                VerifyDashboardSession::class,
                Authenticate::class,
                RequireAdminMfa::class,
            ], isPersistent: true)
            ->authMiddleware([AuditAdminMutation::class]);
    }
}
