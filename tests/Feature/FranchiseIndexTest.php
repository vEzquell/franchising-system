<?php

use App\Models\Franchise;
use App\Models\FranchiseOwner;
use App\Models\Liner;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->viewer = User::create(['name' => 'Viewer', 'username' => 'viewer', 'password' => 'password']);
    $this->viewer->givePermissionTo(Permission::create(['name' => 'view franchise', 'guard_name' => 'web']));
});

test('franchise listing requires authentication and page permission', function () {
    $this->get(route('franchise.index'))->assertRedirect(route('login'));
    $other = User::create(['name' => 'Other', 'username' => 'other', 'password' => 'password']);
    $this->actingAs($other)->getJson(route('franchise.index'))->assertForbidden();
    $other->assignRole(Role::create(['name' => 'superadmin', 'guard_name' => 'web']));
    $this->getJson(route('franchise.index'))->assertOk();
});

test('franchise details count distinct owners and protect contact information and attachments', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-DETAILS']);
    $other = Franchise::create(['franchise_number' => 'F-OTHER']);
    $current = FranchiseOwner::create([
        'first_name' => 'Ana', 'last_name' => 'Cruz', 'address' => '12 Pier Road', 'contact_number' => '09123456789',
    ]);
    $past = FranchiseOwner::create(['first_name' => 'Ben', 'last_name' => 'Reyes']);
    $future = FranchiseOwner::create(['first_name' => 'Cara', 'last_name' => 'Santos']);
    $ownership = $franchise->ownerships()->create(['franchise_owner_id' => $current->id, 'started_at' => today()]);
    $franchise->ownerships()->create(['franchise_owner_id' => $past->id, 'started_at' => today()->subYears(4), 'ended_at' => today()->subYears(3)]);
    $franchise->ownerships()->create(['franchise_owner_id' => $past->id, 'started_at' => today()->subYears(2), 'ended_at' => today()]);
    $franchise->ownerships()->create(['franchise_owner_id' => $future->id, 'started_at' => today()->addYear()]);
    $other->ownerships()->create(['franchise_owner_id' => $future->id, 'started_at' => today()->subYear()]);

    $vehicle = Vehicle::create(['make_type' => 'Honda TMX', 'plate_number' => 'CURRENT']);
    $retired = Vehicle::create(['make_type' => 'Kawasaki', 'plate_number' => 'RETIRED']);
    $franchise->vehicleAssignments()->create(['vehicle_id' => $vehicle->id, 'started_at' => today()->subYear()]);
    $franchise->vehicleAssignments()->create(['vehicle_id' => $retired->id, 'started_at' => today()->subYears(2), 'ended_at' => today()->subYear()]);

    $attachmentMetadata = [
        'document_type' => 'Requirement', 'document_name' => 'Clearance', 'original_name' => 'clearance.pdf',
        'disk' => 'local', 'mime_type' => 'application/pdf', 'size' => 10,
    ];
    $attachment = $ownership->attachments()->create([...$attachmentMetadata, 'path' => 'ownership-clearance.pdf']);
    $transaction = $franchise->transactions()->create(['transaction_type' => 'renewal', 'date_filed' => today(), 'status' => 'approved']);
    $ownership->attachments()->create([...$attachmentMetadata, 'path' => 'transaction-clearance.pdf', 'franchise_transaction_id' => $transaction->id]);

    $url = protectedRecordRoute('franchise.details', $franchise);
    $this->getJson($url)->assertUnauthorized();
    $this->actingAs($this->viewer)->getJson(route('franchise.details', $franchise))->assertNotFound();
    $this->getJson($url)->assertOk()
        ->assertJsonPath('franchise.franchise_number', 'F-DETAILS')
        ->assertJsonPath('owner_count', 2)
        ->assertJsonCount(1, 'current_ownerships')
        ->assertJsonPath('current_ownerships.0.owner.first_name', 'Ana')
        ->assertJsonMissingPath('current_ownerships.0.owner.contact_number')
        ->assertJsonMissingPath('current_ownerships.0.attachments')
        ->assertJsonPath('default_attachment_id', null)
        ->assertJsonCount(1, 'vehicles')
        ->assertJsonPath('vehicles.0.plate_number', 'CURRENT');

    $this->viewer->givePermissionTo(Permission::create(['name' => 'view ownerships', 'guard_name' => 'web']));
    $this->getJson($url)->assertOk()->assertJsonCount(1, 'current_ownerships.0.attachments')
        ->assertJsonPath('current_ownerships.0.attachments.0.id', referenceMatches($attachment))
        ->assertJsonPath('default_attachment_id', referenceMatches($attachment))
        ->assertJsonMissingPath('current_ownerships.0.attachments.0.path')
        ->assertJsonMissingPath('current_ownerships.0.owner.address');

    $this->viewer->givePermissionTo(Permission::create(['name' => 'view owners', 'guard_name' => 'web']));
    $this->viewer->givePermissionTo(Permission::create(['name' => 'view transactions', 'guard_name' => 'web']));
    $this->getJson($url)->assertOk()->assertJsonCount(2, 'current_ownerships.0.attachments')
        ->assertJsonPath('current_ownerships.0.owner.contact_number', '09123456789')
        ->assertJsonPath('current_ownerships.0.owner.address', '12 Pier Road');
});

