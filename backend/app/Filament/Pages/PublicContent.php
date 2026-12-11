<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Auth\AdminPermissionMatrix;
use App\Filament\Support\FormValidation;
use App\Services\AdminPublicContentAuthoringService;
use App\Services\ManagedPublicContentService;
use App\Support\ManagedContentPage;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/** @property-read Schema $form */
final class PublicContent extends Page
{
    protected static ?string $title = 'النصوص المنشورة';

    protected static string|\UnitEnum|null $navigationGroup = 'الإدارة';

    protected static ?int $navigationSort = 20;

    protected string $view = 'filament.pages.public-content';

    public array $data = [];

    #[Locked]
    public string $editorVersion;

    /** @var list<string> */
    #[Locked]
    public array $publishedFields = [];

    public static function canAccess(): bool
    {
        return app(AdminPermissionMatrix::class)->allows(auth('web')->user(), 'admin.about', 'GET');
    }

    public function canSave(): bool
    {
        return app(AdminPermissionMatrix::class)->allows(auth('web')->user(), 'admin.abouts.update', 'PATCH');
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);
        $this->fillStoredContent();
    }

    private function fillStoredContent(): void
    {
        $state = app(AdminPublicContentAuthoringService::class)->editorState();
        $this->editorVersion = $state['editorVersion'];
        $content = $state['about']->only(ManagedContentPage::fields());
        $this->publishedFields = array_keys(array_filter(
            $content,
            fn (?string $text, string $field): bool => ManagedPublicContentService::publishedBody($field, $text) !== null,
            ARRAY_FILTER_USE_BOTH,
        ));
        $this->form->fill($content);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->disabled(fn (): bool => ! $this->canSave())->components([
            Tabs::make('published-content')->persistTabInQueryString('tab')->tabs(
                array_map(fn (ManagedContentPage $page): Tab => Tab::make($page->label())->key($page->tab(), isInheritable: false)->schema([
                    $this->translationField($page, 'ar'),
                    $this->translationField($page, 'en')->extraAttributes(['dir' => 'ltr']),
                ]), ManagedContentPage::cases())
            ),
        ])->columns(1);
    }

    private function translationField(ManagedContentPage $page, string $locale): MarkdownEditor
    {
        $field = $page->field($locale);

        return MarkdownEditor::make($field)
            ->extraFieldWrapperAttributes(['data-translation-field' => $field])
            ->label($page->label().($locale === 'ar' ? ' بالعربية' : ' بالإنجليزية'))
            ->toolbarButtons(['bold', 'italic', 'heading', 'bulletList', 'orderedList', 'link', 'undo', 'redo'])
            ->maxLength(AdminPublicContentAuthoringService::MAX_TEXT_LENGTH)
            ->hint($page === ManagedContentPage::About ? null :
                'نشر نص مخصص بيستبدل الوثيقة كلها بالمحتوى اللي كتبته في الموقع والتطبيق')
            ->helperText(fn (): string => in_array($field, $this->publishedFields, true)
                ? 'النص المحفوظ منشور من الداش'
                : 'مفيش نص منشور من الداش باللغة دي والصفحة بتعرض النص الافتراضي')
            ->hintAction(Action::make('preview-'.$field)
                ->label('معاينة النص الظاهر')
                ->url(fn (): string => route($page->value, ['lang' => $locale]))
                ->openUrlInNewTab());
    }

    protected function getHeaderActions(): array
    {
        return [ActionGroup::make(array_map(fn (ManagedContentPage $page): Action => Action::make('preview-'.$page->value)->label($page->label())->url(route($page->value))->openUrlInNewTab(),
            ManagedContentPage::cases()))->label('معاينة الصفحة')->button()];
    }

    public function save(): void
    {
        abort_unless($this->canSave(), 403);
        $data = $this->form->getState();
        try {
            app(AdminPublicContentAuthoringService::class)->save($data, $this->editorVersion);
        } catch (ValidationException $exception) {
            if (isset($exception->errors()['editor_version'])) {
                Notification::make()->title('تغيّر النص المنشور')->body('أعد تحميل الصفحة قبل الحفظ')->warning()->send();

                return;
            }
            throw FormValidation::forRecord($exception);
        }
        $this->fillStoredContent();
        Notification::make()->title('تم حفظ التغييرات')->success()->send();
    }
}
