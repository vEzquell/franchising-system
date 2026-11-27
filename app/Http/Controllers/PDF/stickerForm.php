<?php

namespace App\Http\Controllers\PDF;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use FPDF;

class stickerForm extends Controller
{
    public function generateSF()
    {
        $pdf = new FPDF('P', 'mm', [215.9, 330.2]);

        $pdf->AddPage();

        $logo = public_path('assets/sc_logo.png');
        $footer = public_path('assets/footer.png');

        $pdf->AddFont('PoppinsExtraBold', '', 'Poppins-ExtraBold.json', resource_path('fonts'));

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

        // -----------------------------------------------------------


        $pdf->setFont('Arial', 'B', 12);
        $pdf->SetXY(88, 40);
        $pdf->Cell(0, 9, "APPLICATION FORM");

        $pdf->Rect(20, 48, 175, 10);
        $pdf->setFont('PoppinsExtraBold', '', 18);
        $pdf->SetXY(96, 49);
        $pdf->Cell(0, 9, "STICKER", 0, 1);

        $pdf->SetFillColor(0, 70, 3);
        $pdf->Rect(20, 59, 175, 10, 'F');

        $pdf->setTextColor(255, 255, 255);
        $pdf->setFont('Arial', 'B', 13);
        $pdf->setXY(85, 60);
        $pdf->Cell(0, 9, "Personal Information");

        $pdf->SetFillColor(255, 255, 255);
        $pdf->SetTextColor(0, 0, 0);

        $pdf->Rect(20, 70, 50, 10);
        $pdf->Rect(70, 70, 125, 10);

        $pdf->setFont('Arial', 'B', 12);
        $pdf->setXY(22, 71);
        $pdf->Cell(0, 9, "Name of Applicant:", 0, 1);

        $franchise_owner = "Test D. Example";
        $pdf->setFont('Arial', '', 12);
        $pdf->setXY(73, 71);
        $pdf->Cell(0, 9, $franchise_owner, 0, 1);


        $pdf->Rect(20, 81, 50, 10);
        $pdf->Rect(70, 81, 125, 10);

        $pdf->setFont('Arial', 'B', 12);
        $pdf->setXY(22, 82);
        $pdf->Cell(0, 9, "Address:", 0, 1);

        $address = "Test D. Example";
        $pdf->setFont('Arial', '', 12);
        $pdf->setXY(73, 82);
        $pdf->Cell(0, 9, $address, 0, 1);

        $pdf->Rect(20, 92, 50, 10);
        $pdf->Rect(70, 92, 60, 10);
        $pdf->Rect(130, 92, 25, 10);
        $pdf->Rect(155, 92, 40, 10);

        $pdf->setFont('Arial', 'B', 12);
        $pdf->setXY(22, 93);
        $pdf->Cell(0, 9, "Contact:", 0, 1);

        $contact = "09098765656";
        $date = "11/26/2026";

        $pdf->setFont('Arial', '', 12);
        $pdf->setXY(73, 93);
        $pdf->Cell(0, 9, $contact, 0, 1);

        $pdf->setFont('Arial', 'B', 12);
        $pdf->setXY(133, 93);
        $pdf->Cell(0, 9, "Date:", 0, 1);

        $pdf->setFont('Arial', '', 12);
        $pdf->setXY(157, 93);
        $pdf->Cell(0, 9, $date, 0, 1);

        $pdf->setFillColor(0, 70, 3);
        $pdf->Rect(20, 103, 175, 11, 'F');

        $pdf->setTextColor(255, 255, 255);
        $pdf->setXY(84, 104);
        $pdf->setFont('Arial', 'B', 13);
        $pdf->Cell(0, 9, "Franchise Information", 0, 1);

        $pdf->setFillColor(255, 255, 255);
        $pdf->setTextColor(0, 0, 0);

        $pdf->Rect(20, 115, 65, 10);
        $pdf->Rect(85, 115, 110, 10);

        $pdf->setFont('Arial', 'B', 12);
        $pdf->setXY(23, 116);
        $pdf->Cell(0, 9, "MTOP Number:", 0, 1);

        $franchise_number = "0001";

        $pdf->setFont('Arial', '', 12);
        $pdf->setXY(88, 116);
        $pdf->Cell(0, 9, $franchise_number, 0, 1);

        $pdf->Rect(20, 126, 65, 10);
        $pdf->Rect(85, 126, 110, 10);

        $pdf->setFont('Arial', 'B', 12);
        $pdf->setXY(23, 127);
        $pdf->Cell(0, 9, "Plate Number:", 0, 1);

        $plate_number = "1501-37462";

        $pdf->setFont('Arial', '', 12);
        $pdf->setXY(88, 127);
        $pdf->Cell(0, 9, $plate_number, 0, 1);

        $pdf->Rect(20, 137, 65, 10);
        $pdf->Rect(85, 137, 110, 10);

        $pdf->setFont('Arial', 'B', 12);
        $pdf->setXY(23, 138);
        $pdf->Cell(0, 9, "Route of Operation:", 0, 1);

        $liners = "Lipata Liner";

        $pdf->setFont('Arial', '', 12);
        $pdf->setXY(88, 138);
        $pdf->Cell(0, 9, $liners, 0, 1);

        $pdf->Rect(20, 148, 65, 10);
        $pdf->Rect(85, 148, 110, 10);

        $pdf->setFont('Arial', 'B', 12);
        $pdf->setXY(23, 149);
        $pdf->Cell(0, 9, "Make/Model:", 0, 1);

        $model = "kawasaki";

        $pdf->setFont('Arial', '', 12);
        $pdf->setXY(88, 149);
        $pdf->Cell(0, 9, $model, 0, 1);

        $pdf->Rect(20, 159, 65, 10);
        $pdf->Rect(85, 159, 110, 10);

        $pdf->setFont('Arial', 'B', 12);
        $pdf->setXY(23, 160);
        $pdf->Cell(0, 9, "Engine Number:", 0, 1);

        $engine_number = "BCC175";

        $pdf->setFont('Arial', '', 12);
        $pdf->setXY(88, 160);
        $pdf->Cell(0, 9, $engine_number, 0, 1);

        $pdf->Rect(20, 170, 65, 10);
        $pdf->Rect(85, 170, 110, 10);

        $pdf->setFont('Arial', 'B', 12);
        $pdf->setXY(23, 171);
        $pdf->Cell(0, 9, "Chassis Number:", 0, 1);

        $chassis = "BC175";

        $pdf->setFont('Arial', '', 12);
        $pdf->setXY(88, 171);
        $pdf->Cell(0, 9, $chassis, 0, 1);

        $pdf->Rect(20, 181, 65, 10);
        $pdf->Rect(85, 181, 110, 10);

        $pdf->setFont('Arial', 'B', 11);
        $pdf->setXY(23, 182);
        $pdf->Cell(0, 9, "Franchise Expiration Date:", 0, 1);

        $expiration_date = "02-02-2027"; //base on the franchise expiration date

        $pdf->setFont('Arial', '', 12);
        $pdf->setXY(88, 182);
        $pdf->Cell(0, 9, $expiration_date, 0, 1);

        $pdf->SetFillColor(0, 70, 3);
        $pdf->Rect(20, 192, 175, 10, 'F');

        $pdf->setTextColor(255, 255, 255);
        $pdf->setFont('Arial', 'B', 13);
        $pdf->setXY(90, 193);
        $pdf->Cell(0, 9, "DECLARATION");

        $pdf->setTextColor(0, 0, 0);

        $pdf->SetFont('Arial', '', 12);
        $pdf->SetXY(20, 205);

        $paragraph = "I, the undersigned, herby declare that the information provided above is true and correct. I understand that any misrepresentation may lead to denial of my application";

        $pdf->MultiCell(175, 6, $paragraph, 0, 'J');

        $pdf->Line(120, 240, 195, 240);

        $pdf->SetFont('Arial', '', 13);
        $pdf->SetXY(135, 240);
        $pdf->Cell(0, 9, "Signature of Applicant", 0, 1);

        $pdf->Line(120, 270, 195, 270);
        $pdf->SetXY(152, 270);
        $pdf->Cell(0, 9, "Date", 0, 1);

        // -----------------------------------------------------------

        $pdf->Image($footer, 0, 311, 220, 19);

        return response($pdf->Output('S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="application.pdf"',
        ]);
    }
}
