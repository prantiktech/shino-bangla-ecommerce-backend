<?php

namespace App\Services\Orders;

use App\Enums\PaymentStatus;
use App\Enums\SettingKey;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Money\Money;
use App\Services\Settings\SettingsRepository;
use Mpdf\Mpdf;

/**
 * Renders an order's invoice as a PDF.
 *
 * mPDF is used rather than a lighter library because it shapes Bangla: a
 * product called "অগ্নি নির্বাপক" has to appear on the invoice as it does on
 * the site, with its conjuncts joined, not as separate letters or boxes. Its
 * script detection picks a font that covers Bengali automatically.
 *
 * VAT is summarised per rate, since an order can mix rates.
 */
class InvoiceRenderer
{
    public function __construct(protected SettingsRepository $settings) {}

    /**
     * The invoice as PDF bytes.
     */
    public function render(Order $order): string
    {
        $order->loadMissing('items');

        $pdf = new Mpdf($this->documentConfig());

        $pdf->SetTitle("Invoice {$order->number}");
        $pdf->SetAuthor((string) $this->settings->string(SettingKey::StoreName));
        $pdf->WriteHTML($this->html($order));

        return (string) $pdf->Output('', 'S');
    }

    /**
     * The page set-up every invoice PDF shares. The two script settings are
     * what make Bangla product names come out joined rather than as boxes.
     *
     * @return array<string, mixed>
     */
    protected function documentConfig(): array
    {
        return [
            'mode' => 'UTF-8',
            'format' => 'A4',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'tempDir' => storage_path('app/mpdf'),
            'margin_top' => 12,
            'margin_bottom' => 14,
        ];
    }

    public function filename(Order $order): string
    {
        return "invoice-{$order->number}.pdf";
    }

    /**
     * The order number as a Code 128 barcode, for the shipment screen's
     * scanner: a scanner types what it reads, so this is the number exactly
     * as the scan endpoints look it up. mPDF draws it itself.
     */
    protected function barcode(Order $order, float $size = 1.2, float $height = 1.4): string
    {
        $number = e($order->number);

        return <<<HTML
            <barcode code="{$number}" type="C128B" size="{$size}" height="{$height}" class="barcode" />
            HTML;
    }

