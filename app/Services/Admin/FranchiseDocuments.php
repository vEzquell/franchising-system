<?php

namespace App\Services\Admin;

use App\Enums\TransactionType;
use App\Models\Attachment;
use App\Models\Franchise;
use App\Models\FranchiseTransaction;
use App\Models\User;
use App\Services\RecordReference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class FranchiseDocuments
{
    private const array STANDARD = [
        'provisional_authority' => 'Provisional Authority',
        'original_franchise_certificate' => 'Original Franchise Certificate',
        'lto_or_cr' => 'LTO OR/CR',
        'cedula' => 'Cedula',
        'brgy_certificate' => 'Barangay Certificate',
        'toda_certificate' => 'TODA Certificate',
        'police_clearance' => 'Police Clearance',
        'medical_certificate' => 'Medical Certificate',
        'drivers_license' => "Driver's License",
        'government_id' => 'Government ID',
        'insurance_policy' => 'Insurance Policy',
        'sketch_map_of_garage' => 'Sketch Map of Garage',
        'picture_of_garage' => 'Picture of Garage',
    ];

    private const array EXTRA = [
        'inspection_form' => 'Inspection Form',
        'affidavit_of_undertaking' => 'Affidavit of Undertaking',
        'valid_government_id_previous_owner' => 'Valid Government ID of Previous Owner',
        'deed_of_conveyance' => 'Deed of Conveyance',
        '4_sides_photo_of_vehicle' => '4 Sides Photo of Vehicle',
    ];

    private const array VEHICLE_DOCUMENTS = ['lto_or_cr', 'insurance_policy', 'inspection_form', '4_sides_photo_of_vehicle'];

    /** @return list<array{key: string, label: string}> */
    public function requirements(?string $type): array
    {
        $keys = $type === null ? array_keys(self::STANDARD + self::EXTRA) : [];
        if (in_array($type, TransactionType::RENEWAL_FILING_TYPES, true)) {
            $keys = [...array_keys(self::STANDARD), '4_sides_photo_of_vehicle'];
        }
        if ($type === TransactionType::Sticker->value) {
            $keys = ['inspection_form', 'original_franchise_certificate', 'lto_or_cr', 'cedula', 'toda_certificate', 'drivers_license', 'government_id'];
        }
        if (in_array($type, TransactionType::TRANSFER_FILING_TYPES, true)) {
            array_push($keys, 'provisional_authority','original_franchise_certificate', 'affidavit_of_undertaking', 'lto_or_cr','government_id', 'valid_government_id_previous_owner', 'deed_of_conveyance');
        }
        if (in_array($type, TransactionType::SUBSTITUTION_FILING_TYPES, true)) {
            array_push($keys, 'provisional_authority','original_franchise_certificate', 'affidavit_of_undertaking', 'lto_or_cr', 'deed_of_conveyance', 'insurance_policy', '4_sides_photo_of_vehicle');
        }

        $labels = self::STANDARD + self::EXTRA;

        return array_map(static fn (string $key): array => ['key' => $key, 'label' => $labels[$key]], array_values(array_unique($keys)));
    }

    public function key(Attachment $attachment): ?string
    {
        if ($attachment->library_document_key !== null) {
            return $attachment->library_document_key;
        }

        $name = $attachment->document_name;

        return filled($name) ? $this->keyForName($name)
            : ($this->keyForName($attachment->document_type) ?? $this->keyForName($attachment->original_name));
    }

    /** @return Collection<string, Attachment> */
    public function saved(Franchise $franchise, User $user, ?string $type = null): Collection
    {
        if (! $user->can('view franchise')) {
            return collect();
        }

        $requiredKeys = array_column($this->requirements($type), 'key');
        $vehicleSince = array_intersect($requiredKeys, self::VEHICLE_DOCUMENTS) === []
            ? null : $franchise->vehicleAssignments()->current()->max('started_at');
        $saved = Attachment::query()->where('library_franchise_id', $franchise->id)
            ->whereIn('library_document_key', $requiredKeys)->get()
            ->filter(fn (Attachment $attachment): bool => ($vehicleSince === null
                || ! in_array($attachment->library_document_key, self::VEHICLE_DOCUMENTS, true)
                || $attachment->updated_at?->toDateString() >= $vehicleSince)
                && Storage::disk($attachment->disk)->exists($attachment->path))
            ->keyBy('library_document_key');

        $keys = array_column($this->requirements(null), 'key');
        if ($type !== null) {
            $keys = array_intersect($keys, $requiredKeys);
            if (in_array($type, TransactionType::TRANSFER_FILING_TYPES, true)) {
                $keys = array_intersect($keys, ['provisional_authority', 'original_franchise_certificate', ...self::VEHICLE_DOCUMENTS]);
            }
            if (in_array($type, TransactionType::SUBSTITUTION_FILING_TYPES, true)) {
                $keys = array_diff($keys, self::VEHICLE_DOCUMENTS);
            }
        }

        if ($keys === []) {
            return $saved;
        }

        $ownershipIds = $franchise->ownerships()->current()->onTimeline()->select('id');
        $approvedTransactions = $franchise->transactions()->whereIn('status', FranchiseTransaction::COMPLETED_STATUSES)->select('id');
        $activeFilings = $franchise->transactions()
            ->whereNotIn('status', [...FranchiseTransaction::COMPLETED_STATUSES, 'rejected', 'cancelled'])->select('id');
        $generatedTypes = [Attachment::GENERATED_PA, Attachment::GENERATED_CERTIFICATE];
        $attachments = Attachment::query()
            ->where('reuses_saved_file', false)
            ->whereIn('mime_type', ['application/pdf', 'image/jpeg', 'image/png'])
            ->where(function (Builder $query) use ($approvedTransactions, $activeFilings, $generatedTypes, $ownershipIds, $user): void {
                $query->where(fn (Builder $filed): Builder => $filed
                    ->where(fn (Builder $filings): Builder => $filings->whereIn('franchise_transaction_id', $approvedTransactions)
                        ->orWhere(fn (Builder $active): Builder => $active->whereIn('franchise_transaction_id', $activeFilings)
                            ->whereNotIn('document_type', $generatedTypes)))
                    ->where(fn (Builder $ownership): Builder => $ownership->whereNull('franchise_ownership_id')
                        ->orWhereIn('franchise_ownership_id', $ownershipIds)));
                if ($user->can('view ownerships')) {
                    $query->orWhere(fn (Builder $owned): Builder => $owned->whereNull('franchise_transaction_id')
                        ->whereIn('franchise_ownership_id', $ownershipIds));
                }
            })->latest()->orderByDesc('id')->get();

        foreach ($attachments as $attachment) {
            $key = $this->key($attachment);
            if ($vehicleSince !== null && in_array($key, self::VEHICLE_DOCUMENTS, true)
                && $attachment->created_at?->toDateString() < $vehicleSince) {
                continue;
            }
            if (! in_array($key, $keys, true)) {
                continue;
            }

            $current = $saved->get($key);
            $isFiledScan = $attachment->franchise_transaction_id !== null
                && ! in_array($attachment->document_type, $generatedTypes, true);
            if ($current !== null && (! $isFiledScan
                || [$attachment->updated_at, $attachment->id] <= [$current->updated_at, $current->id])) {
                continue;
            }

            if (Storage::disk($attachment->disk)->exists($attachment->path)) {
                $saved->put($key, $attachment);
            }
        }

        return $saved;
    }

    public function saveScan(Franchise $franchise, string $type, string $key, UploadedFile $file, AttachmentService $attachments): Attachment
    {
        $requirement = collect($this->requirements($type))->firstWhere('key', $key);
        if ($requirement === null) {
            throw ValidationException::withMessages(['document_key' => 'Choose a required document for this transaction type.']);
        }

        $storedPaths = [];
        try {
            [$attachment, $previousFile] = DB::transaction(function () use ($franchise, $key, $file, $requirement, $attachments, &$storedPaths): array {
                Franchise::query()->lockForUpdate()->findOrFail($franchise->id);
                $attachment = Attachment::firstOrNew(['library_franchise_id' => $franchise->id, 'library_document_key' => $key]);
                $previousFile = $attachment->exists ? $attachment->only(['disk', 'path']) : null;
                $attachment->fill([
                    ...$attachments->storeFile($file, 'franchise-documents/'.$franchise->id, $storedPaths),
                    'document_name' => $requirement['label'],
                    'document_type' => 'PDF',
                ])->save();

                return [$attachment, $previousFile];
            });
        } catch (\Throwable $exception) {
            if ($storedPaths !== []) {
                Storage::disk('local')->delete($storedPaths);
            }

            throw $exception;
        }

        if ($previousFile !== null && ! Attachment::query()->where($previousFile)->exists()) {
            try {
                Storage::disk($previousFile['disk'])->delete($previousFile['path']);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        return $attachment;
    }

    /** @param list<string> $references @param list<array{document_name: string}> $uploads */
    public function reuse(FranchiseTransaction $transaction, Franchise $franchise, User $user, array $references, array $uploads, string $field): void
    {
        $lookup = app(RecordReference::class);
        $ids = array_map(fn (string $reference): int => $lookup->validatedId('attachments', $reference, $field), $references);
        $labels = self::STANDARD + self::EXTRA;
        $saved = $this->saved($franchise, $user, $transaction->transaction_type);
        $uploadKeys = array_map(fn (array $upload): ?string => $this->keyForName($upload['document_name']), $uploads);
        $sources = Attachment::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        foreach (array_unique($ids) as $id) {
            $source = $sources->get($id);
            $key = $source ? $this->key($source) : null;
            if ($key === null || $saved->get($key)?->id !== $id || in_array($key, $uploadKeys, true)) {
                throw ValidationException::withMessages([$field => 'A saved scan is no longer available for this requirement, or already has a new scan. Refresh the documents and try again.']);
            }

            $transaction->attachments()->create([
                ...$source->only(['document_type', 'original_name', 'disk', 'path', 'mime_type', 'size']),
                'document_name' => $labels[$key],
                'reuses_saved_file' => true,
            ]);
        }
    }

    private function keyForName(string $name): ?string
    {
        $name = preg_replace('/\.(pdf|jpe?g|png)$/i', '', trim($name));
        $key = preg_replace('/[^a-z0-9]/', '', strtolower($name));

        return match ($key) {
            'inspectionform', 'vehicleinspectionform' => 'inspection_form',
            'provisionalauthority', 'probationalauthority', 'probationaryauthority' => 'provisional_authority',
            'originalfranchise', 'franchisecertificate', 'originalfranchisecertificate' => 'original_franchise_certificate',
            'ltoorcr', 'ltoorcrauthorization', 'orcr' => 'lto_or_cr',
            'cedula', 'communitytaxcertificate' => 'cedula',
            'brgycertificate', 'barangaycertificate', 'baranggaycertificate' => 'brgy_certificate',
            'todacertificate' => 'toda_certificate',
            'policeclearance' => 'police_clearance',
            'medicalcertificate' => 'medical_certificate',
            'driverlicense', 'driverslicense' => 'drivers_license',
            'governmentid', 'validgovernmentid' => 'government_id',
            'insurancepolicy' => 'insurance_policy',
            'sketchmap', 'sketchmapofgarage' => 'sketch_map_of_garage',
            'pictureofgarage', 'garagepicture' => 'picture_of_garage',
            'affidavitofundertaking' => 'affidavit_of_undertaking',
            'validgovernmentidpreviousowner', 'validgovernmentidofpreviousowner' => 'valid_government_id_previous_owner',
            'deedofconveyance' => 'deed_of_conveyance',
            '4sidesphotoofvehicle' => '4_sides_photo_of_vehicle',
            default => null,
        };
    }
}
