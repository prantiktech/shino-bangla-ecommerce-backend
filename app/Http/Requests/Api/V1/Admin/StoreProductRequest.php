<?php

namespace App\Http\Requests\Api\V1\Admin;

class StoreProductRequest extends ProductRequest
{
    protected function creating(): bool
    {
        return true;
    }
}