test('staff can edit only the current owner of the selected franchise and cannot overlap ownership periods', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-OWNER-EDIT']);
    $otherFranchise = Franchise::create(['franchise_number' => 'F-OWNER-OTHER']);
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $previous = $franchise->ownerships()->create([
        'franchise_owner_id' => $owner->id, 'started_at' => today()->subYears(3), 'ended_at' => today()->subYears(2),
    ]);
    $current = $franchise->ownerships()->create(['franchise_owner_id' => $owner->id, 'started_at' => today()->subYear()]);
    $unrelated = $otherFranchise->ownerships()->create(['franchise_owner_id' => $owner->id, 'started_at' => today()->subYear()]);
    $url = protectedRecordRoute('franchise.details.owner.update', [$franchise, $current->id]);
    $detailsUrl = protectedRecordRoute('franchise.details', $franchise);
    $data = [
        'first_name' => 'Anna', 'last_name' => 'Reyes', 'middle_name' => 'M.', 'suffix' => null,
        'address' => 'New address', 'contact_number' => '09123456789', 'started_at' => today()->subYears(2)->toDateString(),
    ];

    $this->patchJson($url, $data)->assertUnauthorized();
    $this->actingAs($this->viewer)->patchJson($url, $data)->assertForbidden();
    $this->viewer->givePermissionTo(Permission::create(['name' => 'view owners', 'guard_name' => 'web']));
    $this->getJson($detailsUrl)->assertOk()->assertJsonPath('can_edit_owner', false);
    $this->patchJson($url, $data)->assertForbidden();
    $this->viewer->givePermissionTo(Permission::create(['name' => 'edit franchise', 'guard_name' => 'web']));
    $this->getJson($detailsUrl)->assertOk()->assertJsonPath('can_edit_owner', true);
    $this->patchJson(protectedRecordRoute('franchise.details.owner.update', [$franchise, $previous->id]), $data)->assertNotFound();
    $this->patchJson(protectedRecordRoute('franchise.details.owner.update', [$franchise, $unrelated->id]), $data)->assertNotFound();
    $this->patchJson($url, [...$data, 'started_at' => today()->addDay()->toDateString()])->assertUnprocessable()->assertJsonValidationErrors('started_at');
    $this->patchJson($url, [...$data, 'started_at' => today()->subYears(3)->toDateString()])->assertUnprocessable()->assertJsonValidationErrors('started_at');
    expect($owner->fresh()->first_name)->toBe('Ana');

    $this->patchJson($url, [...$data, 'franchise_owner_id' => $owner->id + 100])->assertOk()
        ->assertJsonPath('record.owner.first_name', 'Anna')
        ->assertJsonPath('record.owner.contact_number', '09123456789');
    $this->assertDatabaseHas('franchise_owners', ['id' => $owner->id, 'address' => 'New address']);
    expect($current->fresh()->started_at->toDateString())->toBe($data['started_at'])
        ->and($current->fresh()->franchise_owner_id)->toBe($owner->id)
        ->and($previous->fresh()->ended_at->toDateString())->toBe($data['started_at']);
});

