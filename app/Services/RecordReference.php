<?php

namespace App\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RecordReference
{
    private const FOREIGN_KEYS = [
        'approved_by' => 'users',
        'created_by' => 'users',
        'endorsed_by' => 'users',
        'first_approved_by' => 'users',
        'franchise_amendment_id' => 'franchise_amendments',
        'franchise_id' => 'franchises',
        'franchise_owner_id' => 'franchise_owners',
        'franchise_ownership_id' => 'franchise_ownerships',
        'franchise_transaction_id' => 'franchise_transactions',
        'liner_id' => 'liners',
        'new_owner_id' => 'franchise_owners',
        'new_vehicle_id' => 'vehicles',
        'previous_owner_id' => 'franchise_owners',
        'previous_vehicle_id' => 'vehicles',
        'processed_by' => 'users',
        'second_approved_by' => 'users',
        'vehicle_id' => 'vehicles',
    ];

    /** @var array<string, string> */
    private array $references = [];

    public function encrypt(string $table, int|string $id): string
    {
        $payload = "record:{$table}:{$id}";

        return $this->references[$payload] ??= rtrim(strtr(Crypt::encryptString($payload), '+/', '-_'), '=');
    }

    public function decrypt(string $table, mixed $reference): ?int
    {
        if (! is_string($reference) || strlen($reference) > 512 || ! preg_match('/\A[A-Za-z0-9_-]+\z/', $reference)) {
            return null;
        }

        $encoded = strtr($reference, '-_', '+/');
        $ciphertext = base64_decode($encoded, true);
        if ($ciphertext === false || rtrim(base64_encode($ciphertext), '=') !== $encoded) {
            return null;
        }

        try {
            $payload = Crypt::decryptString($encoded);
        } catch (DecryptException) {
            return null;
        }

        $prefix = "record:{$table}:";
        if (! str_starts_with($payload, $prefix)) {
            return null;
        }

        $id = filter_var(substr($payload, strlen($prefix)), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $id === false ? null : $id;
    }

    public function validatedId(string $table, mixed $reference, string $field): ?int
    {
        if ($reference === null) {
            return null;
        }

        return $this->decrypt($table, $reference) ?? throw ValidationException::withMessages([
            $field => 'The selected reference is invalid. Refresh the page and try again.',
        ]);
    }

    /** @return array<string, mixed> */
    public function serialize(Model $model): array
    {
        $data = $model->toArray();
        $keys = ['id' => $model->getTable(), ...self::FOREIGN_KEYS];

        foreach ($keys as $field => $table) {
            if (isset($data[$field])) {
                $data[$field] = $this->encrypt($table, $data[$field]);
            }
        }

        foreach ($model->getRelations() as $name => $relation) {
            $field = $model::$snakeAttributes ? Str::snake($name) : $name;
            if (! isset($data[$field])) {
                continue;
            }

            $data[$field] = match (true) {
                $relation instanceof Model => $this->serialize($relation),
                $relation instanceof Collection => $relation->map($this->serialize(...))->all(),
                default => $data[$field],
            };
        }

        return $data;
    }
}
