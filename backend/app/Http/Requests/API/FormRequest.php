<?php

namespace App\Http\Requests\API;

use Illuminate\Foundation\Http\FormRequest as LaravelFormRequest;

abstract class FormRequest extends LaravelFormRequest
{
    /** @return array */
    abstract public function rules();

    /** @return bool */
    abstract public function authorize();
}
