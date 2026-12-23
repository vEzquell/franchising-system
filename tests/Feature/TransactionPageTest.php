<?php

use App\Models\Attachment;
use App\Models\Franchise;
use App\Models\FranchiseOwner;
use App\Models\FranchiseTransaction;
use App\Models\Liner;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Admin\FranchiseTransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\StreamedResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->staff = User::create(['name' => 'Transaction Staff', 'username' => 'tx-page', 'password' => 'password']);
    $this->staff->givePermissionTo(Permission::create(['name' => 'view transactions', 'guard_name' => 'web']));
});

test('standalone transaction page lists and filters franchise transactions', function () {
    $franchise = Franchise::create(['franchise_number' => 'SC-0001']);
    foreach (range(1, 12) as $index) {
        $franchise->transactions()->create(['transaction_type' => 'renewal', 'date_filed' => today()]);
    }
    $other = Franchise::create(['franchise_number' => 'SC-0002']);
    $other->transactions()->create(['transaction_type' => 'application', 'status' => 'approved', 'date_filed' => today()]);
    $this->actingAs($this->staff)->get(route('transactions.index'))->assertInertia(fn (Assert $page) => $page->component('Admin/Transactions/Index')->has('transactions.data', 10)->where('transactions.total', 13));
    $this->getJson(route('transactions.index', ['search' => 'SC-0001', 'status' => 'pending', 'page' => 2]))->assertOk()->assertJsonPath('transactions.total', 12)->assertJsonCount(2, 'transactions.data');
    $this->getJson(route('transactions.index', ['status' => 'approved']))->assertOk()->assertJsonPath('transactions.total', 1)->assertJsonPath('transactions.data.0.franchise.franchise_number', 'SC-0002');
});

test('transaction filters match exact types and stored batch numbers', function (array $filters, array $expectedBatchNumbers, array $expectedBatchesByRemark) {
    $franchise = Franchise::create(['franchise_number' => 'SC-FILTER-BATCH']);
    $createTransaction = function (string $type, ?int $batchNumber, string $remarks) use ($franchise): void {
        $batchId = $batchNumber === null ? null : DB::table('transaction_batches')->insertGetId([
            'transaction_type' => $type,
            'number' => $batchNumber,
        ]);

        $franchise->transactions()->create([
            'transaction_type' => $type,
            'transaction_batch_id' => $batchId,
            'date_filed' => today(),
            'remarks' => $remarks,
        ]);
    };
    $createTransaction('renewal_transfer', 1, 'Combined first batch');
    $createTransaction('renewal_transfer', 2, 'Combined second batch');
    $createTransaction('renewal', 2, 'Renewal second batch');
    $createTransaction('renewal', 3, 'Renewal latest batch');
    $createTransaction('renewal', null, 'Renewal without a batch');

    $response = $this->actingAs($this->staff)->getJson(route('transactions.index', [
        'search' => 'SC-FILTER-BATCH',
        'status' => 'pending',
        ...$filters,
    ]));

    $response->assertOk()->assertJsonPath('batchNumbers', $expectedBatchNumbers)
        ->assertJsonPath('filters.batch', $filters['batch'] ?? 'latest')
        ->assertJsonPath('transactions.total', count($expectedBatchesByRemark));
    expect(array_column($response->json('transactions.data'), 'batch_number', 'remarks'))->toBe($expectedBatchesByRemark);
})->with([
    'latest batch by default' => [[], [1, 2, 3], ['Renewal latest batch' => 3]],
    'latest batch for the selected type' => [['type' => 'renewal_transfer'], [1, 2], ['Combined second batch' => 2]],
    'older batch across types' => [['batch' => 2], [1, 2, 3], ['Renewal second batch' => 2, 'Combined second batch' => 2]],
    'all batches for a single type' => [['type' => 'renewal', 'batch' => 'all'], [2, 3], ['Renewal without a batch' => null, 'Renewal latest batch' => 3, 'Renewal second batch' => 2]],
    'older batch and combined type together' => [['batch' => 1, 'type' => 'renewal_transfer'], [1, 2], ['Combined first batch' => 1]],
]);

test('transaction filters return 422 for an invalid batch and type', function () {
    $this->actingAs($this->staff)->getJson(route('transactions.index', ['batch' => 0, 'type' => ['renewal']]))
        ->assertUnprocessable()->assertJsonValidationErrors(['batch', 'type']);
});

test('transaction details show the franchise TTFO number and vehicle assigned on the filing date', function () {
    $franchise = Franchise::create(['franchise_number' => 'SC-VEHICLE-DETAILS', 'ttfo_number' => '24-0214']);
    $filingVehicle = Vehicle::create([
        'make_type' => 'Honda',
        'plate_number' => 'OLD-123',
        'mv_file_no' => '000001501',
        'motor_number' => 'MOTOR-01',
        'chassis_number' => 'CHASSIS-01',
    ]);
    $currentVehicle = Vehicle::create(['make_type' => 'Yamaha', 'plate_number' => 'NEW-123']);
    $franchise->vehicleAssignments()->create([
        'vehicle_id' => $filingVehicle->id, 'started_at' => today()->subMonth(), 'ended_at' => today()->subDay(),
    ]);
    $franchise->vehicleAssignments()->create([
        'vehicle_id' => $currentVehicle->id, 'started_at' => today()->subDay(),
    ]);
    $transaction = $franchise->transactions()->create(['transaction_type' => 'renewal', 'date_filed' => today()->subDays(3)]);

    $this->actingAs($this->staff)->getJson(protectedRecordRoute('transactions.show', $transaction))->assertOk()
        ->assertJsonPath('transaction.franchise.ttfo_number', '24-0214')
        ->assertJsonPath('transaction.current_owners', [])
        ->assertJsonPath('transaction.filing_vehicle.id', referenceMatches($filingVehicle))
        ->assertJsonPath('transaction.filing_vehicle.plate_number', 'OLD-123')
        ->assertJsonPath('transaction.filing_vehicle.mv_file_no', '000001501')
        ->assertJsonPath('transaction.filing_vehicle.motor_number', 'MOTOR-01')
        ->assertJsonPath('transaction.filing_vehicle.chassis_number', 'CHASSIS-01')
        ->assertJsonMissingPath('transaction.filing_vehicle_id');
});

test('transaction details show the current owner and restrict owner contacts to authorized staff', function () {
    $franchise = Franchise::create(['franchise_number' => 'SC-OWNER-DETAILS']);
    $filingOwner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz', 'address' => 'Former address']);
    $currentOwner = FranchiseOwner::create([
        'first_name' => 'Maria', 'middle_name' => 'S', 'last_name' => 'Reyes', 'address' => 'Surigao City', 'contact_number' => '09123456789',
    ]);
    $filingDate = today()->subDays(3);
    $transferDate = today()->subDay();
    $franchise->ownerships()->create([
        'franchise_owner_id' => $filingOwner->id, 'started_at' => $filingDate, 'ended_at' => $transferDate,
    ]);
    $franchise->ownerships()->create(['franchise_owner_id' => $currentOwner->id, 'started_at' => $transferDate]);
    $franchise->ownerships()->create([
        'franchise_owner_id' => $filingOwner->id, 'started_at' => today(), 'reference_only' => true,
    ]);
    $transaction = $franchise->transactions()->create(['transaction_type' => 'renewal', 'date_filed' => $filingDate]);
    $transaction->renewal()->create([
        'franchise_owner_id' => $filingOwner->id, 'renewal_date' => $filingDate,
        'previous_expiration_date' => today(), 'new_expiration_date' => today()->addYear(),
    ]);
    $url = protectedRecordRoute('transactions.show', $transaction);

    $this->actingAs($this->staff)->getJson($url)->assertOk()
        ->assertJsonCount(1, 'transaction.current_owners')
        ->assertJsonPath('transaction.current_owners.0.id', referenceMatches($currentOwner))
        ->assertJsonPath('transaction.current_owners.0.first_name', 'Maria')
        ->assertJsonMissingPath('transaction.current_owners.0.address')
        ->assertJsonMissingPath('transaction.current_owners.0.contact_number')
        ->assertJsonMissingPath('transaction.renewal.owner.address');

    $this->staff->givePermissionTo(
        Permission::create(['name' => 'view franchise', 'guard_name' => 'web']),
        Permission::create(['name' => 'view owners', 'guard_name' => 'web']),
    );

    $this->getJson($url)->assertOk()
        ->assertJsonPath('transaction.current_owners.0.address', 'Surigao City')
        ->assertJsonPath('transaction.current_owners.0.contact_number', '09123456789');
});

test('transaction reports split each type into stable batches of 100 and export only the selected batch', function () {
    $franchise = Franchise::create(['franchise_number' => 'SC-0004', 'ttfo_number' => '00-0790']);
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'middle_name' => 'M', 'last_name' => 'Cruz', 'suffix' => 'Jr.. ']);
    $franchise->ownerships()->create(['franchise_owner_id' => $owner->id, 'started_at' => '2025-01-01', 'ended_at' => '2026-12-20']);
    $vehicle = Vehicle::create(['make_type' => 'Yamaha', 'plate_number' => '139ZGL', 'mv_file_no' => '00100000350229']);
    $franchise->vehicleAssignments()->create(['vehicle_id' => $vehicle->id, 'started_at' => '2025-01-01', 'ended_at' => '2026-12-20']);

    $file = function (string $timestamp, string $type = 'renewal', string $status = 'pending', string $remarks = '=2+2') use ($franchise): FranchiseTransaction {
        app(FranchiseTransactionService::class)->file($franchise->id, [[
            'transaction_type' => $type,
            'remarks' => $remarks,
        ]], $this->staff);
        $transaction = $franchise->transactions()->latest('id')->firstOrFail();
        $transaction->forceFill(['date_filed' => '2026-12-01', 'status' => $status, 'created_at' => $timestamp])->save();

        return $transaction;
    };
    $first = $file('2026-11-01 10:00:00', status: 'approved', remarks: 'Previous batch');
    $recordedVehicle = Vehicle::create(['make_type' => 'Honda', 'plate_number' => '139ABC', 'mv_file_no' => '000005']);
    $first->vehicleDetails()->create(['vehicle_id' => $recordedVehicle->id, 'vehicle_details' => ['plate_number' => '139OLD']]);
    $file('2026-11-01 11:00:00', 'application', 'approved', 'Other type');
    foreach (range(2, 100) as $index) {
        $file('2026-11-02 10:00:00', remarks: "Renewal $index");
    }
    $approved = $file('2026-12-02 01:00:00', status: 'approved');
    $last = $file('2026-12-02 02:00:00', remarks: 'Last pending renewal');
    $filters = ['type' => 'renewal'];

    $this->getJson(route('transactions.report.index', $filters))->assertUnauthorized();
    $this->actingAs($this->staff)->getJson(route('transactions.report.index', $filters))->assertOk()
        ->assertJsonPath('report.total', 102)
        ->assertJsonPath('report.last_page', 2)
        ->assertJsonPath('report.transaction_count', 100)
        ->assertJsonCount(100, 'report.data')
        ->assertJsonPath('report.data.99.remarks', 'Renewal 100')
        ->assertJsonPath('report.data.0.id', referenceMatches($first))
        ->assertJsonPath('report.data.0.name', 'Ana M. Cruz Jr.')
        ->assertJsonPath('report.data.0.sc_number', 'SC-0004')
        ->assertJsonPath('report.data.0.ttfo_number', '00-0790')
        ->assertJsonPath('report.data.0.mv_file_number', '000005')
        ->assertJsonPath('report.data.0.plate_number', '139OLD')
        ->assertJsonPath('report.data.1.mv_file_number', '00100000350229');
    $secondBatch = [...$filters, 'batch' => 2];
    $this->getJson(route('transactions.report.index', $secondBatch))->assertOk()
        ->assertJsonCount(2, 'report.data')
        ->assertJsonPath('report.data.0.id', referenceMatches($approved))
        ->assertJsonPath('report.data.1.id', referenceMatches($last));
    $approvedBatch = [...$secondBatch, 'status' => 'approved'];
    $this->getJson(route('transactions.report.index', $approvedBatch))->assertOk()
        ->assertJsonPath('report.last_page', 2)->assertJsonCount(1, 'report.data')
        ->assertJsonPath('report.data.0.id', referenceMatches($approved));
    $this->getJson(route('transactions.report.index', [...$filters, 'batch' => 0]))
        ->assertUnprocessable()->assertJsonValidationErrors('batch');
    $this->getJson(route('transactions.report.index', [...$filters, 'batch' => 3]))->assertNotFound();

    $excel = $this->get(route('transactions.report.export', ['format' => 'xlsx', ...$approvedBatch]))
        ->assertOk()->assertDownload('renewal-batch-2.xlsx');
    $path = $excel->baseResponse->getFile()->getPathname();
    try {
        $archive = new ZipArchive;
        expect($archive->open($path))->toBeTrue();
        $sheet = $archive->getFromName('xl/worksheets/sheet1.xml');
        $archive->close();
        expect($sheet)->toContain('Ana M. Cruz Jr.', 'SC-0004', '00-0790', '00100000350229', '139ZGL', '=2+2')
            ->not->toContain('<f>', 'Previous batch', 'Other type', 'Last pending renewal');
        expect(substr_count($sheet, '<row>'))->toBe(2);
    } finally {
        unlink($path);
    }

    $pdf = $this->get(route('transactions.report.export', ['format' => 'pdf', ...$secondBatch]))
        ->assertOk()->assertDownload('renewal-batch-2.pdf')->assertHeader('Content-Type', 'application/pdf')->getContent();
    $preview = $this->get(route('transactions.report.export', ['format' => 'pdf', ...$approvedBatch, 'preview' => 1]))
        ->assertOk()->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'inline; filename="renewal-batch-2.pdf"')->getContent();
    expect($preview)->toStartWith('%PDF');
    expect($pdf)->toStartWith('%PDF');
    expect(preg_match('/<<\/Filter \/FlateDecode \/Length (\d+)>>\nstream\n/', $pdf, $stream, PREG_OFFSET_CAPTURE))->toBe(1);
    $page = gzuncompress(substr($pdf, $stream[0][1] + strlen($stream[0][0]), (int) $stream[1][0]));
    expect($page)->toContain('(Ana M. Cruz Jr.)', '(SC-0004)', '(00-0790)', '(00100000350229)', '(TTFO No.)', 'Batch 2 of 2', '(Last pending renewal)')
        ->not->toContain('Previous batch', 'Other type');

    $this->staff->givePermissionTo(Permission::create(['name' => 'submit indorsement', 'guard_name' => 'web']));
    $this->patchJson(route('transactions.report.submit'), [...$filters, 'batch' => 1, 'transaction_count' => 100])->assertOk();
    $this->getJson(route('transactions.report.index', $filters))->assertOk()->assertJsonPath('report.batch_status', 'submitted');
});

