<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveFranchiseRequest;
use App\Models\Attachment;
use App\Models\Franchise;
use App\Models\FranchiseOwnership;
use App\Models\Liner;
use App\Services\Admin\FranchiseServices;
use App\Services\RecordReference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class FranchiseController extends Controller
{
    public function __construct(private readonly FranchiseServices $franchiseServices) {}

    public function index(Request $request, RecordReference $references): Response|JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(['active', 'expired', 'suspended', 'unavailable'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $search = trim($validated['search'] ?? '');
        $status = $validated['status'] ?? '';
        $data = [
            'franchises' => $this->franchiseServices->paginate($search, $status)
                ->through(fn (Franchise $franchise) => [
                    ...$franchise->toArray(),
                    'transaction_reference' => $references->encrypt('franchises', $franchise->id),
                ]),
            'filters' => ['search' => $search, 'status' => $status],
        ];

        return $request->wantsJson()
            ? response()->json($data)
            : Inertia::render('Admin/Franchise/Index', [
                ...$data,
                'canEditFranchise' => $request->user()->can('edit franchise'),
            ]);
    }

    public function details(Request $request, Franchise $franchise, RecordReference $references): JsonResponse
    {
        $showDocuments = $request->user()->can('view ownerships');
        $canViewOwners = $request->user()->can('view owners');
        $canEditFranchise = $request->user()->can('edit franchise');
        $ownerships = $this->franchiseServices->currentOwnerships(
            $franchise,
            $canViewOwners,
            $showDocuments,
            $showDocuments && $request->user()->can('view transactions'),
        );
        $defaultAttachment = $showDocuments ? $this->franchiseServices->defaultAttachment($ownerships) : null;
        $franchise->load('liner:id,name,route');
        $vehicles = $franchise->vehicleAssignments()->current()
            ->with('vehicle:id,make_type,plate_number,mv_file_no,motor_number,chassis_number')
            ->orderByDesc('started_at')->orderByDesc('id')->get(['id', 'vehicle_id']);

        return response()->json([
            'franchise' => $franchise->only(['franchise_number', 'ttfo_number', 'status', 'date_issued', 'expiration_date', 'liner']),
            'owner_count' => $this->franchiseServices->ownerCount($franchise),
            'current_ownerships' => $ownerships->map(function (FranchiseOwnership $ownership) use ($references, $showDocuments): array {
                $data = $ownership->only(['id', 'started_at', 'ended_at', 'owner']);
                if ($showDocuments) {
                    $data['attachments'] = $ownership->attachments->map(fn (Attachment $attachment) => [
                        ...$attachment->only(['document_name', 'original_name', 'mime_type']),
                        'id' => $references->encrypt($attachment->getTable(), $attachment->id),
                    ]);
                }

                return $data;
            }),
            'vehicles' => $vehicles->pluck('vehicle')->filter()->values(),
            'can_view_ownerships' => $showDocuments,
            'can_view_supporting_documents' => $request->user()->can('view transactions'),
            'can_edit_franchise' => $canEditFranchise,
            'can_update_vehicle' => $request->user()->can('update vehicle'),
            'can_edit_owner' => $canEditFranchise && $canViewOwners,
            'default_attachment_id' => $defaultAttachment ? $references->encrypt($defaultAttachment->getTable(), $defaultAttachment->id) : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function previousOwnerships(Request $request, Franchise $franchise): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $ownerships = $this->franchiseServices->previousOwnerships($franchise)
            ->through(fn (FranchiseOwnership $ownership) => $ownership->only(['id', 'started_at', 'ended_at', 'reference_only', 'owner']));

        return response()->json(['ownerships' => $ownerships])->header('Cache-Control', 'private, no-store');
    }

    public function transactions(Request $request, Franchise $franchise, RecordReference $references): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);

        return response()->json([
            'transactions' => $this->franchiseServices->transactions($franchise)->through($references->serialize(...)),
        ]);
    }

    public function linerOptions(Franchise $franchise): JsonResponse
    {
        return response()->json([
            'liner_id' => $franchise->liner_id,
            'liners' => Liner::query()->orderBy('name')->get(['id', 'name', 'route']),
        ]);
    }

    public function updateLiner(Request $request, Franchise $franchise): JsonResponse
    {
        $data = $request->validate([
            'liner_id' => ['bail', 'present', 'nullable', 'integer', Rule::exists(Liner::class, 'id')],
        ]);

        $franchise->liner()->associate($data['liner_id']);
        $franchise->save();

        return response()->json(['message' => $data['liner_id'] === null ? 'Liner unlinked.' : 'Liner linked.']);
    }

    public function store(SaveFranchiseRequest $request): JsonResponse
    {
        $this->franchiseServices->create($request->validated());

        return response()->json(['message' => 'Franchise created.'], 201);
    }

    public function update(SaveFranchiseRequest $request, Franchise $franchise): JsonResponse
    {
        $this->franchiseServices->update($franchise, $request->validated());

        return response()->json([
            'message' => 'Franchise updated.',
            'record' => $franchise->only(['franchise_number', 'ttfo_number', 'status', 'recorded_status', 'date_issued', 'expiration_date']),
        ]);
    }
}
