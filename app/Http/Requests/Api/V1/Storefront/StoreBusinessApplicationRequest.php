<?php

namespace App\Http\Requests\Api\V1\Storefront;

use App\Rules\ContactIdentifier;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * A B2B quotation request, sent as one multipart form with its attachments.
 *
 * Required: the contact's name, a Bangladeshi mobile number and the products
 * wanted. Optional: company, email, a preferred brand (none = any suitable
 * brand), a message, and up to five attachments of 10 MB each - PDF, Word
 * (DOC, DOCX) or an image (JPG, PNG, WebP). Five full files stay under the
 * server's 55 MB request limit.
 */
class StoreBusinessApplicationRequest extends FormRequest
{
    public const int MAX_FILE_KB = 10240;

    public const int MAX_FILES = 5;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * A single attachment is accepted as readily as a list of them.
     *
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        $data = parent::validationData();

        if (($data['attachments'] ?? null) instanceof UploadedFile) {
            $data['attachments'] = [$data['attachments']];
        }

        return $data;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'contact_name' => ['required', 'string', 'max:255'],
            'business_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'string', 'email:rfc', 'max:255'],
            'phone' => ['required', 'string', new ContactIdentifier(phoneOnly: true)],
            'interested_in' => ['required', 'string', 'max:2000'],
            'brand_id' => [
                'sometimes', 'nullable', 'integer',
                Rule::exists('brands', 'id')->where('is_active', true)->whereNull('deleted_at'),
            ],
            'message' => ['sometimes', 'nullable', 'string', 'max:2000'],

            'attachments' => ['sometimes', 'array', 'max:'.self::MAX_FILES],
            'attachments.*' => ['file', 'mimes:pdf,doc,docx,jpg,jpeg,png,webp', 'max:'.self::MAX_FILE_KB],

            // Honeypot: a field no person sees and no person fills in.
            'website' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'contact_name.required' => 'Enter your name.',
            'phone.required' => 'Enter your mobile number.',
            'interested_in.required' => 'List the products you need.',
            'brand_id.exists' => 'Choose a brand from the list.',
            'attachments.array' => 'Send the files as a list.',
            'attachments.max' => 'Attach at most '.self::MAX_FILES.' files.',
            'attachments.*.file' => 'The file could not be uploaded. Please try again.',
            'attachments.*.mimes' => 'Use a PDF, Word (DOC, DOCX) or image (JPG, PNG, WebP) file.',
            'attachments.*.max' => 'Each file must be 10 MB or smaller.',
            'website.prohibited' => 'This request could not be sent.',
        ];
    }
}
