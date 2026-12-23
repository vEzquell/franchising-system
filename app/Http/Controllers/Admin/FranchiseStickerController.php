<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Franchise;
use App\Services\RecordReference;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use stdClass;

class FranchiseStickerController extends Controller
{
    public function index(Request $request, RecordReference $references): Response
    {
        $currentYear = now('Asia/Manila')->year;
        $filters = $request->validate([
            'year' => ['sometimes', 'integer', 'min:1900', "max:{$currentYear}"],
            'search' => ['nullable', 'string', 'max:50'],
            'status' => ['nullable', 'in:pending_release,released,needs_replacement'],
        ]);
        $year = (int) ($filters['year'] ?? $currentYear);
        $search = $filters['search'] ?? '';
        $status = $filters['status'] ?? '';

        $latestStickerIds = DB::table('franchise_stickers')
            ->where('year', $year)
            ->selectRaw('franchise_id, MAX(id) as sticker_id')
            ->groupBy('franchise_id');

        $franchises = DB::table('franchises')
            ->leftJoinSub($latestStickerIds, 'latest', 'latest.franchise_id', '=', 'franchises.id')
            ->leftJoin('franchise_stickers as sticker', 'sticker.id', '=', 'latest.sticker_id')
            ->select('franchises.id', 'franchises.franchise_number', 'sticker.id as sticker_id')
            ->selectRaw("CASE
                WHEN sticker.status = 'released' THEN 'released'
                WHEN sticker.status = 'voided' OR sticker.replaces_sticker_id IS NOT NULL THEN 'needs_replacement'
                ELSE 'pending_release'
            END as sticker_status")
            ->addSelect('sticker.status as record_status')
            ->when($search !== '', fn (Builder $query): Builder => $query->whereLike('franchises.franchise_number', "%{$search}%"));

        $franchises = DB::query()->fromSub($franchises, 'annual_stickers')
            ->when($status !== '', fn (Builder $query): Builder => $query->where('sticker_status', $status))
            ->orderBy('franchise_number')
            ->paginate(10)
            ->withQueryString();

        $canFileStickers = $year === $currentYear && $request->user()->can('view transactions');
        $franchises->through(function (stdClass $franchise) use ($canFileStickers, $references): stdClass {
            $franchise->sticker_number = Franchise::stickerNumberFrom($franchise->franchise_number);

            $franchise->filing_url = $canFileStickers && $franchise->sticker_status !== 'released'
                ? route('transactions.stickers', [
                    'create' => 1,
                    'franchise' => $references->encrypt('franchises', $franchise->id),
                ])
                : null;

            return $franchise;
        });

        return Inertia::render('Admin/Stickers/Index', [
            'franchises' => $franchises,
            'filters' => ['year' => $year, 'search' => $search, 'status' => $status],
            'currentYear' => $currentYear,
            'canFileStickers' => $canFileStickers,
            'canProcessStickers' => $year === $currentYear && $request->user()->can('process transactions'),
        ]);
    }

    public function replace(Request $request, Franchise $franchise): RedirectResponse
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'in:'.now('Asia/Manila')->year],
            'sticker_id' => ['required', 'integer', 'min:1'],
            'replacement_reason' => ['required', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($franchise, $data): void {
            $franchise = Franchise::query()->lockForUpdate()->findOrFail($franchise->id);
            $sticker = DB::table('franchise_stickers')
                ->where('franchise_id', $franchise->id)->where('year', $data['year'])
                ->latest('id')->lockForUpdate()->first(['id', 'status']);

            if ($sticker === null || (int) $sticker->id !== (int) $data['sticker_id'] || ! in_array($sticker->status, ['released', 'voided'], true)) {
                throw ValidationException::withMessages(['sticker_id' => 'This sticker changed or already has a replacement pending. Refresh the page and try again.']);
            }

            $requestedAt = now();
            DB::table('franchise_stickers')->where('id', $sticker->id)->update([
                'status' => 'voided',
                'updated_at' => $requestedAt,
            ]);
            DB::table('franchise_stickers')->insert([
                'franchise_id' => $franchise->id,
                'year' => $data['year'],
                'sticker_number' => Franchise::stickerNumberFrom($franchise->franchise_number),
                'status' => 'pending_release',
                'replaces_sticker_id' => $sticker->id,
                'replacement_reason' => $data['replacement_reason'],
                'created_at' => $requestedAt,
                'updated_at' => $requestedAt,
            ]);
        }, attempts: 3);

        Inertia::flash('success', 'Replacement requested. File and release a new Sticker transaction.');

        return back();
    }
}
