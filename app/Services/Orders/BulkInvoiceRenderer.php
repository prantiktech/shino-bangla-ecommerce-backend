<?php

namespace App\Services\Orders;

use App\Enums\SettingKey;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Money\Money;
use Illuminate\Support\Carbon;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;

/**
 * Many orders' invoices in one PDF, packed onto A4 pages to save paper.
 *
 * Each invoice is a compact version of the single-order one: the same facts in
 * smaller type. They are stacked down the page, separated by a dashed cutting
 * line, and **an invoice is never split across two pages**: when the next one
 * does not fit in the space left, it starts the next page instead. Only an
 * invoice taller than a whole page (dozens of items) runs over, since it could
 * not fit anywhere.
 *
 * mPDF cannot say how tall a piece of HTML will be before writing it, so each
 * invoice is first written onto a scratch document with the same page set-up
 * and measured there, and then placed on the real one.
 */
class BulkInvoiceRenderer extends InvoiceRenderer
{
    /**
     * Spare room, in millimetres, kept when deciding whether an invoice fits,
     * so rounding can never push its last line onto the next page.
     */
    protected const FIT_ALLOWANCE_MM = 2.0;

    protected const CUTTING_LINE = '<div class="cut"></div>';

    /**
     * The page each order's invoice starts and ends on, from the last render,
     * keyed by order number.
     *
     * @var array<string, array{start: int, end: int}>
     */
    protected array $placements = [];

    /**
     * The invoices as PDF bytes, in the order given.
     *
     * @param  iterable<Order>  $orders
     */
    public function renderMany(iterable $orders): string
    {
        $pdf = new Mpdf($this->documentConfig());
        $scratch = new Mpdf($this->documentConfig());

        $pdf->SetTitle('Invoices');
        $pdf->SetAuthor((string) $this->settings->string(SettingKey::StoreName));

        foreach ([$pdf, $scratch] as $document) {
            $document->WriteHTML($this->compactStyles(), HTMLParserMode::HEADER_CSS);
        }

        $lineHeight = $this->measure($scratch, self::CUTTING_LINE) ?? 0.0;
        $this->placements = [];
        $pdf->AddPage();
        $pageIsEmpty = true;

        foreach ($orders as $order) {
            $order->loadMissing('items');
            $html = $this->compactHtml($order);

            if (! $pageIsEmpty) {
                $height = $this->measure($scratch, $html);
                $spaceLeft = $pdf->h - $pdf->bMargin - $pdf->y;

                if ($height === null || $lineHeight + $height + self::FIT_ALLOWANCE_MM > $spaceLeft) {
                    $pdf->AddPage();
                } else {
                    $pdf->WriteHTML(self::CUTTING_LINE, HTMLParserMode::HTML_BODY);
                }
            }

            $start = $pdf->page;
            $pdf->WriteHTML($html, HTMLParserMode::HTML_BODY);
            $this->placements[$order->number] = ['start' => $start, 'end' => $pdf->page];
            $pageIsEmpty = false;
        }

        return (string) $pdf->Output('', 'S');
    }

    /**
     * The single invoice's set-up with narrower margins: on a sheet of
     * several invoices, every millimetre is room for another one.
     *
     * @return array<string, mixed>
     */
    protected function documentConfig(): array
    {
        return [
            ...parent::documentConfig(),
            'margin_top' => 8,
            'margin_bottom' => 8,
            'margin_left' => 10,
            'margin_right' => 10,
        ];
    }

    public function filenameFor(int $count): string
    {
        return 'invoices-'.Carbon::now()->format('Y-m-d').'-'.$count.'-'.($count === 1 ? 'order' : 'orders').'.pdf';
    }

    /**
     * The page each order's invoice started and ended on in the last render.
     *
     * @return array<string, array{start: int, end: int}>
     */
    public function placements(): array
    {
        return $this->placements;
    }

    /**
     * How tall `$html` comes out, in millimetres, written at the top of a fresh
     * page of the scratch document; null when it does not fit on one page.
     */
    protected function measure(Mpdf $scratch, string $html): ?float
    {
        $scratch->AddPage();
        $page = $scratch->page;
        $top = $scratch->y;

        $scratch->WriteHTML($html, HTMLParserMode::HTML_BODY);

        return $scratch->page === $page ? $scratch->y - $top : null;
    }

