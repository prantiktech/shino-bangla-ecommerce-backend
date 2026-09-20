<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Models\Product;
use App\Services\Catalog\ProductRules;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * A product as the back office sends it, shared by create and edit. The rules
 * themselves live in {@see ProductRules}, which spreadsheet imports use too.
 */
abstract class ProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Whether this is a new product, where name, category and variants are
     * required rather than optional.
     */
    abstract protected function creating(): bool;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $product = $this->route('product');

        /** @var array<string, mixed> $input */
        $input = $this->all();

        return ProductRules::rules($input, $product instanceof Product ? $product->id : null, $this->creating());
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            /** @var array<string, mixed> $input */
            $input = $this->all();

            ProductRules::check($validator, $input);
        }];
    }
}