test('vehicle corrections target only a current assignment and preserve the assignment when details are invalid', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-VEHICLE-EDIT']);
    $other = Franchise::create(['franchise_number' => 'F-VEHICLE-OTHER']);
    $vehicle = Vehicle::create(['make_type' => 'Yamaha', 'plate_number' => 'OLD']);
    $pastVehicle = Vehicle::create(['make_type' => 'Honda', 'plate_number' => 'PAST']);
    $otherVehicle = Vehicle::create(['make_type' => 'Kawasaki', 'plate_number' => 'OTHER']);
    $assignment = $franchise->vehicleAssignments()->create(['vehicle_id' => $vehicle->id, 'started_at' => today()->subYear()]);
    $franchise->vehicleAssignments()->create(['vehicle_id' => $pastVehicle->id, 'started_at' => today()->subYears(2), 'ended_at' => today()->subYear()]);
    $other->vehicleAssignments()->create(['vehicle_id' => $otherVehicle->id, 'started_at' => today()->subYear()]);
    $url = protectedRecordRoute('franchise.details.vehicle.update', [$franchise, $vehicle->id]);
    $detailsUrl = protectedRecordRoute('franchise.details', $franchise);
    $data = ['make_type' => 'Yamaha Mio', 'plate_number' => 'NEW', 'motor_number' => 'ENGINE', 'chassis_number' => 'CHASSIS'];

    $this->patchJson($url, $data)->assertUnauthorized();
    $this->actingAs($this->viewer)->getJson($detailsUrl)->assertOk()->assertJsonPath('can_update_vehicle', false);
    $this->patchJson($url, $data)->assertForbidden();
    $this->viewer->givePermissionTo(Permission::create(['name' => 'edit franchise', 'guard_name' => 'web']));
    $this->getJson($detailsUrl)->assertOk()->assertJsonPath('can_update_vehicle', false);
    $this->patchJson($url, $data)->assertForbidden();

    $this->viewer->revokePermissionTo('edit franchise');
    $this->viewer->givePermissionTo(Permission::findOrCreate('update vehicle', 'web'));
    $this->getJson($detailsUrl)->assertOk()
        ->assertJsonPath('can_edit_franchise', false)
        ->assertJsonPath('can_update_vehicle', true)
        ->assertJsonPath('can_edit_owner', false);
    $this->patchJson(protectedRecordRoute('franchise.details.vehicle.update', [$franchise, $pastVehicle->id]), $data)->assertNotFound();
    $this->patchJson(protectedRecordRoute('franchise.details.vehicle.update', [$franchise, $otherVehicle->id]), $data)->assertNotFound();
    $this->patchJson($url, ['make_type' => 'Yamaha'])->assertUnprocessable()->assertJsonValidationErrors('plate_number');
    $this->patchJson($url, $otherVehicle->only(array_keys($data)))->assertUnprocessable()->assertJsonValidationErrors('plate_number');
    expect($vehicle->fresh()->plate_number)->toBe('OLD');

    $this->patchJson($url, [...$data, 'vehicle_id' => $otherVehicle->id])->assertOk()
        ->assertJsonPath('record.plate_number', 'NEW')->assertJsonPath('record.chassis_number', 'CHASSIS');
    $this->assertDatabaseHas('vehicles', ['id' => $vehicle->id, ...$data]);
    expect($assignment->fresh()->vehicle_id)->toBe($vehicle->id);
    $this->assertDatabaseCount('franchise_vehicle_assignments', 3);
});

test('the default franchise preview selects the newest visible certificate ahead of newer documents', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-CERTIFICATE']);
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $ownership = $franchise->ownerships()->create(['franchise_owner_id' => $owner->id, 'started_at' => today()->subYear()]);
    $metadata = [
        'document_type' => 'PDF', 'original_name' => 'upload.pdf', 'disk' => 'local',
        'mime_type' => 'application/pdf', 'size' => 10,
    ];
    $older = $ownership->attachments()->create([...$metadata, 'document_name' => '2025 franchise certificate', 'path' => 'older-certificate.pdf']);
    $this->travel(1)->minute();
    $latest = $ownership->attachments()->create([...$metadata, 'document_name' => 'FRANCHISE CERTIFICATE', 'path' => 'latest-certificate.pdf']);
    $this->travel(1)->minute();
    $ownership->attachments()->create([...$metadata, 'document_name' => 'Clearance', 'path' => 'clearance.pdf']);
    $transaction = $franchise->transactions()->create(['transaction_type' => 'renewal', 'date_filed' => today(), 'status' => 'approved']);
    $transactionCertificate = $ownership->attachments()->create([
        ...$metadata,
        'document_type' => 'Franchise certificate',
        'document_name' => 'Renewal certificate',
        'path' => 'renewal.pdf',
        'franchise_transaction_id' => $transaction->id,
    ]);

    $url = protectedRecordRoute('franchise.details', $franchise);
    $this->viewer->givePermissionTo(Permission::create(['name' => 'view ownerships', 'guard_name' => 'web']));
    $this->actingAs($this->viewer)->getJson($url)->assertOk()
        ->assertJsonPath('default_attachment_id', referenceMatches($latest));

    $latest->delete();
    $this->getJson($url)->assertOk()->assertJsonPath('default_attachment_id', referenceMatches($older));

    $this->viewer->givePermissionTo(Permission::create(['name' => 'view transactions', 'guard_name' => 'web']));
    $this->getJson($url)->assertOk()->assertJsonPath('default_attachment_id', referenceMatches($transactionCertificate));
});

