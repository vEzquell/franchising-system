<?php

namespace App\Services\Admin;

use FPDF;
use RuntimeException;
use XMLWriter;
use ZipArchive;

class TransactionReportExport
{
    private const SHEET_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    /** @param iterable<list<int|string>> $rows */
    public function excel(iterable $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'transaction-report-');
        if ($path === false) {
            throw new RuntimeException('Unable to prepare the report download.');
        }

        try {
            $archive = new ZipArchive;
            if ($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Unable to create the spreadsheet.');
            }

            $parts = [
                '[Content_Types].xml' => <<<'XML'
                    <Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
                        <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
                        <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
                        <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
                    </Types>
                    XML,
                '_rels/.rels' => <<<'XML'
                    <Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
                        <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
                    </Relationships>
                    XML,
                'xl/workbook.xml' => <<<'XML'
                    <workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
                        <sheets><sheet name="Transactions" sheetId="1" r:id="rId1"/></sheets>
                    </workbook>
                    XML,
                'xl/_rels/workbook.xml.rels' => <<<'XML'
                    <Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
                        <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
                    </Relationships>
                    XML,
                'xl/worksheets/sheet1.xml' => $this->worksheet($rows),
            ];

            foreach ($parts as $name => $content) {
                if (! $archive->addFromString($name, $content)) {
                    throw new RuntimeException('Unable to write the spreadsheet.');
                }
            }
            if (! $archive->close()) {
                throw new RuntimeException('Unable to finish the spreadsheet.');
            }

            return $path;
        } catch (\Throwable $exception) {
            unset($archive);
            if (is_file($path)) {
                unlink($path);
            }

            throw $exception;
        }
    }

    /** @param iterable<list<int|string>> $rows */
    private function worksheet(iterable $rows): string
    {
        $sheet = new XMLWriter;
        $sheet->openMemory();
        $sheet->startDocument('1.0', 'UTF-8');
        $sheet->startElementNS(null, 'worksheet', self::SHEET_NS);
        $sheet->startElement('cols');
        foreach ([8, 32, 16, 18, 18, 23, 62] as $index => $width) {
            $sheet->startElement('col');
            $sheet->writeAttribute('min', (string) ($index + 1));
            $sheet->writeAttribute('max', (string) ($index + 1));
            $sheet->writeAttribute('width', (string) $width);
            $sheet->writeAttribute('customWidth', '1');
            $sheet->endElement();
        }
        $sheet->endElement();
        $sheet->startElement('sheetData');
        $this->worksheetRow($sheet, TransactionReport::HEADINGS);
        foreach ($rows as $row) {
            $this->worksheetRow($sheet, $row);
        }
        $sheet->endDocument();

        return $sheet->outputMemory();
    }

    /** @param list<int|string> $row */
    private function worksheetRow(XMLWriter $sheet, array $row): void
    {
        $sheet->startElement('row');
        foreach ($row as $value) {
            $sheet->startElement('c');
            if (is_int($value)) {
                $sheet->writeElement('v', (string) $value);
            } else {
                $sheet->writeAttribute('t', 'inlineStr');
                $sheet->startElement('is');
                $sheet->startElement('t');
                $sheet->writeAttribute('xml:space', 'preserve');
                $sheet->text(preg_replace('/[^\x{0009}\x{000A}\x{000D}\x{0020}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? '');
                $sheet->endElement();
                $sheet->endElement();
            }
            $sheet->endElement();
        }
        $sheet->endElement();
    }

    /** @param iterable<list<int|string>> $rows */
    public function pdf(string $title, string $subtitle, iterable $rows): string
    {
        $pdf = new FPDF('L', 'mm', 'A4');
        $pdf->SetAutoPageBreak(false);
        $widths = [12, 49, 30, 31, 30, 47, 78];
        $this->pdfPage($pdf, $title, $subtitle, $widths);

        foreach ($rows as $row) {
            $columns = [];
            foreach ($row as $index => $value) {
                $columns[] = $this->pdfLines($pdf, (string) $value, $widths[$index] - 4);
            }
            $lineCount = max(array_map(count(...), $columns));
            if ($pdf->GetY() + $lineCount * 4 + 2 > 198 && $pdf->GetY() > 35) {
                $this->pdfPage($pdf, $title, $subtitle, $widths);
            }

            for ($offset = 0; $offset < $lineCount;) {
                $lines = min($lineCount - $offset, (int) floor((196 - $pdf->GetY()) / 4));
                if ($lines < 1) {
                    $this->pdfPage($pdf, $title, $subtitle, $widths);

                    continue;
                }
                $height = $lines * 4 + 2;
                $x = 10;
                $y = $pdf->GetY();
                foreach ($columns as $index => $column) {
                    $pdf->Rect($x, $y, $widths[$index], $height);
                    $pdf->SetXY($x + 1, $y + 1);
                    $pdf->MultiCell($widths[$index] - 2, 4, implode("\n", array_slice($column, $offset, $lines)));
                    $x += $widths[$index];
                }
                $pdf->SetXY(10, $y + $height);
                $offset += $lines;
            }
        }

        return $pdf->Output('S');
    }

    /** @param list<int> $widths */
    private function pdfPage(FPDF $pdf, string $title, string $subtitle, array $widths): void
    {
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', 'B', 15);
        $pdf->Cell(0, 8, $this->pdfText($title), ln: 1);
        $pdf->SetFont('Helvetica', '', 9);
        $pdf->Cell(0, 7, $this->pdfText($subtitle), ln: 1);
        $pdf->SetFillColor(227, 242, 253);
        $pdf->SetDrawColor(180, 195, 211);
        $pdf->SetFont('Helvetica', 'B', 9);
        foreach (TransactionReport::HEADINGS as $index => $label) {
            $pdf->Cell($widths[$index], 8, $label, 1, 0, 'L', true);
        }
        $pdf->Ln();
        $pdf->SetFont('Helvetica', '', 9);
    }

    /** @return list<string> */
    private function pdfLines(FPDF $pdf, string $text, int $width): array
    {
        $lines = [];
        foreach (explode("\n", $this->pdfText($text)) as $paragraph) {
            $line = '';
            foreach (str_split($paragraph) as $character) {
                if ($line !== '' && $pdf->GetStringWidth($line.$character) > $width) {
                    $space = strrpos($line, ' ');
                    if ($space === false) {
                        $lines[] = $line;
                        $line = '';
                    } else {
                        $lines[] = substr($line, 0, $space);
                        $line = substr($line, $space + 1);
                    }
                }
                $line .= $character;
            }
            $lines[] = $line;
        }

        return $lines;
    }

    private function pdfText(string $text): string
    {
        $encoded = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $text));

        return $encoded === false ? '' : $encoded;
    }
}
