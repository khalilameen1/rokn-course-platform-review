<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Auth\AdminPermissionMatrix;
use App\Models\Contact;
use App\Support\BusinessClock;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** @extends ReadResource<Contact> */
final class ContactResource extends ReadResource
{
    protected static bool $isDiscovered = true;

    protected static string|\UnitEnum|null $navigationGroup = 'المراجعة';

    protected static ?int $navigationSort = 40;

    protected static ?string $model = Contact::class;

    protected static ?string $modelLabel = 'رسالة تواصل';

    protected static ?string $pluralModelLabel = 'رسائل التواصل';

    protected static ?string $recordTitleAttribute = 'name';

    protected static string $legacyListRoute = 'admin.contacts.index';

    public static function getNavigationBadge(): ?string
    {
        return app(\App\Services\AdminSidebarDataService::class)->contactsBadge(auth('web')->user());
    }

    public static function allows(string $action, string $method = 'POST'): bool
    {
        return app(AdminPermissionMatrix::class)->allows(auth('web')->user(), 'admin.contacts.'.$action, $method);
    }

    public static function status(Contact $record): string
    {
        return $record->isAccountDeletionRequest()
            ? ($record->isFulfilled() ? 'مكتمل' : ($record->isResolved() ? 'مغلق' : ($record->isProcessing() ? 'قيد المعالجة' : 'طلب جديد')))
            : ($record->read ? 'مقروءة' : 'غير مقروءة');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['resolver', 'resolvedUser']);
    }

    private static function callUrl(Contact $record): ?string
    {
        if ($record->isAccountDeletionRequest()) {
            return null;
        }

        $number = \App\Support\PhoneNumber::e164((string) $record->phone, allowEgyptianLocal: true);

        return $number === null ? null : 'tel:'.$number;
    }

    public static function replyUrl(Contact $record): ?string
    {
        return $record->isAccountDeletionRequest() ? null : 'mailto:'.$record->email;
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('المرسل')->searchable()->wrap()
                ->url(fn (string $state, Contact $record): string => self::getUrl('view', ['record' => $record]))
                ->description(fn (Contact $record) => view('filament.contacts.sender-email', ['contact' => $record, 'replyUrl' => self::replyUrl($record)])),
            TextColumn::make('kind')->label('النوع')->state(fn (Contact $record): string => $record->isAccountDeletionRequest() ? 'حذف حساب' : 'رسالة'),
            TextColumn::make('state')->label('الحالة')->badge()->state(fn (Contact $record): string => self::status($record)),
            TextColumn::make('email')->label('البريد')->searchable()->visibleFrom('md')
                ->url(fn (Contact $record): ?string => self::replyUrl($record))
                ->copyable(fn (Contact $record): bool => self::replyUrl($record) === null)->extraAttributes(['dir' => 'ltr']),
            TextColumn::make('phone')->label('الهاتف')->url(fn (Contact $record): ?string => self::callUrl($record))->searchable()->visibleFrom('md')->extraAttributes(['dir' => 'ltr']),
            TextColumn::make('created_at')->label('التاريخ')->dateTime('Y-m-d H:i')->timezone(BusinessClock::timezoneName())->sortable()->visibleFrom('md'),
        ])->defaultSort(fn (Builder $query): Builder => $query->orderBy('read')->orderByDesc('id'))->defaultPaginationPageOption(30)->paginated([10, 30, 50, 100])->poll('30s')
            ->filters([TernaryFilter::make('read')->label('مقروءة'),
                SelectFilter::make('resolution_status')->label('معالجة طلب الحذف')->options([
                    Contact::RESOLUTION_PENDING => 'جديد', Contact::RESOLUTION_PROCESSING => 'قيد المعالجة',
                    Contact::RESOLUTION_CLOSED => 'مغلق', Contact::RESOLUTION_FULFILLED => 'مكتمل',
                ])->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                    ? $query->withResolution($data['value']) : $query),
            ])->recordActions([ViewAction::make()])->emptyStateHeading('لا توجد رسائل')->emptyStateDescription('');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('الرسالة')->columns(2)->schema([
                TextEntry::make('name')->label('الاسم')->placeholder('—'),
                TextEntry::make('state')->label('الحالة')->state(fn (Contact $record): string => self::status($record))->badge(),
                TextEntry::make('email')->label('البريد')->copyable()->extraAttributes(['dir' => 'ltr']),
                TextEntry::make('phone')->label('الهاتف')->url(fn (Contact $record): ?string => self::callUrl($record))->copyable(fn (Contact $record): bool => self::callUrl($record) === null)->extraAttributes(['dir' => 'ltr']),
                TextEntry::make('created_at')->label('وقت الإرسال')->dateTime('Y-m-d H:i')->timezone(BusinessClock::timezoneName()),
                TextEntry::make('message')->label('المحتوى')->columnSpanFull(),
            ])->columnSpanFull(),
            Section::make('الحساب المطابق')->visible(fn (Contact $record): bool => $record->isAccountDeletionRequest() && ! $record->isResolved())->schema([
                TextEntry::make('matched_account')->label('مطابقة البريد')
                    ->state(fn (ContactResource\Pages\ViewContact $livewire): string => $livewire->matchedAccountLabel())
                    ->helperText('مطابقة البريد ليست تحققًا من هوية مقدم الطلب'),
            ])->columnSpanFull(),
            Section::make('نتيجة المعالجة')->visible(fn (Contact $record): bool => $record->isResolved())->columns(2)->schema([
                TextEntry::make('outcome')->label('النتيجة')->state(fn (Contact $record): string => [
                    ...Contact::CLOSURE_OUTCOMES, Contact::MANUAL_VERIFIED_DELETION => 'حُذف الحساب بعد التحقق من صاحبه',
                ][data_get($record->getAttribute('resolution_metadata'), 'outcome')] ?? 'مغلق بعد المراجعة'),
                TextEntry::make('resolver.name')->label('أغلق الطلب')->placeholder('مسؤول غير متاح'),
                TextEntry::make('resolved_at')->label('وقت الإغلاق')->dateTime('Y-m-d H:i')->timezone(BusinessClock::timezoneName()),
                TextEntry::make('resolution_note')->label('ملاحظة المعالجة')->state(fn (Contact $record) => data_get($record->getAttribute('resolution_metadata'), 'note'))->placeholder('—')->columnSpanFull(),
            ])->columnSpanFull(),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ContactResource\Pages\ListContacts::route('/'), 'view' => ContactResource\Pages\ViewContact::route('/{record}')];
    }
}