test('past ownership history requires both permissions and returns only ended periods for the selected franchise', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-PREVIOUS-OWNERS']);
    $other = Franchise::create(['franchise_number' => 'F-UNRELATED']);
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $previous = $franchise->ownerships()->create([
        'franchise_owner_id' => $owner->id, 'started_at' => today()->subYear(), 'ended_at' => today(), 'reference_only' => true,
    ]);
    $franchise->ownerships()->create(['franchise_owner_id' => $owner->id, 'started_at' => today()]);
    $franchise->ownerships()->create(['franchise_owner_id' => $owner->id, 'started_at' => today()->addYear()]);
    $other->ownerships()->create(['franchise_owner_id' => $owner->id, 'started_at' => today()->subYear(), 'ended_at' => today()]);

    $permission = Permission::create(['name' => 'view ownerships', 'guard_name' => 'web']);
    $franchisePermission = Permission::findByName('view franchise', 'web');
    $url = protectedRecordRoute('franchise.details.ownerships', $franchise);

    $this->actingAs($this->viewer)->getJson($url)->assertForbidden();
    $this->viewer->givePermissionTo($permission);
    $this->viewer->revokePermissionTo($franchisePermission);
    $this->getJson($url)->assertForbidden();
    $this->viewer->givePermissionTo($franchisePermission);
    $this->getJson($url.'?page=0')->assertUnprocessable();
    $this->getJson($url)->assertOk()->assertJsonCount(1, 'ownerships.data')
        ->assertJsonPath('ownerships.data.0.id', $previous->id)
        ->assertJsonPath('ownerships.data.0.reference_only', true)
        ->assertJsonMissingPath('ownerships.data.0.attachments');
});

test('existing approved requirement filings appear with the filing owner documents after backfill', function () {
    Storage::fake('local');
    $franchise = Franchise::create(['franchise_number' => 'F-REQUIREMENTS']);
    $otherFranchise = Franchise::create(['franchise_number' => 'F-OTHER']);
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $ownership = $franchise->ownerships()->create(['franchise_owner_id' => $owner->id, 'started_at' => today()->subYear()]);
    $approved = $franchise->transactions()->create([
        'transaction_type' => 'renewal', 'date_filed' => today(), 'status' => 'approved', 'requirements_only' => true,
    ]);
    $pending = $franchise->transactions()->create([
        'transaction_type' => 'renewal', 'date_filed' => today(), 'status' => 'pending', 'requirements_only' => true,
    ]);
    $unrelated = $otherFranchise->transactions()->create([
        'transaction_type' => 'renewal', 'date_filed' => today(), 'status' => 'approved', 'requirements_only' => true,
    ]);

    $pdf = "%PDF-1.4\n%%EOF\n";
    $metadata = [
        'document_type' => 'Requirement', 'document_name' => 'Clearance', 'original_name' => 'clearance.pdf',
        'disk' => 'local', 'mime_type' => 'application/pdf', 'size' => strlen($pdf),
    ];
    $attachment = $approved->attachments()->create([...$metadata, 'path' => 'approved-clearance.pdf']);
    $pendingAttachment = $pending->attachments()->create([...$metadata, 'path' => 'pending-clearance.pdf']);
    $unrelatedAttachment = $unrelated->attachments()->create([...$metadata, 'path' => 'unrelated-clearance.pdf']);
    Storage::disk('local')->put($attachment->path, $pdf);

    $migration = require database_path('migrations/2026_11_26_001658_link_approved_requirement_filings_to_ownerships.php');
    $migration->up();
    $migration->up();
    expect($pendingAttachment->fresh()->franchise_ownership_id)->toBeNull()
        ->and($unrelatedAttachment->fresh()->franchise_ownership_id)->toBeNull();

    $documentsUrl = route('ownerships.show', $ownership);
    $downloadUrl = protectedRecordRoute('ownerships.attachments.download', [$ownership, $attachment]);
    $this->viewer->givePermissionTo(Permission::create(['name' => 'view ownerships', 'guard_name' => 'web']));
    $this->actingAs($this->viewer)->getJson($documentsUrl)->assertOk()->assertJsonCount(0, 'ownership.attachments');
    $this->get($downloadUrl)->assertForbidden();

    $this->viewer->givePermissionTo(Permission::create(['name' => 'view transactions', 'guard_name' => 'web']));
    $this->getJson($documentsUrl)->assertOk()->assertJsonCount(1, 'ownership.attachments')
        ->assertJsonPath('ownership.attachments.0.id', referenceMatches($attachment))
        ->assertJsonPath('ownership.attachments.0.franchise_transaction_id', referenceMatches($approved))
        ->assertJsonPath('ownership.attachments.0.mime_type', 'application/pdf')
        ->assertJsonMissingPath('ownership.attachments.0.path');
    $response = $this->get($downloadUrl)->assertOk()->assertDownload('clearance.pdf')->assertHeader('Content-Type', 'application/pdf');
    expect($response->streamedContent())->toBe($pdf);
});

