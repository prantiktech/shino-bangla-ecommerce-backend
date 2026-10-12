<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\ContactRuleKind;
use App\Enums\ContactRuleType;
use App\Rules\ContactIdentifier;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Blocking a phone number or IP address, or vouching for a phone number.
 *
 * Setting a rule on a value that already has one replaces it, so "trust this
 * blocked customer" is one request. Only phone numbers can be trusted.
 */
class StoreContactRuleRequest extends FormRequest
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
        $isPhone = $this->input('type') === ContactRuleType::Phone->value;

        return [
            'type' => ['required', Rule::enum(ContactRuleType::class)],
            'value' => $isPhone
                ? ['required', 'string', new ContactIdentifier(phoneOnly: true)]
                : ['required', 'string', 'ip'],
            'rule' => [
                'required',
                Rule::enum(ContactRuleKind::class),
                // An address is shared by everyone on the same mobile network;
                // vouching for it would vouch for all of them.
                $isPhone ? 'string' : Rule::in([ContactRuleKind::Blocked->value]),
            ],
            'reason' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['rule.in' => 'Only a phone number can be trusted. An IP address can only be blocked.'];
    }
}
