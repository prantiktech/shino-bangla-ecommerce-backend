<?php

namespace App\Http\Requests\Api\V1\Admin;

/**
 * Send only what changes. `variants`, when sent, is the complete new set and
 * must come with `option_type_id`; include each kept variant's `id`.
 */
class UpdateProductRequest extends ProductRequest
{
    protected function creating(): bool
    {
        return false;
    }
}
