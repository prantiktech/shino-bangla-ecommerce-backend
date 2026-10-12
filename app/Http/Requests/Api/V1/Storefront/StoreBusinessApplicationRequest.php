<?php

namespace App\Http\Requests\Api\V1\Storefront;

use App\Enums\BusinessType;
use App\Rules\ContactIdentifier;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * A business applying to buy wholesale, sent as one multipart form with its
 * documents.
 *
 * Documents are JPG, PNG, WebP or PDF, up to 4 MB each: the trade licence as
 * one to three files (`trade_license[]`, or a single `trade_license`), and
 * each side of the national ID card as one (`nid_front`, `nid_back`). Five
 * files at 4 MB stay under the server's 25 MB request limit.
 */
class StoreBusinessApplicationRequest extends FormRequest
{
    public const int MAX_FILE_KB = 4096;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * A single trade licence file is accepted as readily as a list of them.
     *
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        $data = parent::validationData();

        if (($data['trade_license'] ?? null) instanceof UploadedFile) {
            $data['trade_license'] = [$data['trade_license']];
        }

        return $data;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $document = ['file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:'.self::MAX_FILE_KB];

        return [
            'business_name' => ['required', 'string', 'max:255'],
            'business_type' => ['required', Rule::enum(BusinessType::class)],
            'trade_license_number' => ['required', 'string', 'max:100'],
            'bin_tin' => ['sometimes', 'nullable', 'string', 'max:50'],
            'business_address' => ['required', 'string', 'max:500'],
            'district_id' => ['required', 'integer', Rule::exists('locations', 'id')->where('level', 'district')],
            'interested_in' => ['sometimes', 'nullable', 'string', 'max:2000'],

            'contact_name' => ['required', 'string', 'max:255'],
            'designation' => ['sometimes', 'nullable', 'string', 'max:100'],
            'phone' => ['required', 'string', new ContactIdentifier(phoneOnly: true)],
            'email' => ['sometimes', 'nullable', 'string', 'email:rfc', 'max:255'],
            'alternate_phone' => ['sometimes', 'nullable', 'string', new ContactIdentifier(phoneOnly: true)],
            'message' => ['sometimes', 'nullable', 'string', 'max:2000'],

            'trade_license' => ['required', 'array', 'min:1', 'max:3'],
            'trade_license.*' => $document,
            'nid_front' => ['required', ...$document],
            'nid_back' => ['required', ...$document],

            // Honeypot: a field no person sees and no person fills in.
            'website' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['website.prohibited' => 'This application could not be sent.'];
    }
}
