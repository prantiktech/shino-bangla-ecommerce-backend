<?php

namespace App\Enums;

/**
 * Where a banner is meant to go: the big rotating panel at the top of the home
 * page, or one of the smaller offer strips below it.
 */
enum BannerType: string
{
    case Slider = 'slider';
    case Offer = 'offer';
}
