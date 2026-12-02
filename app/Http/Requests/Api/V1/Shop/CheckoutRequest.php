<?php

namespace App\Http\Requests\Api\V1\Shop;

use App\Http\Requests\Api\V1\Shop\Concerns\ChecksOutAnOrder;
use App\Rules\ContactIdentifier;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Placing the cart as an order, signed in or not.
 *
 * A signed-in customer may use an address from their address book. A visitor
 * (cart in `X-Cart-Token`) gives what Buy Now asks of one: a name, a
 * **mobile number** - how the shop confirms the order, how it is tracked, and
 * how it is later joined to an account - an optional email, and the address
 * typed out.
 */
class CheckoutRequest extends FormRequest
{
    use ChecksOutAnOrder;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * Give either `address_id` - one of the customer's saved addresses - or a
     * full `address`. `billing_address_id` or `billing_address` are optional;
     * left out, the delivery address is used for both. Visitors have no saved
     * addresses, so they always send `address`, plus `name` and `phone`.
     *
     * The coupon comes from the cart, not from here.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $signedIn = $this->user() !== null;
        $saved = Rule::exists('addresses', 'id')->where('user_id', $this->user()?->id)->whereNull('deleted_at');
        $typed = ! $signedIn || ! $this->filled('address_id');

        return [
            'name' => [$signedIn ? 'sometimes' : 'required', 'string', 'max:255'],
            'phone' => [$signedIn ? 'sometimes' : 'required', 'string', new ContactIdentifier(phoneOnly: true)],
            'email' => ['sometimes', 'nullable', 'string', 'email:rfc', 'max:255'],

            'address_id' => $signedIn ? ['required_without:address', 'integer', $saved] : ['prohibited'],
            'billing_address_id' => $signedIn ? ['sometimes', 'nullable', 'integer', $saved] : ['prohibited'],
            ...$this->addressRules('address', required: $typed),
            ...$this->addressRules('billing_address', required: false),
            ...$this->paymentRules(),
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->normalizePhones(['phone', 'address.phone', 'billing_address.phone']);
    }
}
