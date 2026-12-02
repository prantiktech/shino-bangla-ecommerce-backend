<?php

namespace App\Http\Requests\Api\V1\Storefront;

use App\Rules\ContactIdentifier;
use App\Services\Catalog\ProductCatalog;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A B2B quotation request, sent as one multipart form with its attachments.
 *
 * Required: the contact's name, a Bangladeshi mobile number, and what they
 * want - products picked from the shop (`product_ids`, up to 20), a written
 * description (`interested_in`), or both. Optional: company, email, a
 * preferred brand (no longer on the form), a message, and up to five
 * attachments of 10 MB each - PDF, Word (DOC, DOCX) or an image (JPG, PNG,
 * WebP). Five full files stay under the server's 55 MB request limit.
 */
class StoreBusinessApplicationRequest extends FormRequest
{
    public const int MAX_FILE_KB = 10240;

    public const int MAX_FILES = 5;

    public const int MAX_PRODUCTS = 20;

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
            'interested_in' => ['required_without:product_ids', 'nullable', 'string', 'max:2000'],
            'product_ids' => ['sometimes', 'array', 'max:'.self::MAX_PRODUCTS],
            'product_ids.*' => ['integer', 'distinct'],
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
     * Only products the shop is showing may be picked.
     *
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $ids = $this->productIds();

            if ($ids === [] || $validator->errors()->has('product_ids') || $validator->errors()->has('product_ids.*')) {
                return;
            }

            if (count(app(ProductCatalog::class)->visibleAmong($ids)) !== count($ids)) {
                $validator->errors()->add('product_ids', 'One of the products is no longer available. Please remove it and try again.');
            }
        }];
    }

    /**
     * The picked product ids, in the order picked.
     *
     * @return list<int>
     */
    public function productIds(): array
    {
        $ids = $this->input('product_ids', []);

        return is_array($ids)
            ? array_values(array_map('intval', array_filter($ids, static fn (mixed $id): bool => is_numeric($id))))
            : [];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'contact_name.required' => 'Enter your name.',
            'phone.required' => 'Enter your mobile number.',
            'interested_in.required_without' => 'Pick at least one product or describe what you need.',
            'product_ids.array' => 'Send the products as a list.',
            'product_ids.max' => 'Pick at most '.self::MAX_PRODUCTS.' products.',
            'product_ids.*.integer' => 'Pick the products from the list.',
            'product_ids.*.distinct' => 'A product is picked more than once.',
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
