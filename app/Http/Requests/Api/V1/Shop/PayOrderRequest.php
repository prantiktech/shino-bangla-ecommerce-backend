<?php

namespace App\Http\Requests\Api\V1\Shop;

use App\Rules\ContactIdentifier;
use App\Services\Auth\IdentifierNormalizer;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Starting an online payment for an order already placed.
 *
 * A signed-in customer needs nothing: the order is found among their own. A
 * guest gives the mobile number the order was placed with, which is what shows
 * the order is theirs.
 */
class PayOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'phone' => [$this->user() === null ? 'required' : 'sometimes', 'string', new ContactIdentifier(phoneOnly: true)],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('phone'))) {
            $identifier = app(IdentifierNormalizer::class)->normalize($this->string('phone')->toString());

            if ($identifier !== null && ! $identifier->isEmail()) {
                $this->merge(['phone' => $identifier->value]);
            }
        }
    }
}
