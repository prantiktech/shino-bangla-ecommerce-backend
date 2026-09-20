<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\StoreFaqRequest;
use App\Http\Requests\Api\V1\Admin\UpdateFaqRequest;
use App\Http\Resources\Api\V1\Admin\FaqResource;
use App\Models\Faq;
use App\Services\Content\HtmlSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Questions customers keep asking, and the shop's answers.
 *
 * Answers are HTML and sanitised on the way in, like pages. `group` puts a
 * question under a heading - Delivery, Payment, Returns.
 */
class FaqController extends Controller
{
    public function __construct(protected HtmlSanitizer $sanitizer) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $faqs = Faq::query()
            ->when($request->filled('group'), static fn ($query) => $query->where('group', $request->string('group')->toString()))
            ->orderBy('group')
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        return FaqResource::collection($faqs);
    }

    public function store(StoreFaqRequest $request): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();

        $faq = Faq::query()->create($this->attributes($data));

        return FaqResource::make($faq)->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(UpdateFaqRequest $request, Faq $faq): FaqResource
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();

        $faq->update($this->attributes($data));

        return new FaqResource($faq->refresh());
    }

    public function destroy(Faq $faq): JsonResponse
    {
        $faq->delete();

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function attributes(array $data): array
    {
        $attributes = array_intersect_key($data, array_flip(['question', 'group', 'is_active', 'position']));

        if (array_key_exists('answer', $data)) {
            $attributes['answer'] = (string) $this->sanitizer->clean(is_string($data['answer']) ? $data['answer'] : null);
        }

        return $attributes;
    }
}