test('the all-types Excel report counts and exports matching filings across batches', function () {
    $franchise = Franchise::create(['franchise_number' => 'SC-ALL-REPORTS', 'ttfo_number' => '00-010']);
    foreach ([
        ['renewal', 1, 'approved', 'First renewal'],
        ['renewal', 2, 'approved', 'Second renewal'],
        ['renewal', 2, 'pending', 'Pending renewal'],
        ['transfer', 1, 'approved', 'Approved transfer'],
        ['sticker', 1, 'approved', 'Legacy sticker'],
    ] as [$type, $number, $status, $remarks]) {
        $batchId = DB::table('transaction_batches')->where(['transaction_type' => $type, 'number' => $number])->value('id')
            ?? DB::table('transaction_batches')->insertGetId(['transaction_type' => $type, 'number' => $number]);
        $franchise->transactions()->create([
            'transaction_type' => $type, 'transaction_batch_id' => $batchId, 'date_filed' => today(),
            'status' => $status, 'remarks' => $remarks,
        ]);
    }
    DB::table('transaction_batches')->insert([
        'transaction_type' => 'legacy_report', 'number' => 1,
        'transaction_type_name' => 'Legacy / [archive]: document report name',
    ]);
    $url = route('transactions.report.workbook');
    $this->getJson($url)->assertUnauthorized();
    $viewer = User::create(['name' => 'Report viewer', 'username' => 'report-viewer', 'password' => 'password']);
    $this->actingAs($viewer)->getJson($url)->assertForbidden();
    $this->actingAs($this->staff)->getJson($url.'?status=invalid')->assertUnprocessable()->assertJsonValidationErrors('status');

    $response = $this->get($url.'?status=approved&type=transfer&batch=1')
        ->assertOk()->assertDownload('transaction-summary.xlsx');
    $path = $response->baseResponse->getFile()->getPathname();
    $archive = new ZipArchive;
    expect($archive->open($path))->toBeTrue();
    try {
        $workbook = simplexml_load_string($archive->getFromName('xl/workbook.xml'));
        $sheets = [];
        foreach ($workbook->xpath('//*[local-name()="sheet"]') as $sheet) {
            $sheets[(string) $sheet['name']] = (int) $sheet['sheetId'];
        }
        expect(array_key_first($sheets))->toBe('Summary');
        expect($sheets)->toHaveKeys(['Renewal', 'Transfer', 'Amendment', 'Application']);
        expect($sheets)->not->toHaveKey('Sticker');
        expect(count($sheets))->toBe(15);
        $styles = simplexml_load_string($archive->getFromName('xl/styles.xml'));
        expect((int) $styles->cellXfs->xf[1]['borderId'])->toBe(1);
        foreach (['left', 'right', 'top', 'bottom'] as $edge) {
            expect((string) $styles->borders->border[1]->{$edge}['style'])->toBe('thin');
        }
        expect($archive->getFromName('xl/_rels/workbook.xml.rels'))->toContain('/relationships/styles" Target="styles.xml"');
        expect($archive->getFromName('[Content_Types].xml'))->toContain('PartName="/xl/styles.xml"');
        foreach (array_keys($sheets) as $name) {
            expect(mb_strlen($name))->toBeLessThanOrEqual(31);
            expect($name)->not->toMatch('/[\[\]:*?\/\\\\]/');
        }

        $rows = function (string $name) use ($archive, $sheets): array {
            $sheet = simplexml_load_string($archive->getFromName('xl/worksheets/sheet'.$sheets[$name].'.xml'));
            expect($sheet->xpath('//*[local-name()="c" and not(@s="1")]'))->toBe([]);

            return array_map(fn (SimpleXMLElement $row): array => array_map(
                fn (SimpleXMLElement $cell): int|string => isset($cell->v) ? (int) $cell->v : (string) $cell->is->t,
                $row->xpath('./*[local-name()="c"]'),
            ), $sheet->xpath('//*[local-name()="row"]'));
        };
        $summary = array_column(array_slice($rows('Summary'), 1), 1, 0);
        expect($summary)->toMatchArray(['Renewal' => 2, 'Transfer' => 1, 'Renewal & Substitution' => 0, 'Total' => 3]);
        expect(array_key_last($summary))->toBe('Total');
        expect($rows('Renewal'))->toBe([
            ['No.', 'Name', 'SC No.', 'TTFO No.', 'Plate No.', 'MV File No.', 'Remarks'],
            [1, '', 'SC-ALL-REPORTS', '00-010', '', '', 'First renewal'],
            [2, '', 'SC-ALL-REPORTS', '00-010', '', '', 'Second renewal'],
        ]);
        expect($rows('Transfer')[1][6])->toBe('Approved transfer');
        expect($rows('Amendment'))->toHaveCount(1);
    } finally {
        $archive->close();
        unlink($path);
    }
});

test('users with submit indorsement can submit a partial batch and later filings use the next batch', function () {
    $franchise = Franchise::create(['franchise_number' => 'SC-BATCH-SUBMIT']);
    $type = 'renewal';
    $filters = ['type' => $type, 'batch' => 1];
    $payload = ['franchise_id' => recordReference($franchise), 'filings' => [['transaction_type' => $type]]];
    $submitUrl = route('transactions.report.submit');

    $this->actingAs($this->staff)->postJson(route('transactions.file'), $payload)->assertCreated();
    $first = $franchise->transactions()->sole();
    $this->getJson(route('transactions.report.index', $filters))->assertOk()
        ->assertJsonPath('report.batch_status', 'open')->assertJsonPath('report.transaction_count', 1);
    $this->patchJson($submitUrl, [...$filters, 'transaction_count' => 1])->assertForbidden();

    $processPermission = Permission::create(['name' => 'process transactions', 'guard_name' => 'web']);
    $this->staff->givePermissionTo($processPermission);
    $this->get(route('transactions.index'))->assertInertia(fn (Assert $page) => $page->where('canSubmitBatches', false));
    $this->patchJson($submitUrl, [...$filters, 'transaction_count' => 1])->assertForbidden();

    $this->staff->revokePermissionTo($processPermission);
    $this->staff->givePermissionTo(Permission::create(['name' => 'submit indorsement', 'guard_name' => 'web']));
    $this->get(route('transactions.index'))->assertInertia(fn (Assert $page) => $page->where('canSubmitBatches', true));
    $this->postJson(route('transactions.file'), $payload)->assertCreated();
    $this->patchJson($submitUrl, [...$filters, 'transaction_count' => 1])
        ->assertUnprocessable()->assertJsonValidationErrors('transaction_count');
    $this->patchJson($submitUrl, [...$filters, 'batch' => 2, 'transaction_count' => 1])->assertNotFound();

    $this->patchJson($submitUrl, [...$filters, 'transaction_count' => 2])->assertOk();
    $submitted = $this->getJson(route('transactions.report.index', $filters))->assertOk()
        ->assertJsonPath('report.batch_status', 'submitted')
        ->assertJsonPath('report.submitted_by', $this->staff->name)
        ->assertJsonPath('report.data.0.id', referenceMatches($first))
        ->assertJsonCount(2, 'report.data')->json('report.submitted_at');
    expect($submitted)->not->toBeNull();
    expect($franchise->transactions()->pluck('status')->all())->toBe(['pending', 'pending']);

    $this->travel(1)->minutes();
    $this->patchJson($submitUrl, [...$filters, 'transaction_count' => 2])->assertOk();
    $this->postJson(route('transactions.file'), $payload)->assertCreated();

    $this->getJson(route('transactions.report.index', $filters))->assertOk()
        ->assertJsonPath('report.submitted_at', $submitted)
        ->assertJsonPath('report.last_page', 2)
        ->assertJsonCount(2, 'report.data');
    $this->getJson(route('transactions.report.index', [...$filters, 'batch' => 2]))->assertOk()
        ->assertJsonPath('report.batch_status', 'open')
        ->assertJsonPath('report.data.0.id', referenceMatches($franchise->transactions()->latest('id')->firstOrFail()))
        ->assertJsonCount(1, 'report.data');
});

test('superadmins can see and submit a batch without an assigned permission', function () {
    $superadmin = User::create(['name' => 'Batch Superadmin', 'username' => 'batch-superadmin', 'password' => 'password']);
    $superadmin->assignRole(Role::create(['name' => 'superadmin', 'guard_name' => 'web']));
    $franchise = Franchise::create(['franchise_number' => 'SC-BATCH-SUPERADMIN']);
    $filters = ['type' => 'renewal', 'batch' => 1];

    $this->actingAs($superadmin)->postJson(route('transactions.file'), [
        'franchise_id' => recordReference($franchise),
        'filings' => [['transaction_type' => 'renewal']],
    ])->assertCreated();

    $this->get(route('transactions.index'))->assertInertia(fn (Assert $page) => $page->where('canSubmitBatches', true));
    $this->patchJson(route('transactions.report.submit'), [...$filters, 'transaction_count' => 1])->assertOk();
    $this->getJson(route('transactions.report.index', $filters))->assertOk()
        ->assertJsonPath('report.batch_status', 'submitted')
        ->assertJsonPath('report.submitted_by', $superadmin->name);
});

