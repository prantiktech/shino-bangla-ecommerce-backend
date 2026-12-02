<?php

namespace App\Enums;

/**
 * A screen in the back office, and the unit the role editor is organised around.
 *
 * The super administrator builds roles by walking a list of pages and ticking
 * the actions each role may perform on them. Grouping lives here rather than in
 * the frontend so that adding a permission puts it on the right screen without
 * a corresponding frontend release.
 *
 * The case values match the prefix of the dotted permission names they own, so
 * {@see PermissionName::page()} can resolve one from the other.
 */
enum PermissionPage: string
{
    case Products = 'products';
    case Categories = 'categories';
    case Brands = 'brands';
    case Inventory = 'inventory';
    case Shipping = 'shipping';
    case Orders = 'orders';
    case Couriers = 'couriers';
    case Customers = 'customers';
    case Discounts = 'discounts';
    case Reviews = 'reviews';
    case Reports = 'reports';
    case Settings = 'settings';
    case Staff = 'staff';
    case Roles = 'roles';
    case Media = 'media';

    /* Appended, never reordered: the role editor lists pages in this order. */
    case Storefront = 'storefront';
    case Content = 'content';
    case Marketing = 'marketing';
    case Dashboard = 'dashboard';
    case ActivityLog = 'activity-log';
    case BusinessApplications = 'business-applications';
    case Fraud = 'fraud';
    case IncompleteOrders = 'incomplete-orders';
    case Accounting = 'accounting';
    case Profit = 'profit';

    /**
     * The page's name as the back office should display it.
     */
    public function label(): string
    {
        return match ($this) {
            self::Products => 'Products',
            self::Categories => 'Categories',
            self::Brands => 'Brands',
            self::Inventory => 'Inventory',
            self::Shipping => 'Shipping',
            self::Orders => 'Orders',
            self::Couriers => 'Couriers',
            self::Customers => 'Customers',
            self::Discounts => 'Discounts',
            self::Reviews => 'Reviews',
            self::Reports => 'Reports',
            self::Settings => 'Settings',
            self::Staff => 'Staff',
            self::Roles => 'Roles & permissions',
            self::Media => 'Media library',
            self::Storefront => 'Home page & banners',
            self::Content => 'Pages & FAQs',
            self::Marketing => 'Newsletter',
            self::Dashboard => 'Dashboard',
            self::ActivityLog => 'Activity log',
            self::BusinessApplications => 'Business applications',
            self::Fraud => 'Fraud protection',
            self::IncompleteOrders => 'Incomplete orders',
            self::Accounting => 'Accounting',
            self::Profit => 'Profit',
        };
    }

    /**
     * The permissions this page owns, in declaration order.
     *
     * @return list<PermissionName>
     */
    public function permissions(): array
    {
        return array_values(array_filter(
            PermissionName::cases(),
            fn (PermissionName $permission): bool => $permission->page() === $this,
        ));
    }
}
