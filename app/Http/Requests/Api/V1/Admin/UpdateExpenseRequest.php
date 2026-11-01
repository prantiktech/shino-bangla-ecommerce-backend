<?php

namespace App\Http\Requests\Api\V1\Admin;

/**
 * Correcting an expense. Any field may be sent on its own; the rules are
 * those of entering one.
 */
class UpdateExpenseRequest extends StoreExpenseRequest {}
