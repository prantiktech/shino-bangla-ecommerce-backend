<?php

namespace App\Services\Reports;

use App\Services\Money\Money;
use App\Services\Orders\InvoiceRenderer;
use Mpdf\Mpdf;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

/**
 * Turns a built report into a file staff can take away.
 *
 * Money is written as **taka**, not poisha: a spreadsheet is read by a person
 * and opened in Excel, and 236000 where ৳2,360 is meant causes arguments. The
 * API keeps poisha; only what leaves in a file is converted.
 *
 * PDF goes through mPDF for the same reason invoices do - the shop's reports
 * have Bangla product names in them.
 *
 * @see InvoiceRenderer for the same reasoning applied to invoices
 */
class ReportWriter
{
    /**
     * @param  array<string, mixed>  $report
     * @return int the number of rows written
     */
    public function write(array $report, string $format, string $path): int
    {
        return $format === 'pdf'
            ? $this->pdf($report, $path)
            : $this->spreadsheet($report, $format, $path);
    }

    /**
     * @param  array<string, mixed>  $report
     */
    protected function spreadsheet(array $report, string $format, string $path): int
    {
        $writer = $format === 'csv' ? new CsvWriter : new XlsxWriter;
        $writer->openToFile($path);

        /** @var list<array{key: string, label: string, type: string}> $columns */
        $columns = $report['columns'];

        $writer->addRow(Row::fromValues(array_column($columns, 'label')));

        $count = 0;

        /** @var list<array<string, mixed>> $rows */
        $rows = $report['rows'];

        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($this->cells($columns, $row)));
            $count++;
        }

        if ($report['totals'] !== []) {
            $writer->addRow(Row::fromValues($this->totalsRow($columns, $report['totals'])));
        }

        $writer->close();

        return $count;
    }

    /**
     * @param  array<string, mixed>  $report
     */
    protected function pdf(array $report, string $path): int
    {
        /** @var list<array{key: string, label: string, type: string}> $columns */
        $columns = $report['columns'];

        /** @var list<array<string, mixed>> $rows */
        $rows = $report['rows'];

        $pdf = new Mpdf([
            'mode' => 'UTF-8',
            'format' => count($columns) > 7 ? 'A4-L' : 'A4',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'tempDir' => storage_path('app/mpdf'),
        ]);

        $head = implode('', array_map(
            static fn (array $column): string => '<th>'.e($column['label']).'</th>',
            $columns,
        ));

        $body = '';

        foreach ($rows as $row) {
            $body .= '<tr>'.implode('', array_map(
                fn (array $column): string => '<td>'.e((string) $this->cell($column, $row)).'</td>',
                $columns,
            )).'</tr>';
        }

        $range = $report['range']['from'] === null
            ? ''
            : '<p class="muted">'.e((string) $report['range']['from']).' to '.e((string) $report['range']['to']).'</p>';

        $pdf->WriteHTML(
            '<style>body{font-size:9pt}table{width:100%;border-collapse:collapse}'
            .'th{text-align:left;border-bottom:1px solid #444;padding:2mm 1mm}'
            .'td{border-bottom:0.2mm solid #ddd;padding:1.5mm 1mm}.muted{color:#666}</style>'
            .'<h2>'.e((string) $report['label']).'</h2>'.$range
            ."<table><thead><tr>{$head}</tr></thead><tbody>{$body}</tbody></table>",
        );

        $pdf->Output($path, 'F');

        return count($rows);
    }

    /**
     * @param  list<array{key: string, label: string, type: string}>  $columns
     * @param  array<string, mixed>  $row
     * @return list<mixed>
     */
    protected function cells(array $columns, array $row): array
    {
        return array_map(fn (array $column): mixed => $this->cell($column, $row), $columns);
    }

    /**
     * @param  array{key: string, label: string, type: string}  $column
     * @param  array<string, mixed>  $row
     */
    protected function cell(array $column, array $row): mixed
    {
        $value = $row[$column['key']] ?? null;

        if ($column['type'] === 'money' && is_int($value)) {
            return Money::toTaka($value);
        }

        return $value;
    }

    /**
     * @param  list<array{key: string, label: string, type: string}>  $columns
     * @param  array<string, mixed>  $totals
     * @return list<mixed>
     */
    protected function totalsRow(array $columns, array $totals): array
    {
        $cells = [];

        foreach ($columns as $index => $column) {
            if ($index === 0) {
                $cells[] = 'Total';

                continue;
            }

            $value = $totals[$column['key']] ?? null;

            $cells[] = $column['type'] === 'money' && is_int($value) ? Money::toTaka($value) : $value;
        }

        return $cells;
    }
}