test('report fields are stored per filing and only processors can correct earlier transactions', function () {
    $franchise = Franchise::create(['franchise_number' => 'SC-0042', 'ttfo_number' => '00-17']);
    $data = [
        'franchise_id' => recordReference($franchise),
        'filings' => [
            ['transaction_type' => 'renewal', 'remarks' => 'Extension of MTOP Validity'],
            ['transaction_type' => 'application'],
        ],
    ];
    $this->actingAs($this->staff)->postJson(route('transactions.file'), $data)->assertCreated()->assertJsonPath('count', 2);
    $renewal = $franchise->transactions()->where('transaction_type', 'renewal')->sole();
    expect($renewal->remarks)->toBe('Extension of MTOP Validity');
    expect($franchise->transactions()->where('transaction_type', 'application')->sole()->remarks)->toBeNull();

    $url = protectedRecordRoute('transactions.report-fields.update', $renewal);
    $this->patchJson($url, ['remarks' => 'Corrected'])->assertForbidden();
    $this->staff->givePermissionTo(Permission::create(['name' => 'process transactions', 'guard_name' => 'web']));
    $this->patchJson($url, ['remarks' => str_repeat('1', 5001)])->assertUnprocessable()->assertJsonValidationErrors('remarks');
    $this->patchJson($url, ['ttfo_number' => '00-22', 'mv_file_number' => '000018', 'remarks' => null, 'status' => 'approved'])->assertOk()
        ->assertJsonMissingPath('fields.ttfo_number')->assertJsonMissingPath('fields.mv_file_number')->assertJsonPath('fields.remarks', null);
    expect($franchise->fresh()->ttfo_number)->toBe('00-17');
    expect($renewal->fresh()->status)->toBe('pending');
});

test('searching franchise dropdown and opening options never saves a transaction', function () {
    foreach (range(1, 25) as $index) {
        Franchise::create(['franchise_number' => sprintf('SC-%04d', $index)]);
    }
    $franchise = Franchise::where('franchise_number', 'SC-0023')->firstOrFail();
    $this->staff->givePermissionTo(Permission::create(['name' => 'view franchise', 'guard_name' => 'web']));
    $this->actingAs($this->staff)->getJson(route('transactions.franchises'))->assertOk()->assertJsonCount(20, 'franchises');
    $this->getJson(route('transactions.franchises', ['search' => '0023']))->assertOk()->assertJsonCount(1, 'franchises')->assertJsonPath('franchises.0.id', referenceMatches($franchise));
    $shortcut = $this->getJson(route('franchise.index', ['search' => 'SC-0023']))
        ->assertOk()->json('franchises.data.0.transaction_reference');
    $this->getJson(route('transactions.franchises', ['id' => $shortcut]))->assertOk()->assertJsonPath('franchises.0.franchise_number', 'SC-0023');
    $this->getJson(protectedRecordRoute('transactions.options', $franchise))->assertOk();
    $this->assertDatabaseCount('franchise_transactions', 0);
});

