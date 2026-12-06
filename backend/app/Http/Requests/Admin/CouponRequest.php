<?php

namespace App\Http\Requests\Admin;

use App\Support\EditorialImageUpload;

use App\Rules\BusinessDateTime;
use App\Models\Coupon;
use App\Support\UnicodeText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CouponRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['name_ar', 'name_en'] as $field) {
            if ($this->input($field) !== null) {
                $this->merge([$field => UnicodeText::clean($this->input($field), false)]);
            }
        }
        if ($this->has('code')) {
            $this->merge(['code' => UnicodeText::identifier($this->input('code'))]);
        }
    }

    /** @return bool */
    public function authorize()
    {
        return true;
    }

    /** @return array */
    public function rules()
    {
        $intentCouponId = $this->isMethod('post')
            ? Coupon::withTrashed()->where('authoring_request_id', (string) $this->input('authoring_request_id'))->value('id')
            : null;

        return [
            'name_ar' => 'required|string|min:'.Coupon::ARABIC_NAME_MIN_LENGTH.'|max:'.Coupon::NAME_LENGTH,
            'name_en' => 'nullable|string|max:'.Coupon::NAME_LENGTH,
            'code' => [
                'required',
                'string',
                ...Coupon::codeLengthRules(),
                Rule::unique('coupons', 'code')->ignore($this->route('coupon') ?: $intentCouponId),
            ],
            'balance' => 'required|integer|between:'.Coupon::MIN_DISCOUNT_PERCENT.','.Coupon::MAX_DISCOUNT_PERCENT,
            'course_id' => 'nullable|integer|exists:courses,id',
            'starts_at' => ['nullable', new BusinessDateTime],
            'max_redemptions' => 'nullable|integer|min:1|max:'.Coupon::MAX_REDEMPTIONS,
            'expiry_date' => 'required|date_format:Y-m-d',
            'active' => 'required|boolean',
            'image' => EditorialImageUpload::requestRules(),
            'authoring_request_id' => [$this->isMethod('post') ? 'required' : 'nullable', 'uuid'],
            'editor_version' => [$this->isMethod('put') || $this->isMethod('patch') ? 'required' : 'nullable', 'string', 'size:64'],
        ];
    }

    /**
     * @return array
     */
    public function attributes()
    {
        return [
            'code' => 'كود الكوبون',
            'balance' => 'نسبة الخصم',
            'expiry_date' => 'تاريخ الانتهاء',

        ];
    }
}
