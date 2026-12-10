<?php

namespace App\Services\Admin;

use App\Models\FranchiseTransaction;
use App\Models\User;
use App\Notifications\TransactionActivity;
use Illuminate\Database\Eloquent\Builder;
use Spatie\Permission\Models\Permission;

class TransactionNotificationService
{
    public function notifyFiler(FranchiseTransaction $transaction, User $actor, string $title): void
    {
        $filer = $transaction->creator;
        if ($filer && $filer->id !== $actor->id && $filer->isActive() && $filer->can('view transactions')) {
            $filer->notifyNow($this->activity($transaction, $actor, $title));
        }
    }

    public function notifyReviewers(FranchiseTransaction $transaction, User $actor, string $title): void
    {
        $permissions = Permission::query()->where('guard_name', 'web')
            ->whereIn('name', ['view transactions', 'process transactions'])->get()->keyBy('name');

        $activity = $this->activity($transaction, $actor, $title);
        User::query()->where('status', 'active')->whereKeyNot($actor->id)
            ->when($transaction->created_by !== null, fn (Builder $users) => $users->whereKeyNot($transaction->created_by))
            ->where(function (Builder $users) use ($permissions): void {
                $users->whereHas('roles', fn (Builder $roles) => $roles->where('name', 'superadmin'));
                if ($permissions->count() === 2) {
                    $users->orWhere(fn (Builder $reviewers) => $reviewers
                        ->permission($permissions['view transactions'])
                        ->permission($permissions['process transactions']));
                }
            })
            ->eachById(fn (User $reviewer) => $reviewer->notifyNow($activity));
    }

    private function activity(FranchiseTransaction $transaction, User $actor, string $title): TransactionActivity
    {
        $label = $transaction->transaction_type_name.' · '.$transaction->franchise->franchise_number;

        return new TransactionActivity($transaction->id, $title, $label, $actor->name);
    }
}