test('the PA PDF prints the selected franchise and its current owner and vehicle', function () {
    $this->travelTo(now('UTC')->setDate(2026, 11, 22)->setTime(16, 15));
    Franchise::create(['franchise_number' => 'PA-OTHER']);
    $franchise = Franchise::create(['franchise_number' => 'Pa-Selected', 'date_issued' => '2026-05-13']);
    $franchise->liner()->associate(Liner::create(['name' => 'North Liner', 'route' => 'Market to Pier']))->save();
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'middle_name' => 'M.', 'last_name' => 'Peña', 'address' => '12 Pier Road']);
    $previousOwner = FranchiseOwner::create(['first_name' => 'Previous', 'last_name' => 'Owner']);
    $franchise->ownerships()->create(['franchise_owner_id' => $previousOwner->id, 'started_at' => '2026-01-01', 'ended_at' => '2026-05-13']);
    $franchise->ownerships()->create(['franchise_owner_id' => $owner->id, 'started_at' => '2026-05-13']);
    $vehicle = Vehicle::create(['make_type' => 'Honda TMX', 'plate_number' => 'Pa-Plate', 'motor_number' => 'Pa-Engine', 'chassis_number' => 'Pa-Chassis']);
    $previousVehicle = Vehicle::create(['make_type' => 'Other Make', 'plate_number' => 'PA-PREVIOUS']);
    $franchise->vehicleAssignments()->create(['vehicle_id' => $previousVehicle->id, 'started_at' => '2026-01-01', 'ended_at' => '2026-05-13']);
    $franchise->vehicleAssignments()->create(['vehicle_id' => $vehicle->id, 'started_at' => '2026-05-13']);

    $response = $this->actingAs($this->viewer)->get(route('pa', $franchise));

    $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $pdf = $response->getContent();
    expect(preg_match('/<<\/Filter \/FlateDecode \/Length (\d+)>>\nstream\n/', $pdf, $stream, PREG_OFFSET_CAPTURE))->toBe(1);
    $page = gzuncompress(substr($pdf, $stream[0][1] + strlen($stream[0][0]), (int) $stream[1][0]));
    expect($page)->toContain('(PA-SELECTED)', '(11/23/2026)', "(ANA M. PE\xD1A)", '(12 PIER ROAD)', '(NORTH LINER)', '(HONDA TMX)', '(PA-PLATE)', '(PA-ENGINE)', '(PA-CHASSIS)')
        ->not->toContain('05/13/2026', 'PA-OTHER', 'PREVIOUS OWNER', 'PA-PREVIOUS', 'MARKET TO PIER', 'TRANSFER AND EXTENSION OF MTOP');
});

test('the PA PDF requires franchise permission and can open an incomplete franchise', function () {
    $franchise = Franchise::create(['franchise_number' => 'PA-INCOMPLETE']);
    $url = route('pa', $franchise);
    $other = User::create(['name' => 'Other', 'username' => 'pa-other', 'password' => 'password']);

    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs($other)->get($url)->assertForbidden();
    $this->actingAs($this->viewer)->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get(route('pa', $franchise->id + 1))->assertNotFound();
});

test('franchise listing renders the index and paginates stable results', function () {
    foreach (range(1, 12) as $index) {
        Franchise::create(['franchise_number' => sprintf('F-%03d', $index)]);
    }
    $this->actingAs($this->viewer)->get(route('franchise.index'))
        ->assertInertia(fn (Assert $page) => $page->component('Admin/Franchise/Index')
            ->has('franchises.data', 10)->where('franchises.total', 12)
            ->where('franchises.data.0.franchise_number', 'F-001')->where('filters.status', ''));
    $this->getJson(route('franchise.index', ['page' => 2]))->assertOk()
        ->assertJsonCount(2, 'franchises.data')->assertJsonPath('franchises.data.0.franchise_number', 'F-011');
});

test('search and status filters include only current owners without leaking unrelated statuses', function () {
    $this->travelTo(now()->setDate(2026, 11, 17));
    $owner = FranchiseOwner::create(['first_name' => 'Ana', 'last_name' => 'Cruz']);
    $franchise = Franchise::create(['franchise_number' => 'F-001', 'status' => 'active']);
    $franchise->ownerships()->create(['franchise_owner_id' => $owner->id, 'started_at' => '2026-01-01']);
    $franchise->transactions()->create(['transaction_type' => 'application', 'date_filed' => '2026-01-01']);
    foreach ([['F-002', 'expired', '2026-01-01', null], ['F-003', 'active', '2025-01-01', '2026-11-17'], ['F-004', 'active', '2027-01-01', null]] as [$number, $status, $start, $end]) {
        $other = Franchise::create(['franchise_number' => $number, 'status' => $status]);
        $other->ownerships()->create(['franchise_owner_id' => $owner->id, 'started_at' => $start, 'ended_at' => $end]);
    }
    $this->actingAs($this->viewer)->getJson(route('franchise.index', ['search' => '  Cruz  ', 'status' => 'active']))
        ->assertOk()->assertJsonPath('filters.search', 'Cruz')->assertJsonPath('franchises.total', 1)
        ->assertJsonPath('franchises.data.0.franchise_number', 'F-001')
        ->assertJsonPath('franchises.data.0.transactions_count', 1)
        ->assertJsonPath('franchises.data.0.ownerships.0.owner.first_name', 'Ana');
    $this->getJson(route('franchise.index', ['search' => 'F-004']))->assertOk()->assertJsonPath('franchises.total', 1)
        ->assertJsonCount(0, 'franchises.data.0.ownerships');
    $this->getJson(route('franchise.index', ['search' => 'missing']))->assertOk()->assertJsonPath('franchises.total', 0);
});

