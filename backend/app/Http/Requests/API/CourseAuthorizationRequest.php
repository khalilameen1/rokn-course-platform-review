<?php

namespace App\Http\Requests\API;

use App\Models\Coupon;
use App\Models\CourseAccessPlan;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CourseAuthorizationRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (! $this->filled('idempotency_key') && $this->hasHeader('Idempotency-Key')) {
            $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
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
        return [
            'course_id' => 'required|exists:courses,id',
            'access_plan_code' => ['required', 'string', Rule::in(CourseAccessPlan::codes())],
            'coupon_code' => ['nullable', 'string', ...Coupon::codeLengthRules()],
            // A wallet debit is bound to the total the learner reviewed, exactly
            // like course-checkouts and the plan-upgrade purchase.
            'expected_price' => 'required|integer|min:0|max:100000000',
            'expected_course_revision' => 'nullable|integer|min:1',
            'idempotency_key' => [
                'nullable',
                'string',
                'min:16',
                'max:140',
                'regex:/^[A-Za-z0-9][A-Za-z0-9._:-]{15,139}$/',
            ],
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->hasHeader('Idempotency-Key')
                || ! array_key_exists('idempotency_key', $this->all())) {
                return;
            }

            $bodyKey = $this->input('idempotency_key');
            $headerKey = $this->header('Idempotency-Key');
            if (! is_string($bodyKey)
                || ! is_string($headerKey)
                || ! hash_equals($bodyKey, $headerKey)) {
                $validator->errors()->add(
                    'idempotency_key',
                    'أعد محاولة الشراء'
                );
            }
        }];
    }

    /** @return array */
    public function messages()
    {
        return [
            'course_id.required' => 'Course ID is required',
            'course_id.exists' => 'Course not found',
        ];
    }
}
