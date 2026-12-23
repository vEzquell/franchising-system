<?php

namespace App\Services\Admin;

use App\Models\Attachment;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AttachmentService
{
    public function store(HasMany $attachments, array $uploads, string $directory, array &$storedPaths, ?int $ownershipId = null): void
    {
        foreach ($uploads as $upload) {
            $attachments->create([
                ...$this->storeFile($upload['file'], $directory, $storedPaths),
                ...($ownershipId !== null ? ['franchise_ownership_id' => $ownershipId] : []),
                'document_name' => $upload['document_name'],
                'document_type' => $upload['document_type'] ?? 'PDF',
            ]);
        }
    }

    /** @param list<string> $storedPaths */
    public function storeGeneratedPdf(HasMany $attachments, string $name, string $type, string $pdf, array &$storedPaths): Attachment
    {
        $filename = Str::slug($name).'.pdf';
        $path = 'transaction-attachments/'.Str::uuid().'/'.$filename;
        $storedPaths[] = $path;

        if (! Storage::disk('local')->put($path, $pdf)) {
            throw new \RuntimeException('Unable to store generated PDF.');
        }

        return $attachments->create([
            'document_name' => $name,
            'document_type' => $type,
            'original_name' => $filename,
            'disk' => 'local',
            'path' => $path,
            'mime_type' => 'application/pdf',
            'size' => strlen($pdf),
        ]);
    }

    public function replace(Attachment $attachment, UploadedFile $file, string $directory, array &$storedPaths): void
    {
        $attachment->update([...$this->storeFile($file, $directory, $storedPaths), 'reuses_saved_file' => false]);
    }

    /** @return array{original_name: string, disk: string, path: string, mime_type: ?string, size: int|false} */
    public function storeFile(UploadedFile $file, string $directory, array &$storedPaths): array
    {
        $path = $file->store($directory, 'local');
        if (! $path) {
            throw new \RuntimeException('Unable to store attachment.');
        }
        $storedPaths[] = $path;

        return [
            'original_name' => mb_substr(basename($file->getClientOriginalName()), 0, 191),
            'disk' => 'local',
            'path' => $path,
            'mime_type' => $file->getMimeType(),
            'size' => $file->getSize(),
        ];
    }
}
