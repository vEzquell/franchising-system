<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreOwnershipAttachmentsRequest;
use App\Http\Requests\StorePreviousOwnershipRequest;
use App\Models\Attachment;
use App\Models\Franchise;
use App\Models\FranchiseOwner;
use App\Models\FranchiseOwnership;
use App\Services\Admin\OwnershipService;
use App\Services\RecordReference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OwnershipController extends Controller
{
    public function __construct(private readonly OwnershipService $service) {}

    public function index(Request $request): Response|JsonResponse
    {
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:255'], 'period' => ['nullable', Rule::in(['current', 'previous', 'upcoming'])], 'page' => ['sometimes', 'integer', 'min:1']]);
        $search = trim($filters['search'] ?? '');
        $period = $filters['period'] ?? '';
        $data = ['ownerships' => $this->service->paginate($search, $period, $request->user()->can('view transactions')), 'filters' => ['search' => $search, 'period' => $period], 'today' => today()->toDateString()];

        return $request->wantsJson() ? response()->json($data) : Inertia::render('Admin/Ownership/Index', $data);
    }

    public function show(Request $request, FranchiseOwnership $ownership, RecordReference $references): JsonResponse
    {
        abort_if($ownership->pending_transfer_id !== null, 404);

        $ownership->load([
            'franchise:id,franchise_number',
            'owner:id,first_name,middle_name,last_name,suffix',
            'attachments' => fn ($query) => $query
                ->when(! $request->user()->can('view transactions'), fn ($query) => $query->whereNull('franchise_transaction_id'))
                ->latest()->orderByDesc('id'),
        ]);

        return response()->json([
            'ownership' => [
                ...$ownership->toArray(),
                'attachments' => $ownership->attachments->map($references->serialize(...)),
            ],
            'can_delete_transaction_attachments' => $request->user()->can(['view transactions', 'process transactions']),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function franchises(Request $request, RecordReference $references): JsonResponse
    {
        $data = $request->validate(['search' => ['nullable', 'string', 'max:50']]);
        $franchises = Franchise::query()->where('franchise_number', 'like', '%'.($data['search'] ?? '').'%')
            ->orderBy('franchise_number')->limit(20)->get(['id', 'franchise_number']);

        return response()->json(['franchises' => $franchises->map($references->serialize(...))]);
    }

    public function owners(Request $request, RecordReference $references): JsonResponse
    {
        $data = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        $owners = FranchiseOwner::query();
        foreach (preg_split('/\s+/', $data['search'] ?? '', -1, PREG_SPLIT_NO_EMPTY) as $name) {
            $owners->where(fn (Builder $query) => $query->where('first_name', 'like', '%'.$name.'%')
                ->orWhere('middle_name', 'like', '%'.$name.'%')
                ->orWhere('last_name', 'like', '%'.$name.'%')
                ->orWhere('suffix', 'like', '%'.$name.'%'));
        }

        return response()->json(['owners' => $owners->orderBy('last_name')->orderBy('first_name')->orderBy('id')
            ->select(['id', 'first_name', 'middle_name', 'last_name', 'suffix'])
            ->addSelect(['latest_franchise_number' => FranchiseOwnership::query()
                ->join('franchises', 'franchises.id', '=', 'franchise_ownerships.franchise_id')
                ->whereColumn('franchise_ownerships.franchise_owner_id', 'franchise_owners.id')
                ->whereDate('franchise_ownerships.started_at', '<=', today())
                ->orderByDesc('franchise_ownerships.started_at')->orderByDesc('franchise_ownerships.id')
                ->limit(1)->select('franchises.franchise_number')])
            ->limit(20)->get()->map($references->serialize(...))]);
    }

    public function store(StorePreviousOwnershipRequest $request): JsonResponse
    {
        $this->service->createPrevious($request->validated());

        return response()->json(['message' => 'Previous ownership added.'], 201);
    }

    public function storeAttachments(StoreOwnershipAttachmentsRequest $request, FranchiseOwnership $ownership): JsonResponse
    {
        abort_if($ownership->pending_transfer_id !== null, 404);

        $this->service->attach($ownership, $request->validated()['attachments']);

        return response()->json(['message' => 'Ownership documents uploaded.'], 201);
    }

    public function download(Request $request, FranchiseOwnership $ownership, Attachment $attachment): StreamedResponse
    {
        abort_unless($attachment->franchise_ownership_id === $ownership->id, 404);
        abort_if($attachment->franchise_transaction_id !== null && ! $request->user()->can('view transactions'), 403);
        abort_unless(Storage::disk($attachment->disk)->exists($attachment->path), 404);

        return Storage::disk($attachment->disk)->download($attachment->path, $attachment->original_name, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroyAttachment(Request $request, FranchiseOwnership $ownership, Attachment $attachment): HttpResponse
    {
        $this->service->deleteAttachment($ownership, $attachment->id, $request->user()->can(['view transactions', 'process transactions']));

        return response()->noContent();
    }
}
