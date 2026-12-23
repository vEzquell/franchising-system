<?php

namespace App\Services\Admin;

use FPDF;
use RuntimeException;
use XMLWriter;
use ZipArchive;

class TransactionReportExport
{
    private const SHEET_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const RELATIONSHIP_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const COLUMN_WIDTHS = [8, 32, 16, 18, 18, 23, 62];

    /** @param iterable<list<int|string>> $rows */
    public function excel(iterable $rows): string
    {
        return $this->workbook([['label' => 'Transactions', 'rows' => $rows]], false);
    }

    public function allTypesExcel(TransactionReport $report, string $status): string
    {
        $sheets = [];
        foreach ($report->types() as $type) {
            $sheets[] = ['label' => $type['label'], 'rows' => $report->workbookRows($type['value'], $status)];
        }

        return $this->workbook($sheets, true);
    }

    /** @param list<array{label: string, rows: iterable<list<int|string>>}> $sheets */
    private function workbook(array $sheets, bool $withSummary): string
    {
        $path = tempnam(sys_get_temp_dir(), 'transaction-report-');
        if ($path === false) {
            throw new RuntimeException('Unable to prepare the report download.');
        }

        $worksheetPaths = [];
        try {
            $archive = new ZipArchive;
            if ($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Unable to create the spreadsheet.');
            }

            $names = $withSummary ? ['Summary'] : [];
            $usedNames = ['summary' => true, 'history' => true];
            $summary = [];
            foreach ($sheets as $entry) {
                $names[] = $this->sheetName($entry['label'], $usedNames);
                $count = $this->worksheet($archive, count($names), TransactionReport::HEADINGS, self::COLUMN_WIDTHS, $entry['rows'], $worksheetPaths);
                if ($withSummary) {
                    $summary[] = [$entry['label'], $count];
                }
            }
            if ($withSummary) {
                $summary[] = ['Total', array_sum(array_column($summary, 1))];
                $this->worksheet($archive, 1, ['Transaction type', 'Total'], [68, 15], $summary, $worksheetPaths);
            }

            $sheetTypes = '';
            $sheetElements = '';
            $sheetRelationships = '<Relationship Id="rIdStyles" Type="'.self::RELATIONSHIP_NS.'/styles" Target="styles.xml"/>';
            foreach ($names as $index => $name) {
                $number = $index + 1;
                $escaped = htmlspecialchars($name, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
                $sheetTypes .= '<Override PartName="/xl/worksheets/sheet'.$number.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
                $sheetElements .= '<sheet name="'.$escaped.'" sheetId="'.$number.'" r:id="rId'.$number.'"/>';
                $sheetRelationships .= '<Relationship Id="rId'.$number.'" Type="'.self::RELATIONSHIP_NS.'/worksheet" Target="worksheets/sheet'.$number.'.xml"/>';
            }

            $parts = [
                '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                    .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                    .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                    .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                    .$sheetTypes.'</Types>',
                '_rels/.rels' => <<<'XML'
                    <Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
                        <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
                    </Relationships>
                    XML,
                'xl/workbook.xml' => '<workbook xmlns="'.self::SHEET_NS.'" xmlns:r="'.self::RELATIONSHIP_NS.'"><sheets>'.$sheetElements.'</sheets></workbook>',
                'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$sheetRelationships.'</Relationships>',
                'xl/styles.xml' => <<<'XML'
                    <styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
                        <fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>
                        <fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>
                        <borders count="2">
                            <border><left/><right/><top/><bottom/><diagonal/></border>
                            <border>
                                <left style="thin"><color rgb="FF808080"/></left>
                                <right style="thin"><color rgb="FF808080"/></right>
                                <top style="thin"><color rgb="FF808080"/></top>
                                <bottom style="thin"><color rgb="FF808080"/></bottom>
                                <diagonal/>
                            </border>
                        </borders>
                        <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
                        <cellXfs count="2">
                            <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
                            <xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"/>
                        </cellXfs>
                        <cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>
                    </styleSheet>
                    XML,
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
        } finally {
            foreach ($worksheetPaths as $worksheetPath) {
                unlink($worksheetPath);
            }
        }
    }

    /** @param array<string, true> $usedNames */
    private function sheetName(string $label, array &$usedNames): string
    {
        $label = preg_replace('/[\x00-\x1F\[\]:*?\/\\\\]/u', ' ', $label) ?? '';
        $label = trim($label, " '") ?: 'Transactions';
        $name = rtrim(mb_strimwidth($label, 0, 31), " '");
        for ($number = 2; isset($usedNames[mb_strtolower($name)]); $number++) {
            $suffix = ' ('.$number.')';
            $name = rtrim(mb_strimwidth($label, 0, 31 - strlen($suffix)), " '").$suffix;
        }
        $usedNames[mb_strtolower($name)] = true;

        return $name;
    }

    /**
     * @param  list<string>  $headings
     * @param  list<int>  $widths
     * @param  iterable<list<int|string>>  $rows
     * @param  list<string>  $worksheetPaths
     */
    private function worksheet(ZipArchive $archive, int $number, array $headings, array $widths, iterable $rows, array &$worksheetPaths): int
    {
        $path = tempnam(sys_get_temp_dir(), 'transaction-sheet-');
        if ($path === false) {
            throw new RuntimeException('Unable to prepare a worksheet.');
        }
        $worksheetPaths[] = $path;
        $sheet = new XMLWriter;
        if (! $sheet->openUri($path)) {
            throw new RuntimeException('Unable to open a worksheet.');
        }
        $sheet->startDocument('1.0', 'UTF-8');
        $sheet->startElementNS(null, 'worksheet', self::SHEET_NS);
        $sheet->startElement('cols');
        foreach ($widths as $index => $width) {
            $sheet->startElement('col');
            $sheet->writeAttribute('min', (string) ($index + 1));
            $sheet->writeAttribute('max', (string) ($index + 1));
            $sheet->writeAttribute('width', (string) $width);
            $sheet->writeAttribute('customWidth', '1');
            $sheet->endElement();
        }
        $sheet->endElement();
        $sheet->startElement('sheetData');
        $this->worksheetRow($sheet, $headings);
        $count = 0;
        foreach ($rows as $row) {
            $this->worksheetRow($sheet, $row);
            $count++;
        }
        $sheet->endDocument();
        $sheet->flush();
        unset($sheet);
        if (! $archive->addFile($path, 'xl/worksheets/sheet'.$number.'.xml')) {
            throw new RuntimeException('Unable to write the worksheet.');
        }

        return $count;
    }

    /** @param list<int|string> $row */
    private function worksheetRow(XMLWriter $sheet, array $row): void
    {
        $sheet->startElement('row');
        foreach ($row as $value) {
            $sheet->startElement('c');
            $sheet->writeAttribute('s', '1');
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
