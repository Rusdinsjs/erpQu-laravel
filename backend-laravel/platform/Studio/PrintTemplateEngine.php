<?php

declare(strict_types=1);

namespace ErpQu\Platform\Studio;

use Illuminate\Support\Facades\Blade;

/**
 * Customizable HTML/Blade Print & Document Renderer (Replaces rigid Rust `genpdf`).
 * Supports Dot-Matrix Wholesale Delivery Orders, Tax Invoices, and 58mm/80mm Thermal POS Receipts.
 */
final class PrintTemplateEngine
{
    /**
     * @param array<string, mixed> $context
     */
    public function renderDocumentHtml(string $doctype, array $context, ?string $customBladeTemplate = null): string
    {
        $template = $customBladeTemplate ?? $this->defaultTemplateFor($doctype);

        return Blade::render($template, $context);
    }

    private function defaultTemplateFor(string $doctype): string
    {
        return match ($doctype) {
            'pos.receipt' => <<<'BLADE'
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<title>Struk {{ $doc['receipt_no'] ?? '' }}</title>
<style>
  body { font-family: monospace; width: 76mm; margin: 0 auto; font-size: 12px; color: #000; }
  .center { text-align: center; }
  .line { border-top: 1px dashed #000; margin: 6px 0; }
  table { width: 100%; border-collapse: collapse; }
  td.num { text-align: right; }
</style>
</head>
<body>
  <div class="center">
    <strong>{{ $company['legal_name'] ?? 'ErpQu Retail' }}</strong><br>
    {{ $branch['name'] ?? '' }}<br>
    No: {{ $doc['receipt_no'] ?? '' }}
  </div>
  <div class="line"></div>
  <table>
    @foreach (($lines ?? []) as $line)
      <tr>
        <td colspan="2">{{ $line['item_name'] ?? $line['sku'] ?? '' }}</td>
      </tr>
      <tr>
        <td>{{ $line['qty'] }} {{ $line['uom_code'] ?? '' }} x {{ number_format((float) $line['unit_price'], 0, ',', '.') }}</td>
        <td class="num">{{ number_format((float) $line['line_total'], 0, ',', '.') }}</td>
      </tr>
    @endforeach
  </table>
  <div class="line"></div>
  <table>
    <tr><td><strong>GRAND TOTAL</strong></td><td class="num"><strong>Rp {{ number_format((float) ($doc['grand_total'] ?? 0), 0, ',', '.') }}</strong></td></tr>
  </table>
</body>
</html>
BLADE,
            default => <<<'BLADE'
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<title>{{ $title ?? 'Dokumen ErpQu' }} - {{ $doc['doc_no'] ?? $doc['invoice_no'] ?? '' }}</title>
<style>
  body { font-family: Arial, sans-serif; margin: 24px; font-size: 13px; color: #111; }
  .header { display: flex; justify-content: space-between; border-bottom: 2px solid #111; padding-bottom: 12px; margin-bottom: 16px; }
  table.grid { width: 100%; border-collapse: collapse; margin-top: 12px; }
  table.grid th, table.grid td { border: 1px solid #333; padding: 6px 8px; }
  table.grid th { background: #f3f4f6; text-align: left; }
  td.num, th.num { text-align: right; }
</style>
</head>
<body>
  <div class="header">
    <div>
      <h2 style="margin:0;">{{ $company['legal_name'] ?? 'PT ErpQu Enterprise' }}</h2>
      <div>Cabang: {{ $branch['name'] ?? '-' }}</div>
    </div>
    <div style="text-align:right;">
      <h3 style="margin:0;">{{ strtoupper($title ?? $doctype) }}</h3>
      <div>No: <strong>{{ $doc['doc_no'] ?? $doc['invoice_no'] ?? $doc['order_no'] ?? '' }}</strong></div>
      <div>Tanggal: {{ $doc['posting_date'] ?? $doc['invoice_date'] ?? $doc['order_date'] ?? '' }}</div>
    </div>
  </div>

  @if (!empty($partner))
    <div><strong>Kepada Yth:</strong> {{ $partner['name'] ?? '' }} ({{ $partner['code'] ?? '' }})</div>
  @endif

  <table class="grid">
    <thead>
      <tr>
        <th>#</th>
        <th>Deskripsi / Barang</th>
        <th class="num">Qty</th>
        <th>Satuan</th>
        <th class="num">Harga</th>
        <th class="num">Subtotal</th>
      </tr>
    </thead>
    <tbody>
      @foreach (($lines ?? []) as $idx => $line)
        <tr>
          <td>{{ $idx + 1 }}</td>
          <td>{{ $line['description'] ?? $line['item_name'] ?? '' }}</td>
          <td class="num">{{ $line['qty'] }}</td>
          <td>{{ $line['uom_code'] ?? '' }}</td>
          <td class="num">{{ number_format((float) ($line['unit_price'] ?? 0), 2, ',', '.') }}</td>
          <td class="num">{{ number_format((float) ($line['line_total'] ?? 0), 2, ',', '.') }}</td>
        </tr>
      @endforeach
    </tbody>
  </table>

  @if (isset($doc['grand_total']))
    <h3 style="text-align:right; margin-top:16px;">
      Total: {{ $doc['currency'] ?? 'IDR' }} {{ number_format((float) $doc['grand_total'], 2, ',', '.') }}
    </h3>
  @endif
</body>
</html>
BLADE,
        };
    }
}
