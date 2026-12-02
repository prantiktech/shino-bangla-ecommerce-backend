<?php

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\IncompleteOrderStatus;
use App\Http\Requests\Api\V1\Shop\Concerns\ChecksOutAnOrder;
use App\Models\IncompleteOrder;
use App\Rules\ContactIdentifier;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Recording a call: `contacted` once the customer has been rung (or `open`
 * to put it back), an internal note of what they said (empty clears it), and
 * the customer's details put right - name, mobile number, email, address and
 * their note - each only when sent.
 *
 * `converted` is never set as a status: the customer placing the order, or
 * staff completing it (`POST .../complete`), does that. A converted record's
 * status and details no longer change; its note still can.
 */
class UpdateIncompleteOrderRequest extends FormRequest
{
    use ChecksOutAnOrder;

    /** Address fields as sent, and the columns they are kept in. */
    protected const array ADDRESS = [
        'line1' => 'address_line1',
        'line2' => 'address_line2',
        'area' => 'area',
        'district_id' => 'district_id',
        'postcode' => 'postcode',
    ];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $record = $this->route('incompleteOrder');
        $converted = $record instanceof IncompleteOrder && $record->status === IncompleteOrderStatus::Converted;

        return [
            'status' => [$converted ? 'prohibited' : 'sometimes', Rule::in(array_map(
                static fn (IncompleteOrderStatus $status): string => $status->value,
                IncompleteOrderStatus::settable(),
            ))],
            'admin_note' => ['sometimes', 'nullable', 'string', 'max:2000'],

            'name' => [$converted ? 'prohibited' : 'sometimes', 'nullable', 'string', 'max:255'],
            'phone' => [$converted ? 'prohibited' : 'sometimes', 'nullable', 'string', new ContactIdentifier(phoneOnly: true)],
            'email' => [$converted ? 'prohibited' : 'sometimes', 'nullable', 'string', 'email:rfc', 'max:255'],
            'address' => [$converted ? 'prohibited' : 'sometimes', 'nullable', 'array'],
            'address.line1' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address.line2' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address.area' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address.district_id' => ['sometimes', 'nullable', 'integer', Rule::exists('locations', 'id')->where('level', 'district')],
            'address.postcode' => ['sometimes', 'nullable', 'string', 'max:16'],
            'note' => [$converted ? 'prohibited' : 'sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * The customer details sent, keyed by the columns they are kept in.
     *
     * @return array<string, mixed>
     */
    public function details(): array
    {
        $data = $this->validated();

        $details = array_intersect_key($data, array_flip(['name', 'phone', 'email', 'note']));
        $address = is_array($data['address'] ?? null) ? $data['address'] : [];

        foreach (self::ADDRESS as $field => $column) {
            if (array_key_exists($field, $address)) {
                $details[$column] = $address[$field];
            }
        }

        return $details;
    }

    protected function prepareForValidation(): void
    {
        $this->normalizePhones(['phone']);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'status.prohibited' => 'This one has become an order, so its status no longer changes. The note still can.',
            'status.in' => 'The status can be set to open or contacted. It becomes converted when the order is placed.',
            'name.prohibited' => 'This one has become an order, so change the details on the order instead.',
            'phone.prohibited' => 'This one has become an order, so change the details on the order instead.',
            'email.prohibited' => 'This one has become an order, so change the details on the order instead.',
            'address.prohibited' => 'This one has become an order, so change the details on the order instead.',
            'note.prohibited' => 'This one has become an order, so change the details on the order instead.',
        ];
    }
}
