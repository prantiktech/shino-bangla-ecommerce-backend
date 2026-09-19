<?php

namespace App\Http\Requests\Api\V1\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SyncProductLinksRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Each list sent replaces that kind of link entirely, in the order given.
     * Leave a list out to keep it as it is.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'related' => ['sometimes', 'array', 'max:50'],
            'related.*' => ['integer', 'distinct', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'cross_sell' => ['sometimes', 'array', 'max:50'],
            'cross_sell.*' => ['integer', 'distinct', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'upsell' => ['sometimes', 'array', 'max:50'],
            'upsell.*' => ['integer', 'distinct', Rule::exists('products', 'id')->whereNull('deleted_at')],
        ];
    }
}
