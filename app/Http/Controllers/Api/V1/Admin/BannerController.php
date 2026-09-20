<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\BannerType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreBannerRequest;
use App\Http\Requests\Api\V1\Admin\UpdateBannerRequest;
use App\Http\Resources\Api\V1\Admin\BannerResource;
use App\Models\Banner;
use App\Services\Media\MediaAttacher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * The pictures on the home page. Requires `storefront.view` to read and
 * `storefront.update` to change.
 *
 * A banner can be scheduled with `starts_at` and `ends_at`, so a sale banner
 * appears and disappears on its own. Upload the image first through
 * `POST /admin/media` and send its id as `image_id`.
 */
class BannerController extends Controller
{
    public function __construct(protected MediaAttacher $media) {}

    /**
     * Every banner, including scheduled and expired ones. `type` filters to
     * `slider` or `offer`.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $type = BannerType::tryFrom($request->string('type')->toString());

        $banners = Banner::query()
            ->when($type !== null, static fn ($query) => $query->where('type', $type))
            ->with(['image', 'mobileImage'])
            ->orderBy('type')
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        return BannerResource::collection($banners);
    }

    public function store(StoreBannerRequest $request): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();

        $banner = DB::transaction(function () use ($data): Banner {
            $banner = Banner::query()->create($this->attributes($data));
            $this->attachImages($banner, $data);

            return $banner;
        });

        return BannerResource::make($banner->load(['image', 'mobileImage']))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(UpdateBannerRequest $request, Banner $banner): BannerResource
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();

        DB::transaction(function () use ($banner, $data): void {
            $banner->update($this->attributes($data));
            $this->attachImages($banner, $data);
        });

        return new BannerResource($banner->refresh()->load(['image', 'mobileImage']));
    }

    public function destroy(Banner $banner): JsonResponse
    {
        $banner->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function attributes(array $data): array
    {
        return array_intersect_key($data, array_flip([
            'type', 'title', 'subtitle', 'button_label', 'link_url', 'is_active', 'position', 'starts_at', 'ends_at',
        ]));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function attachImages(Banner $banner, array $data): void
    {
        if (array_key_exists('image_id', $data)) {
            $this->media->sync($banner, 'banner', array_filter([(int) $data['image_id']]), 'image_id');
        }

        if (array_key_exists('mobile_image_id', $data)) {
            $this->media->sync($banner, 'banner_mobile', array_filter([(int) $data['mobile_image_id']]), 'mobile_image_id');
        }
    }
}