test('final standalone submission validates the franchise and all detail fields', function () {
    $franchise = Franchise::create(['franchise_number' => 'SC-0001']);
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $franchise->ownerships()->create(['franchise_owner_id' => $owner->id, 'started_at' => today()->subYear()]);
    $data = ['transaction_type' => 'renewal', 'franchise_id' => recordReference($franchise)];
    $this->actingAs($this->staff)->postJson(route('transactions.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('details');
    $this->assertDatabaseCount('franchise_transactions', 0);
    $vehicle = Vehicle::create(['make_type' => 'Motorcycle', 'plate_number' => 'PAGE-001']);
    $franchise->vehicleAssignments()->create(['vehicle_id' => $vehicle->id, 'started_at' => today()->subYear()]);
    $data['vehicle'] = ['mode' => 'existing', 'id' => recordReference($vehicle)];
    $data['details'] = ['franchise_owner_id' => recordReference($owner), 'renewal_date' => '2026-11-17', 'previous_expiration_date' => '2026-11-17', 'new_expiration_date' => '2027-11-17'];
    $this->postJson(route('transactions.store'), [...$data, 'franchise_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('franchise_id');
    $this->postJson(route('transactions.store'), [...$data, 'created_by' => 999999])->assertCreated();
    $transaction = $franchise->transactions()->sole();
    expect($transaction->status)->toBe('pending')
        ->and($transaction->renewal->franchise_owner_id)->toBe($owner->id)
        ->and($transaction->created_by)->toBe($this->staff->id);
    $this->getJson(protectedRecordRoute('transactions.show', $transaction))->assertOk()
        ->assertJsonPath('transaction.creator.name', $this->staff->name)
        ->assertJsonPath('transaction.processor', null)
        ->assertJsonPath('transaction.approver', null);
});

test('a renewal requires two independent reviews before payment and release', function () {
    $franchise = Franchise::create(['franchise_number' => 'SC-0001', 'expiration_date' => '2026-11-17']);
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $transaction = $franchise->transactions()->create([
        'transaction_type' => 'renewal', 'date_filed' => today(), 'certificate_issue_date' => '2026-11-18',
        'created_by' => $this->staff->id,
    ]);
    $transaction->renewal()->create([
        'franchise_owner_id' => $owner->id, 'renewal_date' => '2026-11-18',
        'previous_expiration_date' => '2026-11-17', 'new_expiration_date' => '2027-11-17',
    ]);
    $url = protectedRecordRoute('transactions.status.update', $transaction);
    $detailsUrl = protectedRecordRoute('transactions.show', $transaction);
    $certificateUrl = protectedRecordRoute('transactions.certificate.update', $transaction);
    $approval = [
        ...transactionApprovalDetails($transaction),
        'ttfo_number' => '00-025',
        'sp_resolution_number' => 'SP-2026-45',
        'sp_resolution_approved_date' => '2026-11-16',
        'entered_and_controlled_date' => '2026-11-18',
    ];

    $this->actingAs($this->staff)->patchJson($url, ['status' => 'approved'])->assertForbidden();
    $processPermission = Permission::create(['name' => 'process transactions', 'guard_name' => 'web']);
    $this->staff->givePermissionTo($processPermission);
    $firstReviewer = transactionReviewer();
    $approver = transactionReviewer();
    $this->patchJson($url, ['status' => 'for_payment'])->assertUnprocessable()->assertJsonValidationErrors('status');

    foreach (['approved', 'rejected'] as $decision) {
        $this->patchJson($url, ['status' => $decision])->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    $this->patchJson($url, ['status' => 'under_review'])->assertOk();
    $this->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('transaction.processor.name', $this->staff->name)
        ->assertJsonPath('transaction.approver', null);
    $this->actingAs($firstReviewer)->patchJson($url, ['status' => 'approved'])->assertOk()
        ->assertJsonPath('message', 'First approval recorded. Awaiting a second staff reviewer.');
    $this->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('transaction.status', 'first_approved')
        ->assertJsonPath('transaction.first_approver.id', referenceMatches($firstReviewer))
        ->assertJsonPath('transaction.approved_at', null)
        ->assertJsonPath('next_statuses', ['cancelled']);
    expect($franchise->fresh()->date_issued)->toBeNull();
    foreach (['approved', 'rejected'] as $decision) {
        $this->patchJson($url, ['status' => $decision])->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    $this->actingAs($approver)->patchJson($url, ['status' => 'approved'])->assertOk();
    $this->patchJson($url, ['status' => 'cancelled'])->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('transaction.status', 'endorsed')
        ->assertJsonPath('transaction.endorser.id', referenceMatches($approver))
        ->assertJsonPath('transaction.approved_at', null);
    $this->getJson(route('transactions.index', ['status' => 'endorsed']))->assertOk()
        ->assertJsonPath('transactions.data.0.status', 'endorsed');
    expect($franchise->fresh()->date_issued)->toBeNull();

    $viewer = transactionReviewer();
    $viewer->revokePermissionTo('process transactions');
    $this->actingAs($viewer)->getJson($detailsUrl)->assertOk();
    $this->patchJson($url, ['status' => 'for_payment'])->assertForbidden();

    $this->actingAs($this->staff);
    $this->staff->givePermissionTo(
        Permission::findOrCreate('view franchise', 'web'),
        Permission::findOrCreate('view owners', 'web'),
    );
    $this->patchJson($url, ['status' => 'for_payment'])->assertOk();
    $this->patchJson($certificateUrl, [...$approval, 'entered_and_controlled_date' => '2026-11-15'])
        ->assertUnprocessable()->assertJsonValidationErrors('entered_and_controlled_date');
    $this->patchJson($certificateUrl, [...$approval, 'expiration_date' => '2026-11-17'])
        ->assertUnprocessable()->assertJsonValidationErrors('expiration_date');
    $this->patchJson($certificateUrl, $approval)->assertOk();
    $this->patchJson($url, ['status' => 'released'])->assertOk();
    $this->patchJson($url, ['status' => 'released'])->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('transaction.creator.name', $this->staff->name)
        ->assertJsonPath('transaction.processor.name', $this->staff->name)
        ->assertJsonPath('transaction.approver.name', $this->staff->name)
        ->assertJsonPath('transaction.approval_details.sp_resolution_number', 'SP-2026-45')
        ->assertJsonPath('transaction.approval_details.sp_resolution_approved_date', '2026-11-16')
        ->assertJsonPath('transaction.approval_details.entered_and_controlled_date', '2026-11-18');
    $this->getJson(route('transactions.index', ['status' => 'released']))->assertOk()
        ->assertJsonPath('transactions.data.0.creator.name', $this->staff->name)
        ->assertJsonPath('transactions.data.0.approver.name', $this->staff->name);

    $transaction->refresh();
    expect($transaction->status)->toBe('released')
        ->and($transaction->processed_by)->toBe($this->staff->id)
        ->and($transaction->first_approved_by)->toBe($firstReviewer->id)
        ->and($transaction->first_approved_at)->not->toBeNull()
        ->and($transaction->endorsed_by)->toBe($approver->id)
        ->and($transaction->approved_by)->toBe($this->staff->id)
        ->and($transaction->approved_at)->not->toBeNull();
    $franchise->refresh();
    expect($franchise->date_issued->toDateString())->toBe('2026-11-18')
        ->and($franchise->expiration_date->toDateString())->toBe('2027-11-17')
        ->and($franchise->ttfo_number)->toBe('00-025');
});

test('a batch endorses only ready filings and carries the rest forward', function () {
    $firstFranchise = Franchise::create(['franchise_number' => 'SC-BATCH-REVIEW-1']);
    $secondFranchise = Franchise::create(['franchise_number' => 'SC-BATCH-REVIEW-2']);
    $firstReviewer = transactionReviewer();
    $secondReviewer = transactionReviewer();
    $lastReviewer = transactionReviewer();
    $endorser = transactionReviewer();
    $endorser->givePermissionTo(Permission::findOrCreate('submit indorsement', 'web'));
    $batchFilters = ['type' => 'renewal', 'batch' => 1];
    $endorsement = [...$batchFilters, 'transaction_count' => 2];
    $endorseUrl = route('transactions.report.endorse');

    $file = fn (Franchise $franchise) => $this->actingAs($this->staff)->postJson(route('transactions.file'), [
        'franchise_id' => recordReference($franchise),
        'filings' => [['transaction_type' => 'renewal', 'remarks' => $franchise->franchise_number]],
    ])->assertCreated();
    $file($firstFranchise);
    $file($secondFranchise);
    $first = $firstFranchise->transactions()->sole();
    $second = $secondFranchise->transactions()->sole();
    expect($second->transaction_batch_id)->toBe($first->transaction_batch_id);

    $firstStatus = protectedRecordRoute('transactions.status.update', $first);
    $secondStatus = protectedRecordRoute('transactions.status.update', $second);
    $firstDetails = protectedRecordRoute('transactions.show', $first);
    $decision = ['status' => 'approved'];
    $this->actingAs($firstReviewer)->patchJson($firstStatus, $decision)->assertOk();
    $this->patchJson($secondStatus, $decision)->assertOk();
    $this->getJson($firstDetails)->assertOk()->assertJsonPath('transaction.status', 'first_approved');

    $this->actingAs($secondReviewer)->patchJson($firstStatus, $decision)->assertOk()
        ->assertJsonPath('message', 'Second approval recorded. Transaction is ready to endorse.');
    $this->getJson($firstDetails)->assertOk()
        ->assertJsonPath('transaction.status', 'ready_to_endorse')
        ->assertJsonPath('transaction.second_approver.id', referenceMatches($secondReviewer))
        ->assertJsonPath('transaction.endorsed_at', null)
        ->assertJsonPath('next_statuses', []);
    $this->patchJson($firstStatus, ['status' => 'for_payment'])->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->patchJson($endorseUrl, $endorsement)->assertForbidden();

    $this->actingAs($endorser)->getJson(route('transactions.report.index', $batchFilters))->assertOk()
        ->assertJsonPath('report.can_endorse', true)
        ->assertJsonPath('report.ready_count', 1);
    $this->patchJson($endorseUrl, [...$endorsement, 'transaction_count' => 1])
        ->assertUnprocessable()->assertJsonValidationErrors('transaction_count');
    $this->patchJson($endorseUrl, $endorsement)->assertOk();
    $this->getJson($firstDetails)->assertOk()
        ->assertJsonPath('transaction.status', 'endorsed')
        ->assertJsonPath('transaction.endorser.id', referenceMatches($endorser));
    expect($second->fresh()->status)->toBe('first_approved');

    $this->getJson(route('transactions.report.index', $batchFilters))->assertOk()
        ->assertJsonPath('report.batch_status', 'endorsed')
        ->assertJsonPath('report.transaction_count', 1);
    $this->getJson(route('transactions.report.index', [...$batchFilters, 'batch' => 2]))->assertOk()
        ->assertJsonPath('report.data.0.id', referenceMatches($second));

    $this->patchJson($firstStatus, ['status' => 'for_payment'])->assertOk();
    $excel = $this->get(route('transactions.report.export', [...$batchFilters, 'format' => 'xlsx', 'status' => 'endorsed']))->assertOk();
    $path = $excel->baseResponse->getFile()->getPathname();
    try {
        $archive = new ZipArchive;
        expect($archive->open($path))->toBeTrue();
        $sheet = $archive->getFromName('xl/worksheets/sheet1.xml');
        $archive->close();
        expect($sheet)->toContain('SC-BATCH-REVIEW-1')->not->toContain('SC-BATCH-REVIEW-2');
    } finally {
        unlink($path);
    }

    $this->actingAs($lastReviewer)->patchJson($secondStatus, $decision)->assertOk();
    $this->actingAs($endorser)->patchJson($endorseUrl, [...$endorsement, 'batch' => 2, 'transaction_count' => 1])->assertOk();
    expect($second->fresh()->status)->toBe('endorsed');
});

test('an independent reviewer can reject a transaction after its first approval', function () {
    $franchise = Franchise::create(['franchise_number' => 'SC-REJECT-0001']);
    $transaction = $franchise->transactions()->create([
        'transaction_type' => 'sticker',
        'created_by' => $this->staff->id,
        'date_filed' => today(),
    ]);
    $url = protectedRecordRoute('transactions.status.update', $transaction);
    $firstReviewer = transactionReviewer();
    $secondReviewer = transactionReviewer();

    $this->actingAs($firstReviewer)->patchJson($url, ['status' => 'approved'])->assertOk();
    $this->actingAs($secondReviewer)->patchJson($url, ['status' => 'rejected', 'reason' => 'Please correct the remarks.'])->assertOk();

    $transaction->refresh();
    expect($transaction->status)->toBe('rejected')
        ->and($transaction->first_approved_by)->toBe($firstReviewer->id)
        ->and($transaction->processed_by)->toBe($secondReviewer->id)
        ->and($transaction->approved_at)->toBeNull();
    $this->assertDatabaseCount('franchise_stickers', 0);
});

test('a returned filing tells its filer which scan to replace and starts review again', function () {
    Storage::fake('local');
    $franchise = Franchise::create(['franchise_number' => 'SC-CORRECTIONS']);
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $ownership = $owner->ownerships()->create(['franchise_id' => $franchise->id, 'started_at' => today()->subYear()]);
    $vehicle = Vehicle::create(['make_type' => 'YAMAHA', 'plate_number' => 'OLD 123']);
    $franchise->vehicleAssignments()->create(['vehicle_id' => $vehicle->id, 'started_at' => today()->subYear()]);
    $this->actingAs($this->staff)->post(route('transactions.file'), [
        'franchise_id' => recordReference($franchise),
        'filings' => [
            ['transaction_type' => 'renewal', 'attachments' => [
                ['document_name' => 'Franchise Certificate', 'file' => UploadedFile::fake()->create('blurred.pdf', 10, 'application/pdf')],
                ['document_name' => 'OR CR', 'file' => UploadedFile::fake()->create('or-cr.pdf', 10, 'application/pdf')],
            ]],
            ['transaction_type' => 'amendment', 'attachments' => [
                ['document_name' => 'Clearance', 'file' => UploadedFile::fake()->create('clearance.pdf', 10, 'application/pdf')],
            ]],
        ],
    ], ['Accept' => 'application/json'])->assertCreated();

    $transaction = $franchise->transactions()->where('transaction_type', 'renewal')->sole();
    $certificate = $transaction->attachments()->where('document_name', 'Franchise Certificate')->sole();
    $orCr = $transaction->attachments()->where('document_name', 'OR CR')->sole();
    $foreignAttachment = $franchise->transactions()->where('transaction_type', 'amendment')->sole()->attachments()->where('document_type', 'PDF')->sole();
    $statusUrl = protectedRecordRoute('transactions.status.update', $transaction);
    $detailsUrl = protectedRecordRoute('transactions.show', $transaction);
    $resubmitUrl = protectedRecordRoute('transactions.corrections.resubmit', $transaction);
    $correctionsUrl = route('transactions.index', ['corrections' => 1]);
    $firstReviewer = transactionReviewer();
    $reviewer = transactionReviewer();
    $reason = 'The franchise certificate is blurry. Please scan it again.';

    $this->actingAs($firstReviewer)->patchJson($statusUrl, ['status' => 'approved'])->assertOk();
    $this->actingAs($reviewer)->patchJson($statusUrl, ['status' => 'rejected'])
        ->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->patchJson($statusUrl, [
        'status' => 'rejected',
        'reason' => $reason,
        'flagged_attachments' => [recordReference($foreignAttachment)],
    ])->assertUnprocessable()->assertJsonValidationErrors('flagged_attachments');
    $this->patchJson($statusUrl, [
        'status' => 'rejected',
        'reason' => $reason,
        'flagged_attachments' => [recordReference($certificate)],
    ])->assertOk();

    $this->getJson($correctionsUrl)->assertOk()
        ->assertJsonPath('myCorrectionsCount', 0)->assertJsonPath('transactions.total', 0);
    $this->getJson($detailsUrl)->assertOk()->assertJsonPath('correction_editors', null);
    $this->actingAs($this->staff)->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('correction_editors.vehicle_id', null)
        ->assertJsonMissingPath('transaction.current_owners.0.edit_id');
    $this->staff->givePermissionTo(
        Permission::findOrCreate('view franchise', 'web'),
        Permission::findOrCreate('edit franchise', 'web'),
        Permission::findOrCreate('view owners', 'web'),
        Permission::findOrCreate('update vehicle', 'web'),
    );
    $details = $this->actingAs($this->staff)->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('can_resubmit_correction', true)
        ->assertJsonPath('correction_editors.vehicle_id', $vehicle->id)
        ->assertJsonPath('transaction.current_owners.0.edit_id', $ownership->id)
        ->assertJsonPath('correction.open', true)
        ->assertJsonPath('correction.reason', $reason)
        ->assertJsonPath('correction.reviewer', $reviewer->name)
        ->assertJsonPath('correction.flagged_attachments.0', referenceMatches($certificate));
    $this->patchJson(protectedRecordRoute('franchise.details.update', $franchise), [
        'franchise_number' => $franchise->franchise_number,
        'ttfo_number' => '26-2698',
        'status' => $details->json('correction_editors.franchise_status'),
    ])->assertOk()->assertJsonPath('record.ttfo_number', '26-2698');
    $this->patchJson(protectedRecordRoute('franchise.details.owner.update', [$franchise, $ownership->id]), [
        'first_name' => $owner->first_name,
        'last_name' => $owner->last_name,
        'started_at' => $ownership->started_at->toDateString(),
        'contact_number' => '09123456789',
    ])->assertOk()->assertJsonPath('record.owner.contact_number', '09123456789');
    $this->patchJson(protectedRecordRoute('franchise.details.vehicle.update', [$franchise, $vehicle->id]), [
        'make_type' => 'YAMAHA', 'plate_number' => 'NEW 456',
    ])->assertOk()->assertJsonPath('record.plate_number', 'NEW 456');
    $this->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('transaction.filing_vehicle.plate_number', 'NEW 456')
        ->assertJsonPath('correction.open', true);

    $this->getJson($correctionsUrl)->assertOk()
        ->assertJsonPath('myCorrectionsCount', 1)
        ->assertJsonPath('transactions.total', 1)
        ->assertJsonPath('transactions.data.0.needs_correction', true);

    $payload = ['correction_id' => $details->json('correction.id'), 'remarks' => 'Scanned again'];
    $this->actingAs($reviewer)->postJson($resubmitUrl, $payload)->assertForbidden();
    $this->actingAs($this->staff)->postJson($resubmitUrl, $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('attachments');

    $this->post($resubmitUrl, $payload + ['attachments' => [
        ['id' => recordReference($orCr), 'file' => UploadedFile::fake()->create('wrong.pdf', 8, 'application/pdf')],
    ]], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('attachments');

    $this->post($resubmitUrl, $payload + [
        'attachments' => [
            ['id' => $details->json('correction.flagged_attachments.0'), 'file' => UploadedFile::fake()->create('clear.pdf', 8, 'application/pdf')],
        ],
        'new_attachments' => [
            ['document_name' => 'Cedula', 'file' => UploadedFile::fake()->create('cedula.pdf', 8, 'application/pdf')],
        ],
    ], ['Accept' => 'application/json'])->assertOk();

    $transaction->refresh();
    expect($transaction->status)->toBe('pending')
        ->and($transaction->first_approved_by)->toBeNull()
        ->and($transaction->first_approved_at)->toBeNull()
        ->and($transaction->processed_by)->toBeNull()
        ->and($transaction->remarks)->toBe('Scanned again');
    $replacement = $certificate->fresh();
    expect($replacement->original_name)->toBe('clear.pdf')
        ->and($replacement->document_name)->toBe('Franchise Certificate')
        ->and($orCr->fresh()->path)->toBe($orCr->path);
    Storage::disk('local')->assertExists([$replacement->path, $orCr->path]);
    Storage::disk('local')->assertExists($transaction->attachments()->where('document_name', 'Cedula')->sole()->path);
    $this->getJson($correctionsUrl)->assertOk()->assertJsonPath('myCorrectionsCount', 0);
    $this->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('can_resubmit_correction', false)
        ->assertJsonPath('correction_editors', null)
        ->assertJsonPath('correction.open', false)
        ->assertJsonPath('correction.reviewer', $reviewer->name);
    $this->postJson($resubmitUrl, $payload)->assertUnprocessable()->assertJsonValidationErrors('correction_id');
    $this->actingAs($firstReviewer)->patchJson($statusUrl, ['status' => 'approved'])->assertOk();
    expect($transaction->fresh()->status)->toBe('first_approved');
});

test('resubmission corrects the proposed owner and replacement unit without changing the current records', function () {
    $franchise = Franchise::create(['franchise_number' => 'SC-EDIT-FILING']);
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $owner->ownerships()->create(['franchise_id' => $franchise->id, 'started_at' => today()->subYear()]);
    $vehicle = Vehicle::create(['make_type' => 'YAMAHA', 'plate_number' => 'OLD 123']);
    $franchise->vehicleAssignments()->create(['vehicle_id' => $vehicle->id, 'started_at' => today()->subYear()]);
    $liner = Liner::create(['name' => 'North Liner', 'route' => 'North Terminal']);
    $this->actingAs($this->staff)->postJson(route('transactions.file'), [
        'franchise_id' => recordReference($franchise),
        'filings' => [[
            'transaction_type' => 'transfer_substitution',
            'transfer_details' => ['first_name' => 'Maria', 'last_name' => 'Santos'],
            'substitution_details' => [
                'previous_vehicle_id' => recordReference($vehicle), 'make_type' => 'HONDA',
                'plate_number' => 'WRONG PLATE', 'motor_number' => 'ENG-002', 'chassis_number' => 'CH-002',
            ],
        ]],
    ])->assertCreated();
    $transaction = $franchise->transactions()->sole();
    $reviewer = transactionReviewer();
    $this->actingAs($reviewer)->patchJson(protectedRecordRoute('transactions.status.update', $transaction), [
        'status' => 'rejected', 'reason' => 'Correct the proposed owner and replacement plate.',
    ])->assertOk();
    $show = protectedRecordRoute('transactions.show', $transaction);
    $resubmit = protectedRecordRoute('transactions.corrections.resubmit', $transaction);
    $correction = $this->actingAs($this->staff)->getJson($show)->assertOk()
        ->assertJsonPath('correction_editors.liners.0.id', referenceMatches($liner))->json('correction.id');
    $payload = ['correction_id' => $correction, 'remarks' => null, 'details' => [
        'transfer' => ['last_name' => 'Reyes', 'liner_id' => recordReference($liner), 'conveyance' => 'Tricycle'],
        'substitution' => ['plate_number' => 'NEW 456'],
    ]];

    $this->postJson($resubmit, [...$payload, 'details' => ['vehicle' => ['plate_number' => 'INVALID']]])
        ->assertUnprocessable()->assertJsonValidationErrors('details.vehicle');
    $this->postJson($resubmit, $payload)->assertOk();

    $this->getJson($show)->assertOk()
        ->assertJsonPath('transaction.status', 'pending')
        ->assertJsonPath('transaction.transfer_details.new_owner.first_name', 'Maria')
        ->assertJsonPath('transaction.transfer_details.new_owner.last_name', 'Reyes')
        ->assertJsonPath('transaction.transfer_details.liner.route', 'North Terminal')
        ->assertJsonPath('transaction.transfer_details.conveyance', 'Tricycle')
        ->assertJsonPath('transaction.substitution_details.new_vehicle.plate_number', 'NEW 456')
        ->assertJsonPath('transaction.substitution_details.previous_vehicle.plate_number', 'OLD 123')
        ->assertJsonPath('correction_editors', null);
    $this->assertDatabaseCount('franchise_owners', 1);
    $this->assertDatabaseCount('vehicles', 1);
    expect($franchise->fresh()->liner_id)->toBeNull();

    approveTransaction($this, $transaction);
    expect($franchise->ownerships()->current()->sole()->owner->last_name)->toBe('Reyes')
        ->and($franchise->vehicleAssignments()->current()->sole()->vehicle->plate_number)->toBe('NEW 456')
        ->and($franchise->fresh()->liner_id)->toBe($liner->id);
});

test('a filer can add a requested document to a returned transaction that had no attachments', function () {
    Storage::fake('local');
    $franchise = Franchise::create(['franchise_number' => 'SC-MISSING-DOC']);
    $this->actingAs($this->staff)->postJson(route('transactions.file'), [
        'franchise_id' => recordReference($franchise),
        'filings' => [['transaction_type' => 'renewal']],
    ])->assertCreated();
    $transaction = $franchise->transactions()->sole();
    $showUrl = protectedRecordRoute('transactions.show', $transaction);
    $resubmitUrl = protectedRecordRoute('transactions.corrections.resubmit', $transaction);
    $reviewer = transactionReviewer();
    $this->actingAs($reviewer)->patchJson(protectedRecordRoute('transactions.status.update', $transaction), [
        'status' => 'rejected', 'reason' => 'Please attach the Deed of Conveyance.',
    ])->assertOk();
    $correctionId = $this->getJson($showUrl)->assertOk()
        ->assertJsonCount(1, 'transaction.attachments')
        ->assertJsonPath('correction.flagged_attachments', [])
        ->json('correction.id');
    $payload = ['correction_id' => $correctionId, 'remarks' => null];
    $upload = fn (): array => ['new_attachments' => [[
        'document_name' => 'Deed of Conveyance',
        'file' => UploadedFile::fake()->create('deed.pdf', 10, 'application/pdf'),
    ]]];

    $this->post($resubmitUrl, $payload + $upload(), ['Accept' => 'application/json'])->assertForbidden();
    $this->actingAs($this->staff)->post($resubmitUrl, $payload + ['new_attachments' => [[
        'file' => UploadedFile::fake()->create('unnamed.pdf', 10, 'application/pdf'),
    ]]], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('new_attachments.0.document_name');
    $this->post($resubmitUrl, $payload + $upload(), ['Accept' => 'application/json'])->assertOk();

    $attachment = $transaction->attachments()->where('document_type', 'PDF')->sole();
    Storage::disk('local')->assertExists($attachment->path);
    $this->getJson($showUrl)->assertOk()
        ->assertJsonPath('transaction.status', 'pending')
        ->assertJsonFragment(['document_name' => 'Deed of Conveyance'])
        ->assertJsonPath('correction.open', false);
    $this->get(protectedRecordRoute('transactions.attachments.download', [$transaction, $attachment]))->assertDownload('deed.pdf');
    $this->post($resubmitUrl, $payload + $upload(), ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('correction_id');
    $this->assertDatabaseCount('attachments', 2);
});

test('amendment filings record proposed owner and vehicle details for review', function (string $type) {
    $franchise = Franchise::create(['franchise_number' => 'F-DETAILS-AMENDMENT']);
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz', 'address' => 'Old Street']);
    $owner->ownerships()->create(['franchise_id' => $franchise->id, 'started_at' => today()->subYear()]);
    $vehicle = Vehicle::create(['make_type' => 'Yamaha', 'plate_number' => 'ABC-123']);
    $franchise->vehicleAssignments()->create(['vehicle_id' => $vehicle->id, 'started_at' => today()->subYear()]);
    $this->staff->givePermissionTo(
        Permission::create(['name' => 'view franchise', 'guard_name' => 'web']),
        Permission::create(['name' => 'view owners', 'guard_name' => 'web']),
    );

    $details = $this->actingAs($this->staff)
        ->getJson(protectedRecordRoute('transactions.renewal-details', $franchise).'?include_amendment=1')
        ->assertOk()->assertJsonPath('amendment_owners.0.address', 'Old Street')
        ->json();

    $filing = [
        'transaction_type' => $type,
        'amendment_details' => [
            'owner_id' => $details['amendment_owners'][0]['id'],
            'owner' => ['address' => 'New Street', 'last_name' => 'Reyes'],
            'vehicle_id' => $details['vehicles'][0]['id'],
            'vehicle' => ['plate_number' => 'DEF-456'],
        ],
    ];
    if ($type === 'transfer_amendment') {
        $filing['transfer_details'] = ['first_name' => 'Maria', 'last_name' => 'Santos'];
    }

    $this->postJson(route('transactions.file'), [
        'franchise_id' => recordReference($franchise),
        'filings' => [$filing],
    ])->assertCreated();

    $transaction = $franchise->transactions()->sole();
    $url = protectedRecordRoute('transactions.show', $transaction);
    $this->getJson($url)->assertOk()
        ->assertJsonPath('transaction.amendment.owner.id', referenceMatches($owner))
        ->assertJsonPath('transaction.amendment.vehicle.id', referenceMatches($vehicle))
        ->assertJsonFragment(['field_name' => 'owner.address', 'old_value' => 'Old Street', 'new_value' => 'New Street'])
        ->assertJsonFragment(['field_name' => 'owner.last_name', 'old_value' => 'Cruz', 'new_value' => 'Reyes'])
        ->assertJsonFragment(['field_name' => 'vehicle.plate_number', 'old_value' => 'ABC-123', 'new_value' => 'DEF-456']);

    expect($owner->fresh()->address)->toBe('Old Street');
    expect($vehicle->fresh()->plate_number)->toBe('ABC-123');

    if ($type === 'transfer_amendment') {
        approveTransaction($this, $transaction);
        expect($transaction->fresh()->amendment->transfer->newOwner->last_name)->toBe('Santos');
        expect($transaction->fresh()->amendment->changes)->toHaveCount(3);
    }

    $viewer = User::create(['name' => 'Amendment Viewer', 'username' => 'tx-amendment-viewer', 'password' => 'password']);
    $viewer->givePermissionTo('view transactions');
    $this->actingAs($viewer)->getJson($url)->assertOk()
        ->assertJsonFragment(['field_name' => 'owner.address', 'old_value' => null, 'new_value' => null])
        ->assertJsonMissing(['old_value' => 'Old Street'])
        ->assertJsonMissing(['new_value' => 'New Street']);
})->with(['amendment', 'renewal_amendment', 'transfer_amendment']);

test('amendment filings reject a target from another franchise and unsupported fields', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-AMENDMENT-TARGET']);
    $other = Franchise::create(['franchise_number' => 'F-OTHER-TARGET']);
    $vehicle = Vehicle::create(['make_type' => 'Yamaha', 'plate_number' => 'XYZ-123']);
    $other->vehicleAssignments()->create(['vehicle_id' => $vehicle->id, 'started_at' => today()->subYear()]);
    $this->actingAs($this->staff);

    $payload = fn (array $details, string $type = 'amendment'): array => [
        'franchise_id' => recordReference($franchise),
        'filings' => [['transaction_type' => $type, 'amendment_details' => $details]],
    ];
    $url = route('transactions.file');

    $this->postJson($url, $payload(['vehicle' => ['plate_number' => 'NEW-123']]))
        ->assertUnprocessable()->assertJsonValidationErrors('filings.0.amendment_details.vehicle_id');
    $this->postJson($url, $payload(['vehicle_id' => recordReference($vehicle), 'vehicle' => ['plate_number' => 'NEW-123']]))
        ->assertUnprocessable()->assertJsonValidationErrors('filings.0.amendment_details.vehicle_id');
    $this->postJson($url, $payload(['vehicle_id' => recordReference($vehicle), 'vehicle' => ['id' => '1']]))
        ->assertUnprocessable()->assertJsonValidationErrors('filings.0.amendment_details.vehicle');
    $this->postJson($url, $payload(['vehicle_id' => recordReference($vehicle), 'vehicle' => ['plate_number' => 'NEW-123']], 'renewal'))
        ->assertUnprocessable()->assertJsonValidationErrors('filings.0.amendment_details');
    $this->assertDatabaseCount('franchise_transactions', 0);
});

test('multiple transaction types can be filed with named or missing attachments', function () {
    Storage::fake('local');
    $this->staff->givePermissionTo(Permission::create(['name' => 'process transactions', 'guard_name' => 'web']));
    $franchise = Franchise::create(['franchise_number' => 'F-FILING', 'date_issued' => today()->subYear(), 'expiration_date' => today()]);
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $ownership = $owner->ownerships()->create(['franchise_id' => $franchise->id, 'started_at' => today()->subYear()]);
    $this->actingAs($this->staff);
    $franchiseReference = $this->getJson(route('transactions.franchises', ['search' => 'F-FILING']))
        ->assertOk()->json('franchises.0.id');

    $this->post(route('transactions.file'), ['franchise_id' => $franchiseReference, 'filings' => [
        ['transaction_type' => 'renewal', 'attachments' => [['document_name' => 'NBI Clearance', 'file' => UploadedFile::fake()->create('nbi.pdf', 10, 'application/pdf')]]],
        ['transaction_type' => 'amendment', 'attachments' => [['document_name' => 'Barangay Clearance', 'file' => UploadedFile::fake()->create('barangay.pdf', 10, 'application/pdf')]]],
        ['transaction_type' => 'application'],
    ]], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('count', 3);

    $transactions = $franchise->transactions()->get()->keyBy('transaction_type');
    expect($transactions)->toHaveCount(3);
    expect($transactions['application']->attachments()->where('document_type', 'PDF')->count())->toBe(0);
    foreach ($transactions as $transaction) {
        expect($transaction->status)->toBe('pending')
            ->and($transaction->created_by)->toBe($this->staff->id)
            ->and($transaction->requirements_only)->toBeTrue();
    }
    foreach (['renewal' => 'NBI Clearance', 'amendment' => 'Barangay Clearance'] as $type => $documentName) {
        $attachment = $transactions[$type]->attachments()->where('document_type', 'PDF')->sole();
        expect($attachment->document_name)->toBe($documentName)
            ->and($attachment->franchise_ownership_id)->toBeNull();
        Storage::disk('local')->assertExists($attachment->path);
        $this->get(protectedRecordRoute('transactions.attachments.download', [$transactions[$type], $attachment]))->assertDownload();
    }
    $this->assertDatabaseCount('franchise_renewals', 0);
    $this->assertDatabaseCount('franchise_amendments', 0);
    expect($ownership->attachments()->count())->toBe(0);
    $renewalFiling = $transactions['renewal'];
    $statusUrl = protectedRecordRoute('transactions.status.update', $renewalFiling);
    $detailsUrl = protectedRecordRoute('transactions.show', $renewalFiling);
    $this->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('next_statuses', ['under_review', 'cancelled']);
    $this->patchJson($statusUrl, ['status' => 'under_review'])->assertOk();

    $superadmin = User::create(['name' => 'Superadmin', 'username' => 'tx-superadmin', 'password' => 'password']);
    $superadmin->assignRole(Role::create(['name' => 'superadmin', 'guard_name' => 'web']));
    $this->actingAs($superadmin)->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('next_statuses', ['approved', 'rejected', 'cancelled']);
    approveTransaction($this, $renewalFiling, $superadmin);
    $this->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('transaction.status', 'released')
        ->assertJsonPath('transaction.processor.id', referenceMatches($this->staff))
        ->assertJsonPath('transaction.approver.id', referenceMatches($superadmin))
        ->assertJsonPath('next_statuses', []);
    expect($renewalFiling->fresh()->approved_at)->not->toBeNull();
    $renewalAttachment = $renewalFiling->attachments()->where('document_type', 'PDF')->sole();
    expect($renewalAttachment->franchise_ownership_id)->toBe($ownership->id)
        ->and($ownership->attachments()->whereKey($renewalAttachment->id)->sole()->id)->toBe($renewalAttachment->id)
        ->and($transactions['amendment']->attachments()->where('document_type', 'PDF')->sole()->franchise_ownership_id)->toBeNull();
    $this->get(protectedRecordRoute('ownerships.attachments.download', [$ownership, $renewalAttachment]))->assertDownload('nbi.pdf');
    $franchise->refresh();
    expect($franchise->date_issued->toDateString())->toBe(today()->subYear()->toDateString())
        ->and($franchise->expiration_date->toDateString())->toBe(today()->addYear()->toDateString());
});

test('a transaction filing with attachments needs an identifiable owner before release', function () {
    Storage::fake('local');
    $this->staff->givePermissionTo(Permission::create(['name' => 'process transactions', 'guard_name' => 'web']));
    $franchise = Franchise::create(['franchise_number' => 'F-NO-OWNER']);
    $this->actingAs($this->staff)->post(route('transactions.file'), ['franchise_id' => recordReference($franchise), 'filings' => [
        ['transaction_type' => 'renewal', 'attachments' => [
            ['document_name' => 'Clearance', 'file' => UploadedFile::fake()->create('clearance.pdf', 10, 'application/pdf')],
        ]],
    ]], ['Accept' => 'application/json'])->assertCreated();

    $transaction = $franchise->transactions()->sole();
    $url = protectedRecordRoute('transactions.status.update', $transaction);
    $this->actingAs(transactionReviewer())->patchJson($url, ['status' => 'approved'])->assertOk();
    $this->actingAs(transactionReviewer())->patchJson($url, ['status' => 'approved'])->assertOk();
    endorseTransactionBatch($this, $transaction);
    prepareTransactionCertificate($this, $transaction);
    $this->patchJson($url, ['status' => 'released'])->assertUnprocessable()->assertJsonValidationErrors('status');
    expect($transaction->fresh()->status)->toBe('ready_to_release')
        ->and($transaction->attachments()->where('document_name', 'Clearance')->sole()->franchise_ownership_id)->toBeNull();
});

test('a filing is rejected atomically when an attachment has no document name', function () {
    Storage::fake('local');
    $franchise = Franchise::create(['franchise_number' => 'F-FILING']);
    $this->actingAs($this->staff);

    $renewal = fn (): array => ['transaction_type' => 'renewal', 'attachments' => [
        ['document_name' => 'NBI Clearance', 'file' => UploadedFile::fake()->create('nbi.pdf', 10, 'application/pdf')],
    ]];
    $payload = ['franchise_id' => recordReference($franchise), 'filings' => [$renewal(), ['transaction_type' => 'amendment', 'attachments' => [
        ['file' => UploadedFile::fake()->create('id.pdf', 10, 'application/pdf')],
    ]]]];
    $this->post(route('transactions.file'), $payload, ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('filings.1.attachments.0.document_name');

    $this->assertDatabaseCount('franchise_transactions', 0);
    $this->assertDatabaseCount('attachments', 0);
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

test('a filing accepts a full combined checklist and rejects too many scans', function () {
    Storage::fake('local');
    $franchise = Franchise::create(['franchise_number' => 'F-SCANNED-CHECKLIST']);
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $owner->ownerships()->create(['franchise_id' => $franchise->id, 'started_at' => today()->subYear()]);
    $url = route('transactions.file');
    $filingWith = fn (int $count): array => [
        'franchise_id' => recordReference($franchise),
        'filings' => [[
            'transaction_type' => 'renewal_transfer',
            'transfer_details' => ['first_name' => 'Maria', 'last_name' => 'Santos'],
            'attachments' => array_map(fn (int $index): array => [
                'document_name' => "Document {$index}",
                'file' => UploadedFile::fake()->create("scan-{$index}.pdf", 250, 'application/pdf'),
            ], range(1, $count)),
        ]],
    ];

    $this->actingAs($this->staff)->post($url, $filingWith(31), ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('filings.0.attachments');
    $this->assertDatabaseCount('franchise_transactions', 0);

    $this->post($url, $filingWith(23), ['Accept' => 'application/json'])->assertCreated();
    $attachments = $franchise->transactions()->sole()->attachments()->where('document_type', 'PDF')->orderBy('id')->get();
    expect($attachments)->toHaveCount(23);
    expect($attachments->last()->document_name)->toBe('Document 23');
    Storage::disk('local')->assertExists($attachments->last()->path);
});

test('filings store named attachments for download', function () {
    Storage::fake('local');
    $franchise = Franchise::create(['franchise_number' => 'F-DELETE-REQUIREMENT']);
    $this->actingAs($this->staff)->post(route('transactions.file'), ['franchise_id' => recordReference($franchise), 'filings' => [
        ['transaction_type' => 'renewal', 'attachments' => [
            ['document_name' => 'Clearance', 'file' => UploadedFile::fake()->create('clearance.pdf', 10, 'application/pdf')],
        ]],
    ]], ['Accept' => 'application/json'])->assertCreated();
    $transaction = $franchise->transactions()->sole();
    $attachment = $transaction->attachments()->where('document_name', 'Clearance')->sole();
    $authority = $transaction->attachments()->where('document_type', Attachment::GENERATED_PA)->sole();
    expect(Storage::disk('local')->get($authority->path))->toStartWith('%PDF-');
    $this->get(protectedRecordRoute('transactions.attachments.download', [$transaction, $attachment]))->assertDownload('clearance.pdf');
});

test('the PA purpose includes only the types from the selected filing', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-PA-PURPOSE']);
    $legacy = $franchise->transactions()->create(['transaction_type' => 'application', 'date_filed' => today()]);
    $this->staff->givePermissionTo(Permission::create(['name' => 'view franchise', 'guard_name' => 'web']));

    $this->actingAs($this->staff)->postJson(route('transactions.file'), [
        'franchise_id' => recordReference($franchise),
        'filings' => [['transaction_type' => 'sticker'], ['transaction_type' => 'renewal']],
    ])->assertCreated();
    $this->postJson(route('transactions.file'), [
        'franchise_id' => recordReference($franchise),
        'filings' => [['transaction_type' => 'amendment']],
    ])->assertCreated();

    $filed = $franchise->transactions()->get()->keyBy('transaction_type');
    expect($filed['sticker']->filing_group_id)->not->toBeNull()
        ->toBe($filed['renewal']->filing_group_id)
        ->not->toBe($filed['amendment']->filing_group_id);

    $readPage = function (FranchiseTransaction $transaction): string {
        $response = $this->get(protectedRecordRoute('transactions.pa', $transaction))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $pdf = $response->baseResponse instanceof StreamedResponse
            ? $response->streamedContent() : $response->getContent();
        expect(preg_match('/<<\/Filter \/FlateDecode \/Length (\d+)>>\nstream\n/', $pdf, $stream, PREG_OFFSET_CAPTURE))->toBe(1);

        return gzuncompress(substr($pdf, $stream[0][1] + strlen($stream[0][0]), (int) $stream[1][0]));
    };

    expect($readPage($filed['renewal']))->toContain('(STICKER AND RENEWAL)')
        ->not->toContain('(AMENDMENT)', '(APPLICATION)');
    expect($readPage($legacy))->toContain('(APPLICATION)')->not->toContain('(STICKER AND RENEWAL)');
});

test('all standalone transaction endpoints require transaction page permission', function () {
    $franchise = Franchise::create(['franchise_number' => 'SC-0001']);
    $transaction = $franchise->transactions()->create(['transaction_type' => 'application', 'date_filed' => today()]);
    $this->get(route('transactions.index'))->assertRedirect(route('login'));
    $this->staff->revokePermissionTo('view transactions');
    $this->staff->givePermissionTo(Permission::create(['name' => 'view franchise', 'guard_name' => 'web']));
    $this->actingAs($this->staff)->getJson(route('transactions.index'))->assertForbidden();
    $this->getJson(route('transactions.franchises'))->assertForbidden();
    $this->getJson(protectedRecordRoute('transactions.options', $franchise))->assertForbidden();
    $this->postJson(route('transactions.store'), [])->assertForbidden();
    $this->postJson(route('transactions.file'), [])->assertForbidden();
    $this->get(protectedRecordRoute('transactions.pa', $transaction))->assertForbidden();
});

test('transaction routes accept server-issued references and reject raw or altered IDs', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-REFERENCES']);
    $transaction = $franchise->transactions()->create([
        'transaction_type' => 'renewal', 'date_filed' => today(), 'created_by' => $this->staff->id,
        'filing_group_id' => fake()->uuid(),
    ]);
    $row = $this->actingAs($this->staff)->getJson(route('transactions.index'))->assertOk()->json('transactions.data.0');

    expect($row['id'])->toBeString()
        ->and($row['franchise_id'])->toBe($row['franchise']['id'])
        ->and($row['created_by'])->toBe($row['creator']['id']);

    $this->getJson(route('transactions.show', $row['id']))->assertOk()
        ->assertJsonPath('transaction.id', referenceMatches($transaction))
        ->assertJsonPath('transaction.created_by', referenceMatches($this->staff))
        ->assertJsonMissingPath('transaction.filing_group_id');

    $altered = substr_replace($row['id'], $row['id'][20] === 'A' ? 'B' : 'A', 20, 1);
    foreach ([$transaction->id, $row['franchise_id']] as $invalidReference) {
        $this->getJson(route('transactions.show', $invalidReference))->assertNotFound();
    }

    $invalidResponse = $this->getJson(route('transactions.show', $altered))->assertNotFound();
    $transaction->delete();
    $this->getJson(route('transactions.show', $row['id']))->assertNotFound()
        ->assertJsonPath('message', $invalidResponse->json('message'));
});

test('transaction filing rejects a raw franchise ID or a reference for the wrong record type', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-FILING-REFERENCES']);
    $payload = ['franchise_id' => $franchise->id, 'filings' => [['transaction_type' => 'renewal']]];

    $this->actingAs($this->staff)->postJson(route('transactions.file'), $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('franchise_id');

    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $payload['franchise_id'] = recordReference($owner);
    $this->postJson(route('transactions.file'), $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('franchise_id');

    $this->assertDatabaseCount('franchise_transactions', 0);
});

test('renewal details show the current owner, franchise and assigned vehicle', function () {
    $franchise = Franchise::create([
        'franchise_number' => 'F-RENEWAL-DETAILS',
        'ttfo_number' => '00-024',
        'date_issued' => today()->subYear(),
        'expiration_date' => today()->addMonth(),
    ]);
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'middle_name' => 'Maria', 'last_name' => 'Cruz', 'suffix' => 'Jr...', 'contact_number' => '09123456789']);
    $pastOwner = FranchiseOwner::create(['first_name' => 'Past', 'last_name' => 'Owner']);
    $franchise->ownerships()->create(['franchise_owner_id' => $pastOwner->id, 'started_at' => today()->subYears(2), 'ended_at' => today()->subYear()]);
    $ownership = $franchise->ownerships()->create(['franchise_owner_id' => $owner->id, 'started_at' => today()->subYear()]);
    $vehicle = Vehicle::create(['make_type' => 'Honda', 'motor_number' => 'M-001', 'chassis_number' => 'C-001', 'mv_file_no' => '0005']);
    $franchise->vehicleAssignments()->create(['vehicle_id' => $vehicle->id, 'started_at' => today()->subMonth()]);
    $url = protectedRecordRoute('transactions.renewal-details', $franchise);

    $this->getJson($url)->assertUnauthorized();
    $this->actingAs($this->staff)->getJson($url)->assertOk()
        ->assertJsonPath('franchise.franchise_number', 'F-RENEWAL-DETAILS')
        ->assertJsonPath('franchise.ttfo_number', '00-024')
        ->assertJsonPath('owners', ['Ana Maria. Cruz Jr.'])
        ->assertJsonCount(0, 'current_ownerships')
        ->assertJsonPath('vehicles.0.id', referenceMatches($vehicle))
        ->assertJsonMissingPath('vehicles.0.edit_id')
        ->assertJsonPath('vehicles.0.motor_number', 'M-001')
        ->assertJsonPath('vehicles.0.mv_file_no', '0005')
        ->assertJsonPath('vehicles.0.plate_number', null)
        ->assertJsonPath('can_update_vehicle', false);
    $this->getJson(route('transactions.renewal-details', $franchise->id))->assertNotFound();

    $franchiseUpdate = protectedRecordRoute('franchise.details.update', $franchise);
    $franchiseDetails = ['franchise_number' => $franchise->franchise_number, 'status' => 'active', 'ttfo_number' => '00-025'];
    $this->patchJson($franchiseUpdate, $franchiseDetails)->assertForbidden();

    $this->staff->givePermissionTo(Permission::create(['name' => 'view franchise', 'guard_name' => 'web']));
    $this->getJson($url)->assertOk()
        ->assertJsonPath('can_update_vehicle', false)
        ->assertJsonPath('can_edit_franchise', false)
        ->assertJsonCount(0, 'current_ownerships')
        ->assertJsonMissingPath('vehicles.0.edit_id');
    $this->patchJson($franchiseUpdate, $franchiseDetails)->assertForbidden();

    $this->staff->givePermissionTo(
        Permission::create(['name' => 'edit franchise', 'guard_name' => 'web']),
        Permission::create(['name' => 'view owners', 'guard_name' => 'web']),
        Permission::findOrCreate('update vehicle', 'web'),
    );
    $this->getJson($url)->assertOk()
        ->assertJsonPath('can_edit_franchise', true)
        ->assertJsonPath('can_update_vehicle', true)
        ->assertJsonPath('vehicles.0.edit_id', $vehicle->id)
        ->assertJsonCount(1, 'current_ownerships')
        ->assertJsonPath('current_ownerships.0.id', $ownership->id)
        ->assertJsonPath('current_ownerships.0.owner.contact_number', '09123456789');

    $this->patchJson($franchiseUpdate, $franchiseDetails)->assertOk();
    $this->patchJson(protectedRecordRoute('franchise.details.owner.update', [$franchise, $ownership->id]), [
        ...$owner->only(['first_name', 'middle_name', 'last_name', 'suffix']),
        'started_at' => $ownership->started_at->toDateString(),
        'contact_number' => '09987654321',
    ])->assertOk();
    $vehicleUpdate = protectedRecordRoute('franchise.details.vehicle.update', [$franchise, $vehicle->id]);
    $vehicleDetails = $vehicle->only(['make_type', 'motor_number', 'chassis_number']);
    $this->patchJson($vehicleUpdate, [...$vehicleDetails, 'mv_file_no' => str_repeat('0', 51)])
        ->assertUnprocessable()->assertJsonValidationErrors('mv_file_no');
    $this->patchJson($vehicleUpdate, [...$vehicleDetails, 'mv_file_no' => '0006'])->assertOk();

    $this->getJson($url)->assertOk()
        ->assertJsonPath('franchise.ttfo_number', '00-025')
        ->assertJsonPath('current_ownerships.0.owner.contact_number', '09987654321')
        ->assertJsonPath('vehicles.0.mv_file_no', '0006');
});

test('substitution filing shows the previous and replacement units to both reviewers', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-SUBSTITUTION']);
    $previous = Vehicle::create(['make_type' => 'HONDA TMX', 'plate_number' => 'OLD 123', 'motor_number' => 'ENG-001', 'chassis_number' => 'CH-001']);
    $assignment = $franchise->vehicleAssignments()->create(['vehicle_id' => $previous->id, 'started_at' => today()->subMonth()]);
    $replacement = ['make_type' => 'HONDA TMX 125', 'plate_number' => 'NEW 456', 'motor_number' => 'ENG-002', 'chassis_number' => 'CH-002', 'mv_file_no' => '000005', 'conveyance' => 'Deed of sale'];
    $payload = [
        'franchise_id' => recordReference($franchise),
        'filings' => [['transaction_type' => 'substitution', 'substitution_details' => [
            ...$replacement, 'previous_vehicle_id' => recordReference($previous),
        ]]],
    ];
    $url = route('transactions.file');
    $this->actingAs($this->staff);

    $incomplete = $payload;
    unset($incomplete['filings'][0]['substitution_details']['motor_number']);
    $this->postJson($url, $incomplete)->assertUnprocessable()
        ->assertJsonValidationErrors('filings.0.substitution_details.motor_number');

    $tooLong = $payload;
    $tooLong['filings'][0]['substitution_details']['mv_file_no'] = str_repeat('0', 51);
    $this->postJson($url, $tooLong)->assertUnprocessable()
        ->assertJsonValidationErrors('filings.0.substitution_details.mv_file_no');

    $unassigned = Vehicle::create(['make_type' => 'YAMAHA']);
    $stale = $payload;
    $stale['filings'][0]['substitution_details']['previous_vehicle_id'] = recordReference($unassigned);
    $this->postJson($url, $stale)->assertUnprocessable()
        ->assertJsonValidationErrors('filings.0.substitution_details.previous_vehicle_id');
    $this->assertDatabaseCount('franchise_transactions', 0);

    $this->postJson($url, $payload)->assertCreated();
    $transaction = $franchise->transactions()->sole();
    $details = protectedRecordRoute('transactions.show', $transaction);
    $status = protectedRecordRoute('transactions.status.update', $transaction);
    $previous->update(['plate_number' => 'UPDATED 123']);

    $this->actingAs(transactionReviewer())->getJson($details)->assertOk()
        ->assertJsonPath('transaction.substitution_details.previous_vehicle.plate_number', 'OLD 123')
        ->assertJsonPath('transaction.substitution_details.previous_vehicle.motor_number', 'ENG-001')
        ->assertJsonPath('transaction.substitution_details.previous_vehicle.mv_file_no', null)
        ->assertJsonPath('transaction.substitution_details.new_vehicle', $replacement);
    $this->patchJson($status, ['status' => 'approved'])->assertOk();

    $this->actingAs(transactionReviewer())->getJson($details)->assertOk()
        ->assertJsonPath('transaction.status', 'first_approved')
        ->assertJsonPath('transaction.substitution_details.previous_vehicle.chassis_number', 'CH-001')
        ->assertJsonPath('transaction.substitution_details.new_vehicle', $replacement);
    $this->patchJson($status, ['status' => 'approved'])->assertOk();
    endorseTransactionBatch($this, $transaction);
    expect($transaction->fresh()->status)->toBe('endorsed')
        ->and($franchise->vehicleAssignments()->current()->sole()->vehicle_id)->toBe($previous->id);
    $this->assertDatabaseCount('vehicles', 2);

    prepareTransactionCertificate($this, $transaction);
    $assignment->update(['ended_at' => today()]);
    $this->patchJson($status, ['status' => 'released'])->assertUnprocessable()->assertJsonValidationErrors('status');
    expect($transaction->fresh()->status)->toBe('ready_to_release');
    $this->assertDatabaseCount('vehicles', 2);

    $assignment->update(['ended_at' => null]);
    $this->patchJson($status, ['status' => 'released'])->assertOk();
    $transaction->refresh();
    $vehicle = $franchise->vehicleAssignments()->current()->sole()->vehicle;
    expect($transaction->status)->toBe('released')
        ->and($vehicle->id)->toBe($transaction->substitution->new_vehicle_id)
        ->and($vehicle->motor_number)->toBe($replacement['motor_number'])
        ->and($vehicle->mv_file_no)->toBe($replacement['mv_file_no'])
        ->and($assignment->fresh()->ended_at->toDateString())->toBe(today()->toDateString())
        ->and($previous->fresh()->motor_number)->toBe('ENG-001');
    $this->assertDatabaseCount('vehicles', 3);
});

test('renewal substitution reports use the replacement MV file number', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-SUBSTITUTION-REPORT']);
    $previous = Vehicle::create(['make_type' => 'HONDA', 'mv_file_no' => '000001']);
    $franchise->vehicleAssignments()->create(['vehicle_id' => $previous->id, 'started_at' => today()->subMonth()]);
    $filters = ['type' => 'renewal_substitution', 'batch' => 1];

    $this->actingAs($this->staff)->postJson(route('transactions.file'), [
        'franchise_id' => recordReference($franchise),
        'filings' => [['transaction_type' => $filters['type'], 'substitution_details' => [
            'previous_vehicle_id' => recordReference($previous), 'make_type' => 'YAMAHA', 'plate_number' => 'NEW 123',
            'motor_number' => 'ENG-002', 'chassis_number' => 'CH-002', 'mv_file_no' => '000002',
        ]]],
    ])->assertCreated();

    $this->getJson(route('transactions.report.index', $filters))->assertOk()
        ->assertJsonPath('report.data.0.mv_file_number', '000002');

    $pdf = $this->get(route('transactions.report.export', ['format' => 'pdf', 'preview' => 1, ...$filters]))
        ->assertOk()->getContent();
    expect(preg_match('/<<\/Filter \/FlateDecode \/Length (\d+)>>\nstream\n/', $pdf, $stream, PREG_OFFSET_CAPTURE))->toBe(1);
    $page = gzuncompress(substr($pdf, $stream[0][1] + strlen($stream[0][0]), (int) $stream[1][0]));
    expect($page)->toContain('(000002)')->not->toContain('(000001)');

    $transaction = $franchise->transactions()->sole();
    $transaction->update(['substitution_details' => Arr::except($transaction->substitution_details, ['previous_vehicle_id'])]);
    approveTransaction($this, $transaction);
    expect($franchise->vehicleAssignments()->current()->sole()->vehicle->motor_number)->toBe('ENG-002');
});

test('a transfer saves the proposed owner and operation details and applies them on final approval', function () {
    Storage::fake('local');
    $franchise = Franchise::create(['franchise_number' => 'F-TRANSFER-FILING']);
    $previousOwner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $previousOwnership = $previousOwner->ownerships()->create(['franchise_id' => $franchise->id, 'started_at' => today()->subYear()]);
    $previousLiner = Liner::create(['name' => 'North Liner', 'route' => 'North Terminal']);
    $newLiner = Liner::create(['name' => 'South Liner', 'route' => 'South Terminal']);
    $franchise->liner()->associate($previousLiner)->save();
    $newOwner = [
        'first_name' => 'Maria',
        'middle_name' => 'Reyes',
        'last_name' => 'Santos',
        'address' => '12 Rizal Street',
        'contact_number' => '09171234567',
    ];
    $filing = ['transaction_type' => 'transfer', 'transfer_details' => [
        ...$newOwner, 'liner_id' => recordReference($newLiner), 'conveyance' => 'Tricycle',
    ]];
    $payload = ['franchise_id' => recordReference($franchise)];
    $fileUrl = route('transactions.file');

    $this->actingAs($this->staff)->getJson(protectedRecordRoute('transactions.renewal-details', $franchise).'?include_transfer=1')
        ->assertOk()
        ->assertJsonPath('current_liner.route', 'North Terminal')
        ->assertJsonPath('liners.1.id', referenceMatches($newLiner))
        ->assertJsonPath('liners.1.route', 'South Terminal');
    $this->postJson($fileUrl, $payload + ['filings' => [['transaction_type' => 'transfer']]])
        ->assertUnprocessable()->assertJsonValidationErrors(['filings.0.transfer_details.first_name', 'filings.0.transfer_details.last_name']);
    $this->postJson($fileUrl, $payload + ['filings' => [[
        ...$filing,
        'transfer_details' => [...$filing['transfer_details'], 'liner_id' => recordReference($previousOwner)],
    ]]])
        ->assertUnprocessable()->assertJsonValidationErrors('filings.0.transfer_details.liner_id');
    $this->post($fileUrl, $payload + ['filings' => [[
        ...$filing,
        'attachments' => [['document_name' => 'Deed of Sale', 'file' => UploadedFile::fake()->create('sale.pdf', 10, 'application/pdf')]],
    ]]], ['Accept' => 'application/json'])->assertCreated();

    $transaction = $franchise->transactions()->sole();
    $detailsUrl = protectedRecordRoute('transactions.show', $transaction);
    $this->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('transaction.status', 'pending')
        ->assertJsonPath('transaction.transfer_details.new_owner', $newOwner)
        ->assertJsonPath('transaction.transfer_details.liner.route', 'South Terminal')
        ->assertJsonPath('transaction.transfer_details.conveyance', 'Tricycle')
        ->assertJsonMissingPath('transaction.transfer_details.liner_id');
    $this->assertDatabaseCount('franchise_owners', 1);
    expect($franchise->fresh()->liner_id)->toBe($previousLiner->id);

    $viewer = User::create(['name' => 'Transfer Viewer', 'username' => 'tx-transfer-viewer', 'password' => 'password']);
    $viewer->givePermissionTo('view transactions', Permission::findOrCreate('view ownerships', 'web'));
    $this->actingAs($viewer)->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('transaction.transfer_details.new_owner.last_name', 'Santos')
        ->assertJsonMissingPath('transaction.transfer_details.new_owner.address')
        ->assertJsonMissingPath('transaction.transfer_details.new_owner.contact_number');

    $upcoming = $franchise->ownerships()->where('pending_transfer_id', $transaction->id)->sole();
    $ownershipsUrl = route('ownerships.index');
    $this->getJson($ownershipsUrl.'?period=upcoming&search=Maria%20Santos')->assertOk()
        ->assertJsonPath('ownerships.total', 1)
        ->assertJsonPath('ownerships.data.0.id', $upcoming->id)
        ->assertJsonPath('ownerships.data.0.awaiting_transfer_approval', true)
        ->assertJsonPath('ownerships.data.0.started_at', null)
        ->assertJsonPath('ownerships.data.0.owner.last_name', 'Santos')
        ->assertJsonMissingPath('ownerships.data.0.owner.address')
        ->assertJsonMissingPath('ownerships.data.0.pending_transfer');
    $this->getJson($ownershipsUrl.'?period=current')->assertOk()
        ->assertJsonPath('ownerships.total', 1)
        ->assertJsonPath('ownerships.data.0.id', $previousOwnership->id);

    approveTransaction($this, $transaction);

    $current = $franchise->ownerships()->current()->sole();
    expect($current->id)->toBe($upcoming->id);
    expect($current->owner->only(array_keys($newOwner)))->toBe($newOwner)
        ->and($previousOwnership->fresh()->ended_at->toDateString())->toBe(today()->toDateString())
        ->and($franchise->fresh()->liner_id)->toBe($newLiner->id)
        ->and($transaction->attachments()->where('document_type', 'PDF')->sole()->franchise_ownership_id)->toBe($current->id)
        ->and($transaction->fresh()->amendment->transfer->new_owner_id)->toBe($current->franchise_owner_id);
    $this->getJson($ownershipsUrl.'?period=upcoming')->assertOk()->assertJsonPath('ownerships.total', 0);
    $this->getJson($ownershipsUrl.'?period=current')->assertOk()
        ->assertJsonPath('ownerships.data.0.id', $upcoming->id)
        ->assertJsonPath('ownerships.data.0.awaiting_transfer_approval', false);
});

test('rejected or cancelled transfers leave the current owner in place and disappear from upcoming ownerships', function (array $review) {
    $franchise = Franchise::create(['franchise_number' => 'F-TRANSFER-INACTIVE']);
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $ownership = $owner->ownerships()->create(['franchise_id' => $franchise->id, 'started_at' => today()->subYear()]);
    $this->staff->givePermissionTo(Permission::findOrCreate('view ownerships', 'web'));
    $this->actingAs($this->staff)->postJson(route('transactions.file'), [
        'franchise_id' => recordReference($franchise),
        'filings' => [['transaction_type' => 'transfer', 'transfer_details' => ['first_name' => 'Maria', 'last_name' => 'Santos']]],
    ])->assertCreated();
    $transaction = $franchise->transactions()->sole();
    $this->actingAs(transactionReviewer())->patchJson(protectedRecordRoute('transactions.status.update', $transaction), $review)->assertOk();

    $this->actingAs($this->staff)->getJson(route('ownerships.index', ['period' => 'upcoming']))
        ->assertOk()->assertJsonPath('ownerships.total', 0);
    $this->getJson(route('ownerships.index'))->assertOk()
        ->assertJsonPath('ownerships.total', 1)
        ->assertJsonPath('ownerships.data.0.id', $ownership->id);
    expect($ownership->fresh()->ended_at)->toBeNull();
})->with([
    'rejected' => [['status' => 'rejected', 'reason' => 'Check the transfer papers.']],
    'cancelled' => [['status' => 'cancelled']],
]);

test('release rejects a transfer if the current owner changed after filing', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-STALE-TRANSFER']);
    $previous = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $ownership = $previous->ownerships()->create(['franchise_id' => $franchise->id, 'started_at' => today()->subYear()]);
    $this->actingAs($this->staff)->postJson(route('transactions.file'), [
        'franchise_id' => recordReference($franchise),
        'filings' => [['transaction_type' => 'transfer', 'transfer_details' => ['first_name' => 'Maria', 'last_name' => 'Santos']]],
    ])->assertCreated();
    $transaction = $franchise->transactions()->sole();
    $statusUrl = protectedRecordRoute('transactions.status.update', $transaction);
    $this->actingAs(transactionReviewer())->patchJson($statusUrl, ['status' => 'approved'])->assertOk();
    $this->actingAs(transactionReviewer())->patchJson($statusUrl, ['status' => 'approved'])->assertOk();
    endorseTransactionBatch($this, $transaction);

    $replacement = FranchiseOwner::create(['first_name' => 'Jose', 'last_name' => 'Ramos']);
    $ownership->update(['ended_at' => today()]);
    $replacement->ownerships()->create(['franchise_id' => $franchise->id, 'started_at' => today()]);

    prepareTransactionCertificate($this, $transaction);
    $this->patchJson($statusUrl, ['status' => 'released'])->assertUnprocessable()->assertJsonValidationErrors('status');

    $this->assertDatabaseCount('franchise_owners', 2);
    $this->assertDatabaseCount('franchise_transfers', 0);
    expect($transaction->fresh()->status)->toBe('ready_to_release')
        ->and($franchise->ownerships()->current()->sole()->franchise_owner_id)->toBe($replacement->id);
});

test('renewal filing can fill missing TTFO and vehicle numbers without overwriting recorded values', function (string $transactionType) {
    $franchise = Franchise::create(['franchise_number' => 'F-RENEWAL-FILL']);
    $vehicle = Vehicle::create(['make_type' => 'Honda', 'plate_number' => ' ']);
    $franchise->vehicleAssignments()->create(['vehicle_id' => $vehicle->id, 'started_at' => today()->subMonth()]);
    $filing = [
        'transaction_type' => $transactionType,
        'renewal_details' => ['ttfo_number' => '00-024', 'plate_number' => 'ABC 123', 'mv_file_no' => '0005', 'vehicle_id' => recordReference($vehicle)],
    ];
    if (str_contains($transactionType, 'transfer')) {
        $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
        $owner->ownerships()->create(['franchise_id' => $franchise->id, 'started_at' => today()->subYear()]);
        $filing['transfer_details'] = ['first_name' => 'Maria', 'last_name' => 'Santos'];
    }
    if (str_contains($transactionType, 'subst')) {
        $filing['substitution_details'] = [
            'previous_vehicle_id' => recordReference($vehicle), 'make_type' => 'YAMAHA', 'plate_number' => 'DEF 456',
            'motor_number' => 'ENG-002', 'chassis_number' => 'CH-002',
        ];
    }
    $url = route('transactions.file');
    $payload = ['franchise_id' => recordReference($franchise), 'filings' => [$filing]];
    $this->actingAs($this->staff)->postJson($url, $payload)->assertForbidden();
    $this->assertDatabaseCount('franchise_transactions', 0);

    $this->staff->givePermissionTo(Permission::create(['name' => 'view franchise', 'guard_name' => 'web']));
    $this->postJson($url, ['franchise_id' => $payload['franchise_id'], 'filings' => [[...$filing, 'transaction_type' => 'transfer']]])
        ->assertUnprocessable()->assertJsonValidationErrors('filings.0.renewal_details');
    $this->postJson($url, $payload)->assertForbidden();
    $this->staff->givePermissionTo(Permission::create(['name' => 'edit franchise', 'guard_name' => 'web']));
    $this->postJson($url, $payload)->assertForbidden();
    $this->staff->givePermissionTo(Permission::findOrCreate('update vehicle', 'web'));

    $stale = $filing;
    $stale['renewal_details']['vehicle_id'] = recordReference(Vehicle::create(['make_type' => 'Yamaha']));
    $this->postJson($url, [...$payload, 'filings' => [$stale]])->assertUnprocessable()
        ->assertJsonValidationErrors('filings.0.renewal_details.vehicle_id');
    $this->assertDatabaseCount('franchise_transactions', 0);
    expect($franchise->fresh()->ttfo_number)->toBeNull();

    $this->postJson($url, $payload)->assertCreated();
    expect($franchise->fresh()->ttfo_number)->toBe('00-024');
    expect($vehicle->fresh()->plate_number)->toBe('ABC 123');
    expect($vehicle->fresh()->mv_file_no)->toBe('0005');

    $filing['renewal_details']['mv_file_no'] = '0006';
    $this->postJson($url, [...$payload, 'filings' => [$filing]])->assertUnprocessable()
        ->assertJsonValidationErrors('filings.0.renewal_details.mv_file_no');
    expect($vehicle->fresh()->mv_file_no)->toBe('0005');
    $this->assertDatabaseCount('franchise_transactions', 1);
})->with([
    'Renewal' => 'renewal',
    'Renewal & Transfer' => 'renewal_transfer',
    'Renewal & Amendment' => 'renewal_amendment',
    'Renewal & Substitution' => 'renewal_substitution',
    'Renewal, Substitution & Transfer' => 'renewal_subst_transfer',
    'Renewal, Substitution & Amendment' => 'renewal_subst_amendment',
]);
