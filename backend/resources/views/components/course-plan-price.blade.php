@if(($plan['code'] ?? '') === 'grant')
    إتاحة المنحة
@elseif(isset($plan['price_egp']) && $plan['price_egp'] > 0)
    {{ \App\Support\Money::ofEgp($plan['price_egp'])->toDecimalString(2) }} جنيه
@else
    السعر غير محدد
@endif