    protected function html(Order $order): string
    {
        $store = e((string) $this->settings->string(SettingKey::StoreName));
        $storeAddress = nl2br(e((string) $this->settings->string(SettingKey::StoreAddress)));
        $storePhone = e((string) $this->settings->string(SettingKey::StorePhone));
        $logo = $this->settings->string(SettingKey::InvoiceLogoUrl) ?? $this->settings->string(SettingKey::LogoUrl);

        return <<<HTML
            <style>
                body { font-size: 10pt; color: #1a1a1a; }
                h1 { font-size: 15pt; margin: 0 0 2mm; }
                .muted { color: #666; }
                table { width: 100%; border-collapse: collapse; }
                .items th { text-align: left; border-bottom: 1px solid #444; padding: 2mm 1mm; }
                .items td { border-bottom: 0.2mm solid #ddd; padding: 2mm 1mm; vertical-align: top; }
                .right { text-align: right; }
                /* `.items th` above outranks `.right`; restate it so the
                   headings sit over their figures. */
                .items th.right, .items td.right { text-align: right; }
                .totals td { padding: 1.2mm 1mm; }
                /* mPDF styles cells, not rows: the grand total is marked on its cells. */
                .grand { font-weight: bold; border-top: 1px solid #444; }
                .sign { font-weight: normal; }
            </style>

            <table>
                <tr>
                    <td width="60%">
                        {$this->logoTag($logo)}
                        <h1>{$store}</h1>
                        <div class="muted">{$storeAddress}</div>
                        <div class="muted">{$storePhone}</div>
                    </td>
                    <td width="40%" class="right">
                        <h1>Invoice</h1>
                        {$this->barcode($order)}
                        <div>Order <strong>{$order->number}</strong></div>
                        <div class="muted">{$order->placed_at->format('j F Y')}</div>
                        <div class="muted">{$this->paymentLabel($order)}</div>
                    </td>
                </tr>
            </table>

            <br>

            <table>
                <tr>
                    <td width="50%"><strong>Billed to</strong><br>{$this->addressBlock($order->billing_address ?? $order->shipping_address)}</td>
                    <td width="50%"><strong>Delivered to</strong><br>{$this->addressBlock($order->shipping_address)}</td>
                </tr>
            </table>

            <br>

            <table class="items">
                <thead>
                    <tr>
                        <th width="45%">Item</th>
                        <th width="9%" class="right">Qty</th>
                        <th width="15%" class="right">Unit</th>
                        <th width="14%" class="right">VAT</th>
                        <th width="17%" class="right">Total</th>
                    </tr>
                </thead>
                <tbody>{$this->itemRows($order)}</tbody>
            </table>

            <br>

            <!-- mPDF ignores align on tables; an empty left cell puts the
                 totals on the right. -->
            <table>
                <tr>
                    <td width="55%"></td>
                    <td width="45%">
                        <table class="totals">{$this->totalRows($order)}</table>
                    </td>
                </tr>
            </table>

            <br><br>
            <div class="muted">Amounts in Bangladeshi Taka. Prices exclude VAT; VAT is shown separately.</div>
            HTML;
    }

    protected function itemRows(Order $order): string
    {
        $rows = '';

        foreach ($order->items as $item) {
            /** @var OrderItem $item */
            $name = e($item->product_name);
            $label = $item->variant_label === null ? '' : '<br><span class="muted">'.e($item->variant_label).'</span>';
            $sku = e($item->sku);
            $vat = $item->vat_rate_bp / 100;

            $rows .= '<tr>'
                ."<td>{$name}{$label}<br><span class=\"muted\">{$sku}</span></td>"
                ."<td class=\"right\">{$item->quantity}</td>"
                .'<td class="right">৳'.Money::toTaka($item->unit_price).'</td>'
                ."<td class=\"right\">{$vat}%<br><span class=\"muted\">৳".Money::toTaka($item->vat_amount).'</span></td>'
                .'<td class="right">৳'.Money::toTaka($item->line_total).'</td>'
                .'</tr>';
        }

        return $rows;
    }

    protected function totalRows(Order $order): string
    {
        $rows = '<tr><td>Subtotal</td><td class="right">৳'.Money::toTaka($order->subtotal).'</td></tr>';

        if ($order->discount_total > 0) {
            $code = $order->coupon_code === null ? '' : ' ('.e($order->coupon_code).')';
            $rows .= "<tr><td>Discount{$code}</td><td class=\"right\">-৳".Money::toTaka($order->discount_total).'</td></tr>';
        }

        foreach ($this->vatByRate($order) as $rate => $amount) {
            $rows .= '<tr><td>VAT '.($rate / 100).'%</td><td class="right">৳'.Money::toTaka($amount).'</td></tr>';
        }

        if ($order->shipping_total > 0 || $order->shipping_vat > 0) {
            $rows .= '<tr><td>Delivery</td><td class="right">৳'.Money::toTaka($order->shipping_total + $order->shipping_vat).'</td></tr>';
        }

        // The bold face has no taka sign, so the sign stays regular weight.
        $rows .= '<tr><td class="grand">Total</td><td class="grand right"><span class="sign">৳</span>'.Money::toTaka($order->grand_total).'</td></tr>';

        // Only a partly paid order needs the split; paid and unpaid say it in the payment line.
        if ($order->payment_status === PaymentStatus::PartiallyPaid) {
            $rows .= '<tr><td>Paid</td><td class="right">৳'.Money::toTaka($order->amount_paid).'</td></tr>'
                .'<tr><td class="grand">Due</td><td class="grand right"><span class="sign">৳</span>'.Money::toTaka($order->amountDue()).'</td></tr>';
        }

        return $rows;
    }

    /**
     * VAT collected at each rate, because an order can mix them.
     *
     * @return array<int, int>
     */
    protected function vatByRate(Order $order): array
    {
        $byRate = [];

        foreach ($order->items as $item) {
            if ($item->vat_amount > 0) {
                $byRate[$item->vat_rate_bp] = ($byRate[$item->vat_rate_bp] ?? 0) + $item->vat_amount;
            }
        }

        ksort($byRate);

        return $byRate;
    }

    /**
     * @param  array<string, mixed>  $address
     */
    protected function addressBlock(array $address): string
    {
        return implode('<br>', $this->addressLines($address));
    }

    /**
     * An address as escaped lines, blanks dropped.
     *
     * @param  array<string, mixed>  $address
     * @return list<string>
     */
    protected function addressLines(array $address): array
    {
        $lines = array_filter([
            $address['name'] ?? null,
            $address['phone'] ?? null,
            $address['line1'] ?? null,
            $address['line2'] ?? null,
            trim(implode(', ', array_filter([$address['area'] ?? null, $address['district'] ?? null]))),
            trim(implode(' ', array_filter([$address['division'] ?? null, $address['postcode'] ?? null]))),
        ], static fn (mixed $line): bool => is_string($line) && trim($line) !== '');

        return array_values(array_map(static fn (string $line): string => e($line), $lines));
    }

    protected function logoTag(?string $logo): string
    {
        return $logo === null ? '' : '<img src="'.e($logo).'" height="40"><br>';
    }

    protected function paymentLabel(Order $order): string
    {
        return e($order->payment_method->label().' - '.$order->payment_status->label());
    }
}