test('franchise filters reject invalid input', function () {
    $this->actingAs($this->viewer)->getJson(route('franchise.index', ['status' => 'invalid', 'search' => str_repeat('x', 256), 'page' => 0]))
        ->assertUnprocessable()->assertJsonValidationErrors(['status', 'search', 'page']);
});

test('franchise status and filters account for expiration after the last valid day in Manila', function () {
    $this->travelTo(now()->setDate(2026, 11, 19)->setTime(15, 59));
    foreach ([
        ['F-001', 'active', '2026-08-22'],
        ['F-002', 'active', '2026-11-19'],
        ['F-003', 'active', '2027-01-01'],
        ['F-004', 'active', null],
        ['F-005', 'suspended', '2026-08-22'],
        ['F-006', 'unavailable', '2026-08-22'],
        ['F-007', 'expired', null],
    ] as [$number, $status, $expirationDate]) {
        Franchise::create(['franchise_number' => $number, 'status' => $status, 'expiration_date' => $expirationDate]);
    }

    $this->actingAs($this->viewer)->getJson(route('franchise.index'))->assertOk()
        ->assertJsonPath('franchises.data.0.status', 'expired')
        ->assertJsonPath('franchises.data.0.recorded_status', 'active')
        ->assertJsonPath('franchises.data.1.status', 'active')
        ->assertJsonPath('franchises.data.2.status', 'active')
        ->assertJsonPath('franchises.data.3.status', 'active')
        ->assertJsonPath('franchises.data.4.status', 'suspended')
        ->assertJsonPath('franchises.data.5.status', 'unavailable');
    $this->getJson(route('franchise.index', ['status' => 'active']))->assertOk()
        ->assertJsonPath('franchises.total', 3);

    $this->travel(1)->minute();

    $this->getJson(route('franchise.index', ['status' => 'expired']))->assertOk()
        ->assertJsonPath('franchises.total', 3)
        ->assertJsonPath('franchises.data.0.franchise_number', 'F-001')
        ->assertJsonPath('franchises.data.1.franchise_number', 'F-002')
        ->assertJsonPath('franchises.data.2.franchise_number', 'F-007');
    $this->getJson(route('franchise.index', ['status' => 'active']))->assertOk()
        ->assertJsonPath('franchises.total', 2);

    $franchise = Franchise::where('franchise_number', 'F-001')->sole();
    $this->viewer->givePermissionTo(Permission::create(['name' => 'edit franchise', 'guard_name' => 'web']));
    $this->postJson(route('franchise.update', $franchise), [
        'franchise_number' => $franchise->franchise_number,
        'status' => 'active',
        'expiration_date' => '2027-01-01',
    ])->assertOk();
    $this->getJson(route('franchise.index', ['search' => 'F-001', 'status' => 'active']))->assertOk()
        ->assertJsonPath('franchises.data.0.status', 'active');
});

test('franchise editors can update details with validated dates and unique numbers', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-EDIT']);
    Franchise::create(['franchise_number' => 'F-TAKEN']);
    $this->viewer->givePermissionTo(Permission::create(['name' => 'edit franchise', 'guard_name' => 'web']));
    $payload = ['franchise_number' => 'F-UPDATED', 'ttfo_number' => '00-012', 'status' => 'suspended', 'date_issued' => '2026-01-01', 'expiration_date' => '2027-01-01'];
    $this->actingAs($this->viewer)->postJson(route('franchise.update', $franchise), $payload)->assertOk();
    $this->assertDatabaseHas('franchises', ['id' => $franchise->id, 'franchise_number' => 'F-UPDATED', 'ttfo_number' => '00-012', 'status' => 'suspended']);
    $this->getJson(protectedRecordRoute('franchise.details', $franchise))->assertOk()->assertJsonPath('franchise.ttfo_number', '00-012');
    $this->postJson(route('franchise.update', $franchise), [...$payload, 'franchise_number' => 'F-TAKEN'])->assertUnprocessable()->assertJsonValidationErrors('franchise_number');
    $this->postJson(route('franchise.update', $franchise), [...$payload, 'expiration_date' => '2025-01-01'])->assertUnprocessable()->assertJsonValidationErrors('expiration_date');
    $this->postJson(route('franchise.update', $franchise), [...$payload, 'date_issued' => null, 'expiration_date' => null, 'ttfo_number' => null])->assertOk();
    expect($franchise->fresh()->date_issued)->toBeNull();
    expect($franchise->fresh()->ttfo_number)->toBeNull();
});

