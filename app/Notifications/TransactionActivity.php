<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

class TransactionActivity extends Notification
{
    public const string TYPE = 'transaction-activity';

    public function __construct(
        private readonly int $transactionId,
        private readonly string $title,
        private readonly string $transactionLabel,
        private readonly string $actor,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function databaseType(object $notifiable): string
    {
        return self::TYPE;
    }

    /** @return array{transaction_id: int, title: string, transaction_label: string, actor: string} */
    public function toDatabase(object $notifiable): array
    {
        return [
            'transaction_id' => $this->transactionId,
            'title' => $this->title,
            'transaction_label' => $this->transactionLabel,
            'actor' => $this->actor,
        ];
    }
}
