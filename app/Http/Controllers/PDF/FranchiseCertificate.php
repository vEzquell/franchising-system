<?php

namespace App\Http\Controllers\PDF;

use App\Http\Controllers\Controller;
use FPDF;

class FranchiseCertificate extends Controller
{
    public function franchise()
    {
        // A4
        $pdf = new FPDF('P', 'mm', [210, 297]);

        $pdf->AddPage();

        $logo = public_path('assets/sc_logo.png');
        $footer = public_path('assets/footer.png');

        $pdf->Image(
            public_path('assets/watermark.png'),
            7,
            57,
            200,
            200.2
        );

        $pdf->Image($logo, 50, 10, 25, 25);
        $pdf->setFont('Arial', '', 12);
        $pdf->SetXY(105, 10);
        $pdf->Cell(0, 9, 'Republic of the Philippines', 0, 1);

        $pdf->setFont('Arial', 'B', 12);
        $pdf->SetXY(80, 15);
        $pdf->Cell(0, 10, 'TRICYCLE FRANCHISING & REGULATORY OFFICE', 0, 1);

        $pdf->setFont('Arial', '', 12);
        $pdf->SetXY(111, 20);
        $pdf->Cell(0, 9, 'City Hall Compound', 0, 1);

        $pdf->setFont('Arial', '', 12);
        $pdf->SetXY(119, 25);
        $pdf->Cell(0, 9, 'Surigao City', 0, 1);

        $pdf->Image($footer, 0, 278, 210, 19);

        return response($pdf->Output('S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="application.pdf"',
        ]);
    }
}
