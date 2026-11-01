<?php

namespace App\Http\Requests\Api\V1\Admin;

/**
 * Renaming an expense category, or changing its description. Expenses
 * already entered under it show the new name.
 */
class UpdateExpenseCategoryRequest extends StoreExpenseCategoryRequest {}
