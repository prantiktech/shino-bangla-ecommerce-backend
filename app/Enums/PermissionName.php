<?php

namespace App\Enums;

/**
 * Every granular capability a staff member can be granted.
 *
 * Permissions are the unit of authorisation in this application: policies and
 * routes check permissions, never roles. This list is fixed in code because
 * each entry corresponds to something the code actually enforces — the super
 * administrator composes roles out of these, but cannot invent new ones.
 *
 * Roles, by contrast, are data: they are created in the back office at runtime.
 * See {@see RoleName} for the two the application reserves for itself.
 */
enum PermissionName: string
{
    case ProductsView = 'products.view';
    case ProductsCreate = 'products.create';
    case ProductsUpdate = 'products.update';
    case ProductsDelete = 'products.delete';
    case ProductsImport = 'products.import';
    case ProductsExport = 'products.export';

    case CategoriesView = 'categories.view';
    case CategoriesCreate = 'categories.create';
    case CategoriesUpdate = 'categories.update';
    case CategoriesDelete = 'categories.delete';

    case BrandsView = 'brands.view';
    case BrandsCreate = 'brands.create';
    case BrandsUpdate = 'brands.update';
    case BrandsDelete = 'brands.delete';

    case InventoryView = 'inventory.view';
    case InventoryAdjust = 'inventory.adjust';
    case InventoryReceive = 'inventory.receive';

    case ShippingView = 'shipping.view';
    case ShippingUpdate = 'shipping.update';

    case OrdersView = 'orders.view';
    case OrdersCreate = 'orders.create';
    case OrdersUpdate = 'orders.update';
    case OrdersFulfil = 'orders.fulfil';
    case OrdersCancel = 'orders.cancel';
    case OrdersRefund = 'orders.refund';

    case CouriersView = 'couriers.view';
    case CouriersUpdate = 'couriers.update';

    case CustomersView = 'customers.view';
    case CustomersUpdate = 'customers.update';
    case CustomersDelete = 'customers.delete';

    case DiscountsView = 'discounts.view';
    case DiscountsCreate = 'discounts.create';
    case DiscountsUpdate = 'discounts.update';
    case DiscountsDelete = 'discounts.delete';

    case ReviewsView = 'reviews.view';
    case ReviewsCreate = 'reviews.create';
    case ReviewsModerate = 'reviews.moderate';
    case ReviewsDelete = 'reviews.delete';

    case ReportsView = 'reports.view';
    case ReportsExport = 'reports.export';

    case SettingsView = 'settings.view';
    case SettingsUpdate = 'settings.update';

    case StaffView = 'staff.view';
    case StaffCreate = 'staff.create';
    case StaffUpdate = 'staff.update';
    case StaffDelete = 'staff.delete';

    case RolesView = 'roles.view';
    case RolesCreate = 'roles.create';
    case RolesUpdate = 'roles.update';
    case RolesDelete = 'roles.delete';
    case RolesAssign = 'roles.assign';

    case MediaUpload = 'media.upload';
    case MediaDelete = 'media.delete';

    case StorefrontView = 'storefront.view';
    case StorefrontUpdate = 'storefront.update';

    case ContentView = 'content.view';
    case ContentCreate = 'content.create';
    case ContentUpdate = 'content.update';
    case ContentDelete = 'content.delete';

    case MarketingView = 'marketing.view';
    case MarketingUpdate = 'marketing.update';

    case DashboardView = 'dashboard.view';

    case ActivityLogView = 'activity-log.view';

    case BusinessApplicationsView = 'business-applications.view';
    case BusinessApplicationsUpdate = 'business-applications.update';
    case BusinessApplicationsDelete = 'business-applications.delete';

    case FraudView = 'fraud.view';
    case FraudUpdate = 'fraud.update';

    case IncompleteOrdersView = 'incomplete-orders.view';
    case IncompleteOrdersUpdate = 'incomplete-orders.update';

    case AccountingView = 'accounting.view';
    case AccountingCreate = 'accounting.create';
    case AccountingUpdate = 'accounting.update';
    case AccountingDelete = 'accounting.delete';

    /**
     * Seeing what the shop earned on a sale: the estimated gross profit on an
     * order and the margin columns of the reports. Without it the cost and
     * price stay visible but the profit is not worked out for the reader. The
     * accounting page is governed by `accounting.*` alone and ignores this.
     */
    case ProfitView = 'profit.view';

    /**
     * Every permission name, in declaration order.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $permission): string => $permission->value, self::cases());
    }

    /**
     * The resource this permission acts on, e.g. "orders" for "orders.refund".
     */
    public function group(): string
    {
        return explode('.', $this->value, 2)[0];
    }

    /**
     * The verb this permission grants, e.g. "refund" for "orders.refund".
     */
    public function action(): string
    {
        return explode('.', $this->value, 2)[1];
    }

    /**
     * The back office screen this permission belongs to.
     *
     * Every permission is owned by exactly one page, which is what lets the
     * role editor offer a "select all" for a screen.
     */
    public function page(): PermissionPage
    {
        return PermissionPage::from($this->group());
    }

    /**
     * The action's name as the role editor should display it.
     */
    public function label(): string
    {
        if ($this === self::ProfitView) {
            return 'See profit on orders and reports';
        }

        return match ($this->action()) {
            'view' => 'View',
            'create' => 'Create',
            'update' => 'Edit',
            'delete' => 'Delete',
            'adjust' => 'Adjust stock',
            'fulfil' => 'Fulfil',
            'cancel' => 'Cancel',
            'refund' => 'Refund',
            'moderate' => 'Moderate',
            'assign' => 'Assign to staff',
            'upload' => 'Upload',
            'import' => 'Import from spreadsheet',
            'export' => 'Export to spreadsheet',
            'receive' => 'Receive stock',
            default => ucfirst($this->action()),
        };
    }
}