test('the franchise edit action requires view and edit permissions', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-EDIT']);
    $update = route('franchise.update', $franchise);
    $detailsUpdate = protectedRecordRoute('franchise.details.update', $franchise);
    $editPermission = Permission::create(['name' => 'edit franchise', 'guard_name' => 'web']);
    $payload = ['franchise_number' => 'F-UPDATED', 'status' => 'active'];

    $this->postJson($update, $payload)->assertUnauthorized();
    $this->actingAs($this->viewer)->get(route('franchise.index'))
        ->assertInertia(fn (Assert $page) => $page->where('canEditFranchise', false));
    $this->postJson($update, $payload)->assertForbidden();
    $this->patchJson($detailsUpdate, $payload)->assertForbidden();

    $this->viewer->givePermissionTo($editPermission);
    $this->get(route('franchise.index'))
        ->assertInertia(fn (Assert $page) => $page->where('canEditFranchise', true));

    $this->viewer->revokePermissionTo('view franchise');
    $this->getJson(route('franchise.index'))->assertForbidden();
    $this->postJson($update, $payload)->assertForbidden();
    $this->patchJson($detailsUpdate, $payload)->assertForbidden();
    expect($franchise->fresh()->franchise_number)->toBe('F-EDIT');
});

test('page viewers can create franchises with validated fields', function () {
    $data = ['franchise_number' => '  F-NEW  ', 'ttfo_number' => '00-017', 'status' => 'active', 'date_issued' => '2026-01-01', 'expiration_date' => '2027-01-01'];
    $this->actingAs($this->viewer)->postJson(route('franchise.store'), $data)->assertCreated()->assertJsonPath('message', 'Franchise created.');
    $this->assertDatabaseHas('franchises', ['franchise_number' => 'F-NEW', 'ttfo_number' => '00-017', 'status' => 'active']);
    $this->postJson(route('franchise.store'), [...$data, 'franchise_number' => 'F-OTHER', 'ttfo_number' => str_repeat('0', 51)])->assertUnprocessable()->assertJsonValidationErrors('ttfo_number');
    $this->postJson(route('franchise.store'), $data)->assertUnprocessable()->assertJsonValidationErrors('franchise_number');
    $this->postJson(route('franchise.store'), [...$data, 'franchise_number' => 'F-OTHER', 'expiration_date' => '2025-01-01'])->assertUnprocessable()->assertJsonValidationErrors('expiration_date');
    $this->postJson(route('franchise.store'), ['franchise_number' => '   ', 'status' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors(['franchise_number', 'status']);
    $this->postJson(route('franchise.store'), ['franchise_number' => 'F-NODATES', 'status' => 'unavailable', 'date_issued' => null, 'expiration_date' => null])->assertCreated();
});

test('creating franchises requires page access', function () {
    $this->postJson(route('franchise.store'), [])->assertUnauthorized();
    $other = User::create(['name' => 'Other', 'username' => 'no-create-access', 'password' => 'password']);
    $this->actingAs($other)->postJson(route('franchise.store'), [])->assertForbidden();
});

test('franchise staff can link, change, and clear a liner', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-101']);
    $otherFranchise = Franchise::create(['franchise_number' => 'F-102']);
    $east = Liner::create(['name' => 'East Liner', 'route' => 'East Terminal']);
    $central = Liner::create(['name' => 'Central Liner', 'route' => 'Central Terminal']);
    $options = route('franchise.liner', $franchise);
    $update = route('franchise.liner.update', $franchise);

    $this->actingAs($this->viewer)->getJson($options)
        ->assertOk()
        ->assertJsonPath('liner_id', null)
        ->assertJsonCount(2, 'liners')
        ->assertJsonPath('liners.0.route', 'Central Terminal');

    $this->patchJson($update, ['liner_id' => $central->id])
        ->assertOk()->assertJsonPath('message', 'Liner linked.');
    $this->getJson($options)->assertOk()->assertJsonPath('liner_id', $central->id);
    $this->getJson(route('franchise.index'))
        ->assertOk()
        ->assertJsonPath('franchises.data.0.liner.name', 'Central Liner')
        ->assertJsonPath('franchises.data.0.liner.route', 'Central Terminal')
        ->assertJsonPath('franchises.data.1.liner', null);
    $this->assertDatabaseHas('franchises', ['id' => $otherFranchise->id, 'liner_id' => null]);

    $this->patchJson($update, ['liner_id' => $east->id])->assertOk();
    $this->assertDatabaseHas('franchises', ['id' => $franchise->id, 'liner_id' => $east->id]);

    $this->patchJson($update, ['liner_id' => null])
        ->assertOk()->assertJsonPath('message', 'Liner unlinked.');
    $this->assertDatabaseHas('franchises', ['id' => $franchise->id, 'liner_id' => null]);
});

test('invalid or missing liner IDs do not overwrite a franchise link', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-101']);
    $liner = Liner::create(['name' => 'Central Liner', 'route' => 'Central Terminal']);
    $franchise->liner()->associate($liner)->save();
    $update = route('franchise.liner.update', $franchise);

    $this->actingAs($this->viewer)->patchJson($update, ['liner_id' => 999999])
        ->assertUnprocessable()->assertJsonValidationErrors('liner_id');
    $this->patchJson($update, ['liner_id' => 'Central Liner'])
        ->assertUnprocessable()->assertJsonValidationErrors('liner_id');
    $this->patchJson($update, [])
        ->assertUnprocessable()->assertJsonValidationErrors('liner_id');

    $this->assertDatabaseHas('franchises', ['id' => $franchise->id, 'liner_id' => $liner->id]);
});

