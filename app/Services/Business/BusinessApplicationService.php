<?php

namespace App\Services\Business;

use App\Enums\ActivityLogName;
use App\Enums\BusinessApplicationStatus;
use App\Enums\BusinessDocumentType;
use App\Enums\PermissionName;
use App\Enums\RoleName;
use App\Exceptions\BusinessApplicationExistsException;
use App\Models\BusinessApplication;
use App\Models\BusinessApplicationDocument;
use App\Models\BusinessApplicationProduct;
use App\Models\Product;
use App\Models\User;
use App\Notifications\NewBusinessApplicationAlert;
use App\Services\Audit\AuditLogger;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Business applications: taking them in from the public form, and what staff
 * do with them afterwards.
 *
 * The documents are a trade licence and a national ID card - the kind of file
 * that must never sit behind a guessable public link. They go to the private
 * disk under random names, are served only through a permission-checked
 * back-office endpoint, and are erased outright when the application is
 * deleted.
 */
class BusinessApplicationService
{
    protected const string DIRECTORY = 'business-applications';

    public function __construct(protected AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $details  the validated form fields, phone numbers normalised
     * @param  array<string, list<UploadedFile>>  $files  document type => files
     * @param  list<int>  $productIds  products picked from the shop, already checked as visible
     *
     * @throws BusinessApplicationExistsException
     */
    public function submit(array $details, array $files, ?User $user, ?string $ipHash, array $productIds = []): BusinessApplication
    {
        if ($this->hasOpenApplication((string) $details['phone'])) {
            throw new BusinessApplicationExistsException;
        }

        $written = [];

        try {
            $application = DB::transaction(function () use ($details, $files, $user, $ipHash, $productIds, &$written): BusinessApplication {
                $application = new BusinessApplication;
                $application->forceFill($details + [
                    'user_id' => $user?->id,
                    'ip_hash' => $ipHash,
                ])->save();

                $this->attachProducts($application, $productIds);

                foreach ($files as $type => $uploads) {
                    foreach ($uploads as $file) {
                        $written[] = $this->store($application, BusinessDocumentType::from($type), $file);
                    }
                }

                return $application;
            });
        } catch (Throwable $exception) {
            // The rows are rolled back; the files must go with them.
            foreach ($written as $path) {
                $this->disk()->delete($path);
            }

            throw $exception;
        }

        Notification::send($this->staff(), new NewBusinessApplicationAlert($application));

        return $application;
    }

    /**
     * Record where staff have got to: the status, an internal note, or both.
     */
    public function update(BusinessApplication $application, User $actor, ?BusinessApplicationStatus $status, ?string $note, bool $noteGiven): BusinessApplication
    {
        $before = ['status' => $application->status->value, 'admin_note' => $application->admin_note];

        if ($status !== null) {
            $application->status = $status;
        }

        if ($noteGiven) {
            $application->admin_note = $note;
        }

        if (! $application->isDirty()) {
            return $application;
        }

        $application->forceFill(['reviewed_by' => $actor->id, 'reviewed_at' => now()])->save();

        $changes = $this->audit->diff($before, ['status' => $application->status->value, 'admin_note' => $application->admin_note]);

        $this->audit->record(
            ActivityLogName::Admin,
            'business_application_updated',
            "Business application #{$application->id} ({$application->business_name})",
            subject: $application,
            changes: $changes,
            causer: $actor,
        );

        return $application;
    }

    /**
     * Delete an application. The record is soft-deleted like everything else;
     * its documents are erased for good.
     */
    public function delete(BusinessApplication $application, User $actor): void
    {
        DB::transaction(function () use ($application, $actor): void {
            $paths = $application->documents()->pluck('path')->all();

            $application->documents()->delete();
            $application->delete();

            $this->audit->record(
                ActivityLogName::Admin,
                'business_application_deleted',
                "Deleted business application #{$application->id} ({$application->business_name}) and its documents",
                subject: $application,
                properties: ['documents_erased' => count($paths)],
                causer: $actor,
            );

            DB::afterCommit(fn () => $this->disk()->delete($paths));
        });
    }

    /**
     * Note in the activity log that somebody opened an identity document.
     */
    public function recordViewed(BusinessApplicationDocument $document, User $actor): void
    {
        $this->audit->record(
            ActivityLogName::Admin,
            'business_document_viewed',
            "Opened the {$document->type->label()} of business application #{$document->business_application_id}",
            subject: $document->application,
            properties: ['document_id' => $document->id, 'type' => $document->type->value],
            causer: $actor,
        );
    }

    public function disk(): Filesystem
    {
        return Storage::disk('local');
    }

    protected function hasOpenApplication(string $phone): bool
    {
        return BusinessApplication::query()
            ->where('phone', $phone)
            ->whereIn('status', array_map(
                static fn (BusinessApplicationStatus $status): string => $status->value,
                array_filter(BusinessApplicationStatus::cases(), static fn (BusinessApplicationStatus $status): bool => $status->isOpen()),
            ))
            ->exists();
    }

    /**
     * Record the picked products with their names as they are now.
     *
     * @param  list<int>  $productIds
     */
    protected function attachProducts(BusinessApplication $application, array $productIds): void
    {
        if ($productIds === []) {
            return;
        }

        $names = Product::query()->whereIn('id', $productIds)->pluck('name', 'id');

        foreach (array_values(array_unique($productIds)) as $position => $id) {
            $row = new BusinessApplicationProduct;
            $row->forceFill([
                'business_application_id' => $application->id,
                'product_id' => $id,
                'product_name' => (string) ($names[$id] ?? ''),
                'position' => $position,
            ])->save();
        }
    }

    /**
     * Write one file under a random name, keeping its format: a PDF stays a
     * PDF. Returns where it went.
     */
    protected function store(BusinessApplication $application, BusinessDocumentType $type, UploadedFile $file): string
    {
        $extension = strtolower($file->guessExtension() ?? $file->getClientOriginalExtension());
        $name = $type->value.'-'.Str::lower((string) Str::ulid()).'.'.$extension;

        $path = $this->disk()->putFileAs(self::DIRECTORY.'/'.$application->id, $file, $name);

        if (! is_string($path)) {
            throw new RuntimeException('The document could not be saved.');
        }

        $document = new BusinessApplicationDocument;
        $document->forceFill([
            'business_application_id' => $application->id,
            'type' => $type,
            'path' => $path,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'mime_type' => (string) $file->getMimeType(),
            'size_bytes' => (int) $file->getSize(),
        ])->save();

        return $path;
    }

    /**
     * Who hears about a new application: staff who can see them, and the
     * owner, with an address that has been confirmed.
     *
     * @return Collection<int, User>
     */
    protected function staff(): Collection
    {
        return User::permission(PermissionName::BusinessApplicationsView->value)->get()
            ->merge(User::role(RoleName::SuperAdmin->value)->get())
            ->unique('id')
            ->filter(static fn (User $user): bool => $user->is_active && $user->email !== null && $user->email_verified_at !== null)
            ->values();
    }
}
