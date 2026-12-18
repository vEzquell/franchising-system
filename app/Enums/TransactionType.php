<?php

namespace App\Enums;

enum TransactionType: string
{
    case Application = 'application';
    case Renewal = 'renewal';
    case Substitution = 'substitution';
    case Amendment = 'amendment';
    case Sticker = 'sticker';

    public function label(): string
    {
        return $this->name;
    }

    public const array INPUT_RULES = ['bail', 'required', 'string', 'max:24', 'regex:/\A[a-z][a-z0-9_]*\z/'];

    public const array TRANSFER_FILING_TYPES = [
        'transfer',
        'renewal_transfer',
        'renewal_subst_transfer',
        'transfer_substitution',
        'transfer_amendment',
    ];

    public const array SUBSTITUTION_FILING_TYPES = [
        self::Substitution->value,
        'renewal_substitution',
        'renewal_subst_transfer',
        'renewal_subst_amendment',
        'transfer_substitution',
        'substitution_amendment',
    ];

    public const array RENEWAL_FILING_TYPES = [
        self::Renewal->value,
        'renewal_transfer',
        'renewal_amendment',
        'renewal_substitution',
        'renewal_subst_transfer',
        'renewal_subst_amendment',
    ];

    public const array AMENDMENT_FILING_TYPES = [
        self::Amendment->value,
        'renewal_amendment',
        'renewal_subst_amendment',
        'transfer_amendment',
        'substitution_amendment',
    ];

    public function workflow(): string
    {
        return $this === self::Sticker ? 'general' : $this->value;
    }

    /** @return list<array{value: string, label: string, workflow: string}> */
    public static function options(): array
    {
        $options = array_map(fn (self $type): array => [
            'value' => $type->value,
            'label' => $type->label(),
            'workflow' => $type->workflow(),
        ], self::cases());
        usort($options, fn (array $first, array $second): int => strcmp($first['label'], $second['label']));

        return $options;
    }

    public static function workflowFor(mixed $value): string
    {
        return is_string($value) ? (self::tryFrom($value)?->workflow() ?? 'general') : 'general';
    }
}