test('liner assignment options and changes require franchise page access', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-101']);
    $options = route('franchise.liner', $franchise);
    $update = route('franchise.liner.update', $franchise);
    $other = User::create(['name' => 'Other', 'username' => 'no-liner-assignment', 'password' => 'password']);

    $this->getJson($options)->assertUnauthorized();
    $this->patchJson($update, ['liner_id' => null])->assertUnauthorized();
    $this->actingAs($other)->getJson($options)->assertForbidden();
    $this->patchJson($update, ['liner_id' => null])->assertForbidden();
});

test('transaction history is scoped paginated and protected by page permission', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-HISTORY']);
    $other = Franchise::create(['franchise_number' => 'F-OTHER']);
    foreach (range(1, 12) as $index) {
        $franchise->transactions()->create(['transaction_type' => 'renewal', 'date_filed' => '2026-11-17']);
    }
    $other->transactions()->create(['transaction_type' => 'application', 'date_filed' => '2026-11-17']);
    $this->getJson(protectedRecordRoute('franchise.transactions', $franchise))->assertUnauthorized();
    $this->actingAs($this->viewer)->getJson(protectedRecordRoute('franchise.transactions', $franchise))->assertOk()
        ->assertJsonPath('transactions.total', 12)->assertJsonCount(10, 'transactions.data')
        ->assertJsonPath('transactions.data.0.franchise_id', referenceMatches($franchise));
    $this->getJson(protectedRecordRoute('franchise.transactions', ['franchise' => $franchise, 'page' => 2]))->assertOk()->assertJsonCount(2, 'transactions.data');
    $this->getJson(route('franchise.transactions', 999999))->assertNotFound();
    $user = User::create(['name' => 'Other', 'username' => 'no-history', 'password' => 'password']);
    $this->actingAs($user)->getJson(protectedRecordRoute('franchise.transactions', $franchise))->assertForbidden();
});

test('adding a transaction binds it to the selected franchise and starts pending', function () {
    $franchise = Franchise::create(['franchise_number' => 'F-TX']);
    $other = Franchise::create(['franchise_number' => 'F-OTHER-TX']);
    $data = ['transaction_type' => 'application', 'date_filed' => '2026-11-17', 'remarks' => 'Renewal request', 'details' => ['confirmed' => true], 'franchise_id' => $other->id, 'status' => 'approved', 'approved_at' => '2026-11-17'];
    $this->actingAs($this->viewer)->postJson(protectedRecordRoute('franchise.transactions.store', $franchise), $data)->assertCreated();
    $transaction = $franchise->transactions()->sole();
    expect($transaction->status)->toBe('pending')
        ->and($transaction->created_by)->toBe($this->viewer->id)
        ->and($transaction->approved_at)->toBeNull()
        ->and($transaction->processed_by)->toBeNull();
    expect($other->transactions()->count())->toBe(0);
    $this->postJson(protectedRecordRoute('franchise.transactions.store', $franchise), ['transaction_type' => 'invalid type', 'date_filed' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors(['transaction_type']);
    $this->postJson(route('franchise.transactions.store', 999999), $data)->assertNotFound();
    $user = User::create(['name' => 'Other', 'username' => 'no-add-transaction', 'password' => 'password']);
    $this->actingAs($user)->postJson(protectedRecordRoute('franchise.transactions.store', $franchise), $data)->assertForbidden();
});
