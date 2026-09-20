<?php

namespace App\Http\Controllers\Api\V1\Storefront;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\Catalog\CatalogArrayResource;
use App\Http\Resources\Api\V1\Catalog\ProductCardResource;
use App\Models\User;
use App\Services\Storefront\HomePageBuilder;
use Illuminate\Http\Request;

/**
 * The shop's front page, as the owner arranged it in the back office.
 *
 * One request returns every section in order - the slider, the category row,
 * whichever product rows were set up - so the frontend renders the page from a
 * single call. Sections with nothing in them are left out entirely rather than
 * sent as empty rows.
 *
 * The page is cached whole, but prices and stock are always current: a flash
 * sale that starts in the next minute shows in the next request.
 */
class HomeController extends Controller
{
    public function __construct(protected HomePageBuilder $home) {}

    public function __invoke(Request $request): CatalogArrayResource
    {
        $user = $request->user();
        $page = $this->home->build($user instanceof User ? $user : null);

        foreach ($page['sections'] as $index => $section) {
            if (isset($section['products'])) {
                $page['sections'][$index]['products'] = ProductCardResource::collection($section['products'])->resolve($request);
            }
        }

        return new CatalogArrayResource($page);
    }
}
