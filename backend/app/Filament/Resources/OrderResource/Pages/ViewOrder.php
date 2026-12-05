<?php

namespace App\Filament\Resources\OrderResource\Pages;

use App\Models\FinancialEntitlementHold;
use App\Rules\BusinessDateTime;
use App\Http\Requests\Admin\OrderSettlementRequest;
use App\Support\CourseCompensationInput;
use App\Exceptions\SettlementRejected;

use App\Filament\Resources\OrderResource;
use App\Models\Order;
use App\Services\AdminOrderSettlementService;
use App\Services\AdminPaymentOperationsReadService;
use App\Services\OrderLifecycleService;
use App\Services\SupportCaseCompensationService;
use App\Support\BusinessClock;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Validation\ValidationException;

/** @extends ViewRecord<Order> */
final class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    private ?array $details = null;

    private ?int $remainingCompensation = null;

    public function getTitle(): string
    {
        return 'الطلب #'.$this->getRecord()->id;
    }

    public function details(): array
    {
        return $this->details ??= app(AdminPaymentOperationsReadService::class)->show($this->getRecord());
    }

    public function order(): Order
    {
        return $this->details()['order'];
    }

    public function compensableCoins(): int
    {
        return $this->remainingCompensation ??= app(SupportCaseCompensationService::class)->remainingCompensableCoins($this->order());
    }

    public function canRecordSettlement(): bool
    {
        return AdminOrderSettlementService::refusalFor($this->order()) === null;
    }

    public function canCompensate(): bool
    {
        $order = $this->order();

        return $order->getAttribute('coin_allocation_complete') && $this->compensableCoins() > 0;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('settlement')->label('توثيق التسوية')->authorize(fn (): bool => OrderResource::allows('record-settlement'))
                ->visible(fn (): bool => $this->canRecordSettlement())->requiresConfirmation()
                ->modalDescription('طابق الأرقام مع كشف المزود — لا يمكن تعديلها بعد الحفظ')->modalSubmitActionLabel('توثيق التسوية')
                ->fillForm(fn (): array => ['gross_amount' => $this->order()->gateway_gross_amount ?? $this->order()->final_amount,
                    'currency' => $this->order()->gateway_currency ?: 'EGP', 'settled_at' => BusinessClock::now()->format('Y-m-d H:i:s')])
                ->schema([
                    TextInput::make('gross_amount')->label('الإجمالي')->required()->numeric()->minValue(OrderSettlementRequest::MIN_GROSS)->maxValue(OrderSettlementRequest::MAX_AMOUNT),
                    TextInput::make('currency')->label('العملة')->required()->length(3)->regex(OrderSettlementRequest::CURRENCY_PATTERN),
                    TextInput::make('fee_amount')->label('كل الرسوم والاستقطاعات')->required()->numeric()->minValue(0)->maxValue(OrderSettlementRequest::MAX_AMOUNT),
                    TextInput::make('net_amount')->label('الصافي')->required()->numeric()->minValue(0)->maxValue(OrderSettlementRequest::MAX_AMOUNT),
                    DateTimePicker::make('settled_at')->label('تاريخ التسوية بتوقيت القاهرة')->native()->seconds(false)->required()->rule(new BusinessDateTime),
                    TextInput::make('provider_reference')->label('مرجع كشف المزود')->required()->minLength(OrderSettlementRequest::MIN_REFERENCE_LENGTH)->maxLength(OrderSettlementRequest::MAX_REFERENCE_LENGTH),
                ])->action(fn (Action $action, array $data) => $this->perform($action, 'record-settlement', fn () => app(AdminOrderSettlementService::class)->record($this->getRecord(), $data, (int) auth('web')->id()))),
            Action::make('compensate')->label('تعويض الطالب')->color('warning')->authorize(fn (): bool => OrderResource::allows('compensate-course'))
                ->visible(fn (): bool => $this->canCompensate())->requiresConfirmation()
                ->modalDescription('تعود العملات إلى مكوناتها الأصلية دون إلغاء وصول الطالب إلى الكورس')->modalSubmitActionLabel('تأكيد التعويض')
                ->schema([
                    TextInput::make('amount')->label('عدد العملات')->required()->integer()->minValue(1)->maxValue(fn (): int => min(CourseCompensationInput::MAX_COINS, $this->compensableCoins()))
                        ->helperText(fn (): string => 'المتاح للتعويض '.$this->compensableCoins().' عملة'),
                    Textarea::make('note')->label('سبب التعويض ورقم المرجع')->required()->minLength(CourseCompensationInput::MIN_NOTE_LENGTH)->maxLength(CourseCompensationInput::MAX_NOTE_LENGTH)->rows(3),
                ])->action(fn (Action $action, array $data) => $this->perform($action, 'compensate-course', fn () => app(OrderLifecycleService::class)->compensateCourseOrder(
                    $this->getRecord(), (int) $data['amount'], trim($data['note']),
                    OrderLifecycleService::compensationKey($this->getRecord()->id, $data['amount'], $data['note']), (int) auth('web')->id()))),
            Action::make('resolve')->label('اعتماد قرار المراجعة')->color('warning')->authorize(fn (): bool => OrderResource::allows('resolve-financial-review'))
                ->visible(fn (): bool => $this->order()->financial_status === Order::FINANCIAL_REVIEW_REQUIRED && $this->order()->package_id !== null)
                ->requiresConfirmation()->modalDescription('راجع مستندات القرار — يؤثر القرار في رصيد الطالب واستحقاقاته')->modalSubmitActionLabel('اعتماد القرار')
                ->schema([
                    Select::make('resolution')->label('القرار')->required()->options(FinancialEntitlementHold::RESOLUTIONS),
                    Textarea::make('note')->label('سبب القرار ورقم المرجع')->required()->minLength(FinancialEntitlementHold::NOTE_MIN)->maxLength(FinancialEntitlementHold::NOTE_MAX)->rows(3),
                ])->action(fn (Action $action, array $data) => $this->perform($action, 'resolve-financial-review', fn () => app(OrderLifecycleService::class)->resolveFinancialReview(
                    $this->getRecord(), $data['resolution'], OrderLifecycleService::resolutionKey($this->getRecord()->id, $data['resolution'], $data['note']),
                    (int) auth('web')->id(), trim($data['note'])))),
        ];
    }

    private function perform(Action $action, string $route, Closure $operation): void
    {
        abort_unless(OrderResource::allows($route), 403);
        try {
            $operation();
        } catch (ValidationException $exception) {
            $path = $this->getMountedActionSchema(mountedAction: $action)?->getStatePath();
            if ($path === null) {
                throw $exception;
            }
            $errors = [];
            foreach ($exception->errors() as $key => $messages) {
                $errors[$path.'.'.$key] = $messages;
            }
            throw ValidationException::withMessages($errors);
        } catch (SettlementRejected $exception) {
            Notification::make()->title($exception->reason->message())->warning()->send();
            throw new Halt;
        } catch (\DomainException|\InvalidArgumentException|\UnexpectedValueException) {
            Notification::make()->title('تعذر حفظ الإجراء — راجع البيانات وحالة الطلب ثم أعد المحاولة')->warning()->send();
            throw new Halt;
        }
        $this->getRecord()->refresh();
        $this->details = null;
        $this->remainingCompensation = null;
        Notification::make()->title('تم حفظ الإجراء')->success()->send();
    }
}