    protected function compactStyles(): string
    {
        return <<<'CSS'
            body { font-size: 8pt; color: #1a1a1a; }
            .muted { color: #666; }
            table { width: 100%; border-collapse: collapse; }
            .head td { vertical-align: top; padding: 0; }
            .store { font-size: 10.5pt; font-weight: bold; }
            .title { font-size: 9pt; font-weight: bold; }
            .barcode { margin: 0; padding: 0; }
            .parties td { vertical-align: top; padding: 1mm 0 0.8mm; }
            .items th { text-align: left; border-bottom: 0.3mm solid #444; padding: 0.5mm 1mm; font-size: 7.5pt; }
            .items td { border-bottom: 0.2mm solid #ddd; padding: 0.5mm 1mm; vertical-align: top; }
            .right { text-align: right; }
            .items th.right, .items td.right { text-align: right; }
            .totals td { padding: 0.2mm 1mm; }
            .grand { font-weight: bold; border-top: 0.3mm solid #444; }
            .sign { font-weight: normal; }
            .note { font-size: 7pt; vertical-align: bottom; padding-bottom: 0.5mm; }
            .cut { border-top: 0.3mm dashed #888; margin: 3mm 0; height: 0; }
            CSS;
    }

    /**
     * One order's invoice, small: everything the full invoice says, except
     * the per-line VAT column (VAT is still summed per rate in the totals)
     * and a "Billed to" that merely repeats the delivery address.
     */
    protected function compactHtml(Order $order): string
    {
        $store = e((string) $this->settings->string(SettingKey::StoreName));
        $storeAddress = e(trim((string) preg_replace('/\s*\R\s*/', ', ', (string) $this->settings->string(SettingKey::StoreAddress))));
        $storePhone = e((string) $this->settings->string(SettingKey::StorePhone));
        $storeLine = implode(' · ', array_filter([$storeAddress, $storePhone], static fn (string $part): bool => $part !== ''));
        $logo = $this->settings->string(SettingKey::InvoiceLogoUrl) ?? $this->settings->string(SettingKey::LogoUrl);
        $logoTag = $logo === null ? '' : '<img src="'.e($logo).'" style="height: 7mm; vertical-align: middle;"> ';

        return <<<HTML
            <div class="invoice">
                <table class="head">
                    <tr>
                        <td width="62%">
                            {$logoTag}<span class="store">{$store}</span>
                            <div class="muted">{$storeLine}</div>
                            <div><span class="title">Invoice</span> · Order <strong>{$order->number}</strong> · {$order->placed_at->format('j M Y')} · <span class="muted">{$this->paymentLabel($order)}</span></div>
                        </td>
                        <td width="38%" class="right">{$this->barcode($order, 0.9, 0.75)}</td>
                    </tr>
                </table>

                <table class="parties"><tr>{$this->compactParties($order)}</tr></table>

                <table class="items">
                    <thead>
                        <tr>
                            <th width="58%">Item</th>
                            <th width="8%" class="right">Qty</th>
                            <th width="16%" class="right">Unit</th>
                            <th width="18%" class="right">Total</th>
                        </tr>
                    </thead>
                    <tbody>{$this->compactItemRows($order)}</tbody>
                </table>

                <table>
                    <tr>
                        <td width="60%" class="note muted">Amounts in Bangladeshi Taka. Prices exclude VAT; VAT is shown separately.</td>
                        <td width="40%">
                            <table class="totals">{$this->totalRows($order)}</table>
                        </td>
                    </tr>
                </table>
            </div>
            HTML;
    }

    /**
     * "Deliver to", plus "Billed to" only when it is a different address.
     */
    protected function compactParties(Order $order): string
    {
        $deliverTo = implode(', ', $this->addressLines($order->shipping_address));
        $billing = $order->billing_address;

        if ($billing === null || $this->addressLines($billing) === $this->addressLines($order->shipping_address)) {
            return "<td><strong>Deliver to:</strong> {$deliverTo}</td>";
        }

        $billedTo = implode(', ', $this->addressLines($billing));

        return "<td width=\"50%\"><strong>Deliver to:</strong> {$deliverTo}</td>"
            ."<td width=\"50%\"><strong>Billed to:</strong> {$billedTo}</td>";
    }

    protected function compactItemRows(Order $order): string
    {
        $rows = '';

        foreach ($order->items as $item) {
            /** @var OrderItem $item */
            $name = e($item->product_name);
            $label = $item->variant_label === null ? '' : ' <span class="muted">('.e($item->variant_label).')</span>';
            $sku = e($item->sku);

            $rows .= '<tr>'
                ."<td>{$name}{$label} <span class=\"muted\">· {$sku}</span></td>"
                ."<td class=\"right\">{$item->quantity}</td>"
                .'<td class="right">৳'.Money::toTaka($item->unit_price).'</td>'
                .'<td class="right">৳'.Money::toTaka($item->line_total).'</td>'
                .'</tr>';
        }

        return $rows;
    }
}
