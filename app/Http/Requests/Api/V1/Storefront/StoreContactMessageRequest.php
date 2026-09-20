<?php

namespace App\Http\Requests\Api\V1\Storefront;

use App\Rules\ContactIdentifier;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A message from the contact form.
 *
 * At least one way of replying is required - an email address or a mobile
 * number - since a message the shop cannot answer helps nobody.
 */
class StoreContactMessageRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required_without:phone', 'nullable', 'string', 'email:rfc', 'max:255'],
            'phone' => ['required_without:email', 'nullable', 'string', new ContactIdentifier(phoneOnly: true)],
            'subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'message' => ['required', 'string', 'max:5000'],

            // Honeypot: a field no person sees and no person fills in.
            'website' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['website.prohibited' => 'This message could not be sent.'];
    }
}
