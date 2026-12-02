<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\BusinessApplicationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\UpdateBusinessApplicationRequest;
use App\Http\Resources\Api\V1\Admin\BusinessApplicationResource;
use App\Models\BusinessApplication;
use App\Models\BusinessApplicationDocument;
use App\Services\Business\BusinessApplicationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * B2B quotation requests (and applications from the old wholesale form), for
 * staff to follow up.
 *
 * Reading needs `business-applications.view`, changing the status or note
 * `business-applications.update`, deleting `business-applications.delete`.
 */
class BusinessApplicationController extends Controller
{
    public function __construct(protected BusinessApplicationService $applications) {}

    /**
     * Requests, newest first. `status` filters; `q` searches the company, the
     * contact's name, the mobile number, the email address and the trade
     * licence number of older applications.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = BusinessApplication::query()
            ->withCount(['documents', 'products'])
            ->with(['district:id,name', 'brand:id,name', 'reviewer:id,name']);

        $status = BusinessApplicationStatus::tryFrom($request->string('status')->toString());

        if ($status !== null) {
            $query->where('status', $status);
        }

        if ($request->filled('q')) {
            $term = '%'.addcslashes($request->string('q')->toString(), '%_\\').'%';

            $query->where(static fn (Builder $query) => $query
                ->where('business_name', 'like', $term)
                ->orWhere('contact_name', 'like', $term)
                ->orWhere('phone', 'like', $term)
                ->orWhere('email', 'like', $term)
                ->orWhere('trade_license_number', 'like', $term));
        }

        $applications = $query->orderByDesc('id')->paginate($this->perPage($request));

        return BusinessApplicationResource::collection($applications)->additional(['meta' => [
            'new' => BusinessApplication::query()->where('status', BusinessApplicationStatus::New)->count(),
        ]]);
    }

    /**
     * One application, with its documents.
     */
    public function show(BusinessApplication $application): BusinessApplicationResource
    {
        return new BusinessApplicationResource($this->loaded($application));
    }

    /**
     * Open one of its documents. Shown in the browser rather than downloaded;
     * every opening is in the activity log.
     */
    public function document(Request $request, BusinessApplication $application, BusinessApplicationDocument $document): StreamedResponse
    {
        if ($document->business_application_id !== $application->id || ! $this->applications->disk()->exists($document->path)) {
            throw new NotFoundHttpException;
        }

        $this->applications->recordViewed($document, $this->authenticatedUser($request));

        return $this->applications->disk()->response(
            $document->path,
            $document->original_name,
            ['Content-Type' => $document->mime_type],
            'inline',
        );
    }

    /**
     * Change the status, the internal note, or both.
     */
    public function update(UpdateBusinessApplicationRequest $request, BusinessApplication $application): BusinessApplicationResource
    {
        $this->applications->update(
            $application,
            $this->authenticatedUser($request),
            BusinessApplicationStatus::tryFrom($request->string('status')->toString()),
            $request->filled('admin_note') ? $request->string('admin_note')->toString() : null,
            $request->has('admin_note'),
        );

        return new BusinessApplicationResource($this->loaded($application));
    }

    /**
     * Delete the application. Its documents are erased for good.
     */
    public function destroy(Request $request, BusinessApplication $application): JsonResponse
    {
        $this->applications->delete($application, $this->authenticatedUser($request));

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    protected function loaded(BusinessApplication $application): BusinessApplication
    {
        return $application->refresh()->load(['documents', 'products.product:id,slug,deleted_at', 'district:id,name', 'brand:id,name', 'reviewer:id,name']);
    }
}
