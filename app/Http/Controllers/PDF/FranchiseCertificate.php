<?php

namespace App\Http\Controllers\PDF;

use App\Enums\TransactionType;
use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Franchise;
use App\Models\FranchiseTransaction;
use App\Services\Admin\AttachmentService;
use App\Services\Admin\FranchiseTransactionService;
use FPDF;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FranchiseCertificate extends Controller
{
    private const array DETAIL_RULES = [
        'ttfo_number' => ['required', 'string', 'max:50'],
        'date_issued' => ['required', 'date_format:Y-m-d'],
        'expiration_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_issued'],
        'sp_resolution_number' => ['nullable', 'string', 'max:100'],
        'sp_resolution_approved_date' => ['required', 'date_format:Y-m-d'],
        'entered_and_controlled_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:sp_resolution_approved_date'],
        'or_number' => ['nullable', 'string', 'max:100'],
    ];

    public function details(FranchiseTransaction $transaction): JsonResponse
    {
        abort_unless($transaction->canIssueCertificate(), 404);

        $details = $this->availableDetails($transaction);

        return response()->json([
            'details' => $details,
            'has_certificate' => $transaction->status !== 'for_payment' && $transaction->certificate_details !== null,
            'can_generate' => $this->canGenerate($transaction),
            'details_complete' => Validator::make($details, self::DETAIL_RULES)->passes(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, FranchiseTransaction $transaction, AttachmentService $attachments, FranchiseTransactionService $service): JsonResponse
    {
        abort_unless($transaction->canIssueCertificate(), 404);
        $storedPaths = [];

        try {
            $result = DB::transaction(function () use ($request, $transaction, $attachments, $service, &$storedPaths): array {
                $franchise = Franchise::query()->lockForUpdate()->findOrFail($transaction->franchise_id);
                $transaction = FranchiseTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
                if (! $this->canGenerate($transaction)) {
                    throw ValidationException::withMessages(['status' => 'This transaction cannot generate a new certificate.']);
                }

                $input = array_replace($this->availableDetails($transaction), $request->only(array_keys(self::DETAIL_RULES)));
                $details = Validator::make($input, self::DETAIL_RULES)->validate();
                $forPayment = $transaction->status === 'for_payment';
                if ($forPayment) {
                    $service->validateCertificateDates($transaction, $franchise, $details);
                }
                $snapshot = $details + ['franchise' => $this->franchiseDetails($transaction)];
                $attachments->storeGeneratedPdf(
                    $transaction->attachments(),
                    'Franchise Certificate',
                    Attachment::GENERATED_CERTIFICATE,
                    $this->renderPdf($transaction, $snapshot),
                    $storedPaths,
                );

                $transaction->certificate_details = $snapshot;
                if ($forPayment) {
                    $transaction->status = 'ready_to_release';
                }
                $transaction->save();

                return [
                    'details' => $details,
                    'message' => $forPayment ? 'Certificate saved. Transaction is ready to release.' : 'Certificate saved.',
                ];
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($storedPaths);

            throw $exception;
        }

        return response()->json($result)
            ->header('Cache-Control', 'private, no-store');
    }

    private function canGenerate(FranchiseTransaction $transaction): bool
    {
        return $transaction->status === 'for_payment'
            || ($transaction->status === 'approved' && $transaction->certificate_details === null);
    }

    /** @return array<string, string|null> */
    private function availableDetails(FranchiseTransaction $transaction): array
    {
        $franchise = $transaction->franchise;
        $defaults = [
            'ttfo_number' => $franchise->ttfo_number,
            'date_issued' => ($transaction->certificate_issue_date ?? $transaction->renewal?->renewal_date)?->toDateString(),
            'expiration_date' => $transaction->renewal?->new_expiration_date?->toDateString(),
        ];

        return Arr::only(array_replace($defaults, $transaction->approval_details ?? [], $transaction->certificate_details ?? []), array_keys(self::DETAIL_RULES));
    }

    public function franchise(FranchiseTransaction $transaction): Response|StreamedResponse
    {
        $details = $transaction->certificate_details;
        abort_unless($transaction->canIssueCertificate() && $transaction->status !== 'for_payment' && $details !== null, 404);

        $certificate = $transaction->attachments()->where('document_type', Attachment::GENERATED_CERTIFICATE)->first();
        if ($certificate !== null) {
            return Storage::disk($certificate->disk)->response($certificate->path, $certificate->original_name, ['Cache-Control' => 'private, no-store']);
        }

        abort_unless($transaction->status === 'approved', 404);

        return response($this->renderPdf($transaction, $details), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="franchise-certificate.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function renderPdf(FranchiseTransaction $transaction, array $details): string
    {
        $franchise = $details['franchise'];
        $name = mb_strtoupper($franchise['name']);
        $vehicle = $franchise['vehicle'];
        $resolutionNumber = preg_replace('/^No\.\s*/i', '', $details['sp_resolution_number'] ?? '');

        $pdf = new FPDF('P', 'mm', 'A4');
        $pdf->AddPage();
        $pdf->SetAutoPageBreak(false);

        $pdf->Image(public_path('assets/watermark.png'), 7, 57, 196);
        $pdf->Image(public_path('assets/sc_logo.png'), 45, 3.5, 21);
        $pdf->Image(public_path('assets/footer.png'), 0, 278, $pdf->GetPageWidth(), 19);

        $this->drawHeader($pdf, $franchise['number'], $details['ttfo_number'], $this->transactionLabels($transaction));

        $pdf->SetFont('Arial', 'B', 10);
        $pdf->SetXY(19, 67);
        $pdf->Cell(12, 5, 'MTOP');
        $pdf->SetFont('Arial', '', 10);
        $pdf->Cell(60, 5, 'is hereby granted to:');

        $this->drawField($pdf, 20, 75, 45, 131, 'NAME OF GRANTEE:', $name);
        $this->drawField($pdf, 20, 80.5, 45, 131, 'ADDRESS:', mb_strtoupper($franchise['address']));
        $this->drawField($pdf, 20, 86, 45, 51, 'DATE ISSUED:', $this->formatDate($details['date_issued']));
        $this->drawField($pdf, 118, 86, 40, 38, 'NUMBER OF UNIT/S:', 'ONE(1)', 'C');
        $this->drawField($pdf, 20, 91.5, 45, 131, 'DATE EXPIRED:', $this->formatDate($details['expiration_date']));
        $this->drawField($pdf, 20, 97, 45, 131, 'ROUTE OF OPERATION:', $franchise['route']);

        $pdf->SetFont('Arial', '', 10);
        $pdf->SetXY(20, 102.5);
        $pdf->Cell(176, 5, 'Grantee is hereby authorized to operate one (1) unit/s more particularly described below:');

        $vehicleDetails = [
            ['MAKE/TYPE:', mb_strtoupper($vehicle['make_type'] ?? '')],
            ['MOTOR NO:', $vehicle['motor_number'] ?? ''],
            ['CHASSIS NO.', $vehicle['chassis_number'] ?? ''],
            ['PLATE/MV FILE NO:', ($vehicle['plate_number'] ?? '') ?: ($vehicle['mv_file_no'] ?? '')],
        ];

        foreach ($vehicleDetails as $index => [$label, $value]) {
            $x = 20 + $index * 44;
            $pdf->SetFont('Arial', '', 10);
            $pdf->SetXY($x, 111);
            $pdf->Cell(44, 5, $label, 0, 0, 'C');
            $pdf->SetXY($x, 116.5);
            $this->drawValue($pdf, 44, 5, $value, 'B', 10, 'C');
        }

        $this->drawConditions($pdf);
        $this->drawApproval(
            $pdf,
            $this->formatDate($details['sp_resolution_approved_date']),
            $this->formatDate($details['entered_and_controlled_date']),
            $resolutionNumber,
        );

        $pdf->SetFont('Arial', '', 9);
        $pdf->SetXY(20, 262);
        $pdf->Cell(100, 4, 'Copy Furnished:');
        $pdf->SetXY(20, 266);
        $pdf->Cell(13, 4, 'Grantee:');
        $this->drawValue($pdf, 70, 4, $name, 'B', 9);
        $pdf->SetFont('Arial', '', 9);
        $pdf->SetXY(20, 270);
        $pdf->Cell(100, 4, "City Administrator's Office");
        $pdf->SetXY(123, 266);
        $pdf->Cell(15, 4, 'O.R. No.');
        $this->drawValue($pdf, 52, 4, $details['or_number'] ?? '', 'B', 9);

        return $pdf->Output('S');
    }

    /** @return array{number: string, name: string, address: string, route: string, vehicle: array<string, string|null>} */
    private function franchiseDetails(FranchiseTransaction $transaction): array
    {
        $franchise = $transaction->franchise;
        $transfer = $transaction->transfer_details;
        $recordDate = ($transaction->approved_at ?? today())->toDateString();
        $activeOnRecordDate = fn (Builder $period): Builder => $period->whereDate('started_at', '<=', $recordDate)
            ->where(fn (Builder $query): Builder => $query->whereNull('ended_at')->orWhereDate('ended_at', '>', $recordDate));

        $owner = $transfer['new_owner']
            ?? $transaction->amendment?->transfer?->newOwner
            ?? $transaction->renewal?->owner
            ?? $transaction->vehicleDetails?->owner
            ?? $franchise->ownerships()->onTimeline()->where($activeOnRecordDate)->with('owner')->latest('started_at')->latest('id')->first()?->owner;
        $vehicle = $transaction->substitution_details['new_vehicle']
            ?? $transaction->substitution?->newVehicle?->getAttributes()
            ?? $transaction->vehicleDetails?->vehicle_details
            ?? $transaction->vehicleDetails?->vehicle?->getAttributes()
            ?? $franchise->vehicleAssignments()->where($activeOnRecordDate)->with('vehicle')->latest('started_at')->latest('id')->first()?->vehicle?->getAttributes()
            ?? [];
        $middleName = rtrim(trim($owner['middle_name'] ?? ''), '.');

        return [
            'number' => $franchise->franchise_number,
            'name' => implode(' ', array_filter([
                $owner['first_name'] ?? null,
                $middleName === '' ? null : $middleName.'.',
                $owner['last_name'] ?? null,
                $owner['suffix'] ?? null,
            ])),
            'address' => $owner['address'] ?? '',
            'route' => $transfer['liner']['route'] ?? $franchise->liner?->route ?? '',
            'vehicle' => Arr::only($vehicle, ['make_type', 'motor_number', 'chassis_number', 'plate_number', 'mv_file_no']),
        ];
    }

    /** @return list<string> */
    private function transactionLabels(FranchiseTransaction $transaction): array
    {
        $type = $transaction->transaction_type;
        $transfer = $transaction->transfer_details !== null || $transaction->amendment?->transfer !== null;

        return array_keys(array_filter([
            'Franchise' => $type === TransactionType::Application->value,
            'Renewal' => in_array($type, TransactionType::RENEWAL_FILING_TYPES, true),
            'Transfer' => $transfer || in_array($type, TransactionType::TRANSFER_FILING_TYPES, true),
            'Amendment of Franchise' => in_array($type, TransactionType::AMENDMENT_FILING_TYPES, true)
                && $transaction->amendment?->amendment_type !== 'transfer_ownership',
            'Substitution of Unit' => $transaction->substitution !== null || in_array($type, TransactionType::SUBSTITUTION_FILING_TYPES, true),
        ]));
    }

    private function formatDate(string $date): string
    {
        return strtoupper(Carbon::parse($date)->format('F j, Y'));
    }

    /** @param list<string> $transactionTypes */
    private function drawHeader(FPDF $pdf, string $franchiseNumber, string $ttfoNumber, array $transactionTypes): void
    {
        $headerLines = [
            ['Republic of the Philippines', ''],
            ['LOCAL LEGISLATIVE DEPARTMENT', 'B'],
            ['TRICYCLE & TRISIKAD FRANCHISING OFFICE', 'B'],
            ['SP Building, City Hall', ''],
            ['Surigao City', 'I'],
        ];

        foreach ($headerLines as $index => [$text, $style]) {
            $pdf->SetFont('Arial', $style, 9.5);
            $pdf->SetXY(72, 4 + $index * 4.3);
            $pdf->Cell(70, 4.3, $text, 0, 0, 'C');
        }

        $pdf->SetFont('Arial', 'B', 15);
        $pdf->SetXY(20, 29);
        $pdf->Cell(170, 6, 'FRANCHISE CERTIFICATE', 0, 0, 'C');

        $pdf->SetDrawColor(37, 113, 176);
        $pdf->Rect(150, 35, 49, 14);
        $pdf->Rect(150.6, 35.6, 47.8, 12.8);
        $pdf->SetXY(150, 35);
        $this->drawValue($pdf, 49, 14, 'SC NO. '.$franchiseNumber, 'B', 17, 'C');
        $pdf->SetXY(150, 49.5);
        $this->drawValue($pdf, 49, 5, 'TTFO No. '.$ttfoNumber, '', 10, 'C');
        $pdf->SetDrawColor(0);
        $pdf->SetFont('Arial', '', 10);

        $labels = ['Franchise', 'Renewal', 'Transfer', 'Amendment of Franchise', 'Substitution of Unit'];
        $pdf->Rect(67, 39, 6.5, 25);

        foreach ($labels as $index => $label) {
            $y = 39 + $index * 5;
            $pdf->SetXY(20, $y);
            $pdf->Cell(47, 5, $label);

            if ($index > 0) {
                $pdf->Line(67, $y, 73.5, $y);
            }

            if (in_array($label, $transactionTypes, true)) {
                $pdf->Line(67, $y, 73.5, $y + 5);
                $pdf->Line(67, $y + 5, 73.5, $y);
            }
        }
    }

    private function drawField(FPDF $pdf, float $x, float $y, float $labelWidth, float $valueWidth, string $label, string $value, string $align = 'L'): void
    {
        $pdf->SetFont('Arial', '', 10);
        $pdf->SetXY($x, $y);
        $pdf->Cell($labelWidth, 5, $label);
        $this->drawValue($pdf, $valueWidth, 5, $value, 'B', 10, $align, 'B');
    }

    private function drawValue(FPDF $pdf, float $width, float $height, string $value, string $style, float $size, string $align = 'L', string $border = ''): void
    {
        $text = mb_convert_encoding(preg_replace('/\s+/u', ' ', $value), 'Windows-1252', 'UTF-8');
        $pdf->SetFont('Arial', $style, $size);
        $textWidth = $pdf->GetStringWidth($text);

        if ($textWidth > $width - 2) {
            $pdf->SetFontSize($size * ($width - 2) / $textWidth);
        }

        $pdf->Cell($width, $height, $text, $border, 0, $align);
    }

    private function drawConditions(FPDF $pdf): void
    {
        $conditions = [
            'Grantee shall comply with the existing laws, rules and regulations prescribed by the DOTr and the Sangguniang Panlungsod.',
            'The unit shall be registered with Land Transportation Office Agency of Surigao City in accordance with the prescribed rules and regulations.',
            'This unit shall be painted ________________.',
            'This authority shall be valid for 3 years from the date hereof.',
            "Copy of the original authority issue to the Grantee shall be furnished the local Land Transportation Office of the Sangguniang Panlungsod and the City Mayor's Office.",
            "Xerox copy this authority shall be at all times displayed at the Grantee's unit.",
            'Any alteration, addition or deletion not otherwise authorized will invalidate this document.',
            'Grantee shall charge only the authorized rates as prescribed by ordinance of the Sangguniang Panlungsod.',
            'Failure of Grantee to comply with any of the conditions set forth herein shall be sufficient cause for the revocation or suspension in whole or in part of the authority herein granted.',
        ];

        $pdf->SetFont('Arial', '', 8);
        $pdf->SetXY(19, 125);
        $pdf->Cell(177, 4, 'Subject to the following conditions:', 0, 1);
        $pdf->SetY(132);

        foreach ($conditions as $index => $condition) {
            $pdf->SetX(25);
            $pdf->Cell(7, 3.5, ($index + 1).')');
            $pdf->MultiCell(164, 3.5, $condition, 0, 'L');
        }
    }

    private function drawApproval(FPDF $pdf, string $approvalDate, string $controlledDate, string $resolutionNumber): void
    {
        $pdf->SetFont('Arial', 'B', 10);
        $pdf->SetXY(20, 177);
        $pdf->Cell(100, 5, 'ENTERED AND CONTROLLED');
        $pdf->SetFont('Arial', '', 10);
        $pdf->SetXY(20, 182);
        $pdf->Cell(12, 5, 'this');
        $pdf->SetFont('Arial', 'U', 10);
        $pdf->Cell(60, 5, $controlledDate);

        $pdf->SetFont('Arial', '', 10);
        $pdf->SetXY(20, 200);
        $this->drawValue($pdf, 99, 5, 'Approved Per SP Resolution No. '.$resolutionNumber, '', 10);
        $pdf->SetXY(20, 205);
        $pdf->Cell(12, 5, 'Dated:');
        $pdf->SetFont('Arial', 'U', 10);
        $pdf->Cell(60, 5, $approvalDate);

        $this->drawSignatory($pdf, 119, 200, 'ATTY. LEX JOSHUA ANDREW U. SILVOSA', 'TTFO HEAD (OIC)');
        $this->drawSignatory($pdf, 25, 235, 'ALFONSO S. CASURRA', 'CITY VICE MAYOR');
        $this->drawSignatory($pdf, 119, 235, 'PABLO YVES L. DUMLAO II', 'CITY MAYOR');
    }

    private function drawSignatory(FPDF $pdf, float $x, float $y, string $name, string $title): void
    {
        $pdf->SetFont('Arial', 'B', 9.5);
        $pdf->SetXY($x, $y);
        $pdf->Cell(79, 4.5, $name, 0, 0, 'C');
        $pdf->SetFont('Arial', '', 9);
        $pdf->SetXY($x, $y + 4.5);
        $pdf->Cell(79, 4.5, $title, 0, 0, 'C');
    }
}
