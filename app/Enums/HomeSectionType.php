<?php

namespace App\Enums;

/**
 * The kinds of row the owner can put on the home page.
 *
 * Three sorts, which differ in where their contents come from:
 *
 *  - **picked**: the owner names exactly what goes in it, in order
 *    (`home_section_items`) - a custom row of products, a set of categories or
 *    brands, chosen banners, chosen reviews.
 *  - **automatic**: worked out from the catalogue each time - best sellers,
 *    new arrivals, whatever flash sale is running.
 *  - **category**: one chosen category, with the products picked from it by a
 *    rule (`settings.mode`), subcategories included.
 *
 * Adding a type here is all it takes for the back office to offer it, since
 * the section editor is built from these cases.
 */
enum HomeSectionType: string
{
    case Slider = 'slider';
    case Categories = 'categories';
    case Brands = 'brands';
    case Featured = 'featured';
    case Trending = 'trending';
    case NewArrivals = 'new_arrivals';
    case Popular = 'popular';
    case BestSellers = 'best_sellers';
    case FlashSale = 'flash_sale';
    case OfferBanners = 'offer_banners';
    case FeaturedReviews = 'featured_reviews';
    case Newsletter = 'newsletter';
    case Custom = 'custom';
    case Category = 'category';

    /**
     * Whether the owner names this section's contents item by item.
     */
    public function isPicked(): bool
    {
        return in_array($this, [self::Categories, self::Brands, self::Custom], true);
    }

    /**
     * What kind of thing this section's picked items are, or null when it
     * picks nothing.
     *
     * @return class-string<\Illuminate\Database\Eloquent\Model>|null
     */
    public function itemClass(): ?string
    {
        return match ($this) {
            self::Categories => \App\Models\Category::class,
            self::Brands => \App\Models\Brand::class,
            self::Custom => \App\Models\Product::class,
            default => null,
        };
    }

    /**
     * Whether this section is built from one chosen category.
     */
    public function needsCategory(): bool
    {
        return $this === self::Category;
    }

    /**
     * Whether the section shows products at all, and so needs prices and
     * stock overlaid on the cached page.
     */
    public function showsProducts(): bool
    {
        return in_array($this, [
            self::Featured,
            self::Trending,
            self::NewArrivals,
            self::Popular,
            self::BestSellers,
            self::FlashSale,
            self::Custom,
            self::Category,
        ], true);
    }

    /**
     * The product flag an automatic section draws on, where it is one.
     */
    public function productFlag(): ?string
    {
        return match ($this) {
            self::Featured => 'is_featured',
            self::Trending => 'is_trending',
            self::NewArrivals => 'is_new_arrival',
            self::BestSellers => 'is_best_seller',
            default => null,
        };
    }

    /**
     * How the section's title reads if the owner does not write one.
     */
    public function defaultTitle(): string
    {
        return match ($this) {
            self::Slider => '',
            self::Categories => 'Shop by category',
            self::Brands => 'Brands',
            self::Featured => 'Featured products',
            self::Trending => 'Trending now',
            self::NewArrivals => 'New arrivals',
            self::Popular => 'Popular products',
            self::BestSellers => 'Best sellers',
            self::FlashSale => 'Flash sale',
            self::OfferBanners => '',
            self::FeaturedReviews => 'What our customers say',
            self::Newsletter => 'Stay in touch',
            self::Custom => 'Picked for you',
            self::Category => 'From this category',
        };
    }
}
