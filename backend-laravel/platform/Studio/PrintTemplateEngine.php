<?php

declare(strict_types=1);

namespace ErpQu\Platform\Studio;

use Throwable;
use Twig\Environment;
use Twig\Error\Error as TwigError;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\SecurityError;
use Twig\Sandbox\SecurityPolicy;
use Twig\TwigFilter;

/**
 * Sandboxed HTML/Twig Print & Document Renderer (ERPNext Print Format DNA, zero RCE surface).
 *
 * Strictly enforces Twig Sandbox SecurityPolicy with an explicit allowlist of safe tags & filters,
 * zero PHP object method/property access, and recursive scalar/array context sanitization.
 * Supports Dot-Matrix Wholesale Delivery Orders, Tax Invoices, and 58mm/80mm Thermal POS Receipts.
 */
final class PrintTemplateEngine
{
    private const MAX_TEMPLATE_BYTES = 65536;

    /** @var list<string> */
    private const ALLOWED_TAGS = ['if', 'for', 'set'];

    /**
     * Intentionally EXCLUDES higher-order callable filters (`map`, `filter`, `reduce`, `sort`)
     * to completely prevent PHP callable sandbox bypasses.
     *
     * @var list<string>
     */
    private const ALLOWED_FILTERS = [
        'escape',
        'e',
        'upper',
        'lower',
        'title',
        'capitalize',
        'trim',
        'number_format',
        'money_id',
        'date',
        'default',
        'length',
        'round',
        'abs',
        'replace',
        'join',
        'slice',
        'first',
        'last',
        'nl2br',
    ];

    /** @var list<string> */
    private const ALLOWED_FUNCTIONS = ['range', 'cycle'];

    /**
     * @param array<string, mixed> $context
     */
    public function renderDocumentHtml(string $doctype, array $context, ?string $customTemplate = null): string
    {
        $template = $customTemplate !== null && trim($customTemplate) !== ''
            ? $customTemplate
            : $this->defaultTemplateFor($doctype);

        if (strlen($template) > self::MAX_TEMPLATE_BYTES) {
            throw new UnsafeTemplateException('Custom print template exceeds maximum size limit (64 KB).');
        }

        // Explicitly reject raw PHP tags or Blade execution directives
        if (preg_match('/<\?(php|=)?|@(php|endphp|inject|include|extends)\b/i', $template) === 1) {
            throw new UnsafeTemplateException(
                'Unsafe PHP or Blade directives are forbidden in ErpQu Studio templates. Use sandboxed Twig syntax instead.'
            );
        }

        $safeContext = $this->sanitizeContext($context);
        if (!array_key_exists('doctype', $safeContext)) {
            $safeContext['doctype'] = $doctype;
        }
        $twig = $this->createSandboxedTwig($template);

        try {
            return $twig->render('document.html.twig', $safeContext);
        } catch (SecurityError $e) {
            throw new UnsafeTemplateException(
                'Template rejected by ErpQu Twig Sandbox policy: ' . $e->getMessage(),
                0,
                $e
            );
        } catch (TwigError $e) {
            throw new UnsafeTemplateException(
                'Invalid Twig print template syntax: ' . $e->getMessage(),
                0,
                $e
            );
        } catch (Throwable $e) {
            throw new UnsafeTemplateException(
                'Print template rendering failed safely: ' . $e->getMessage(),
                0,
                $e
            );
        }
    }

    private function createSandboxedTwig(string $templateSource): Environment
    {
        $loader = new ArrayLoader(['document.html.twig' => $templateSource]);
        $twig = new Environment($loader, [
            'autoescape' => 'html',
            'strict_variables' => false,
            'cache' => false,
            'debug' => false,
        ]);

        // Safe Indonesian currency/number formatting filter (10000 -> "10.000" or "10.000,00")
        $twig->addFilter(new TwigFilter('money_id', static function (mixed $value, int $decimals = 0): string {
            $num = is_numeric($value) ? (float) $value : 0.0;
            $clampedDecimals = max(0, min(6, $decimals));

            return number_format($num, $clampedDecimals, ',', '.');
        }));

        $policy = new SecurityPolicy(
            allowedTags: self::ALLOWED_TAGS,
            allowedFilters: self::ALLOWED_FILTERS,
            allowedMethods: [],
            allowedProperties: [],
            allowedFunctions: self::ALLOWED_FUNCTIONS,
        );

        // Enforce sandbox globally across all templates
        $twig->addExtension(new SandboxExtension($policy, true));

        return $twig;
    }

    /**
     * Converts any nested structures into pure arrays/scalars so zero PHP objects enter Twig.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function sanitizeContext(array $context): array
    {
        $clean = [];
        foreach ($context as $key => $value) {
            $clean[(string) $key] = $this->sanitizeValue($value);
        }

        return $clean;
    }

    private function sanitizeValue(mixed $value): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = $this->sanitizeValue($v);
            }

            return $out;
        }

        if ($value instanceof \stdClass) {
            return $this->sanitizeValue((array) $value);
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        return null;
    }

    private function defaultTemplateFor(string $doctype): string
    {
        return match ($doctype) {
            'pos.receipt' => <<<'TWIG'
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<title>Struk {{ doc.receipt_no|default('') }}</title>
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
    <strong>{{ company.legal_name|default('ErpQu Retail') }}</strong><br>
    {{ branch.name|default('') }}<br>
    No: {{ doc.receipt_no|default('') }}
  </div>
  <div class="line"></div>
  <table>
    {% for line in lines|default([]) %}
      <tr>
        <td colspan="2">{{ line.item_name|default(line.sku|default('')) }}</td>
      </tr>
      <tr>
        <td>{{ line.qty|default(0) }} {{ line.uom_code|default('') }} x {{ line.unit_price|default(0)|money_id(0) }}</td>
        <td class="num">{{ line.line_total|default(0)|money_id(0) }}</td>
      </tr>
    {% endfor %}
  </table>
  <div class="line"></div>
  <table>
    <tr><td><strong>GRAND TOTAL</strong></td><td class="num"><strong>Rp {{ doc.grand_total|default(0)|money_id(0) }}</strong></td></tr>
  </table>
</body>
</html>
TWIG,
            default => <<<'TWIG'
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<title>{{ title|default('Dokumen ErpQu') }} - {{ doc.doc_no|default(doc.invoice_no|default('')) }}</title>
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
      <h2 style="margin:0;">{{ company.legal_name|default('PT ErpQu Enterprise') }}</h2>
      <div>Cabang: {{ branch.name|default('-') }}</div>
    </div>
    <div style="text-align:right;">
      <h3 style="margin:0;">{{ (title|default(doctype|default('DOKUMEN')))|upper }}</h3>
      <div>No: <strong>{{ doc.doc_no|default(doc.invoice_no|default(doc.order_no|default(''))) }}</strong></div>
      <div>Tanggal: {{ doc.posting_date|default(doc.invoice_date|default(doc.order_date|default(''))) }}</div>
    </div>
  </div>

  {% if partner is defined and partner %}
    <div><strong>Kepada Yth:</strong> {{ partner.name|default('') }} ({{ partner.code|default('') }})</div>
  {% endif %}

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
      {% for line in lines|default([]) %}
        <tr>
          <td>{{ loop.index }}</td>
          <td>{{ line.description|default(line.item_name|default('')) }}</td>
          <td class="num">{{ line.qty|default(0) }}</td>
          <td>{{ line.uom_code|default('') }}</td>
          <td class="num">{{ line.unit_price|default(0)|money_id(2) }}</td>
          <td class="num">{{ line.line_total|default(0)|money_id(2) }}</td>
        </tr>
      {% endfor %}
    </tbody>
  </table>

  {% if doc.grand_total is defined %}
    <h3 style="text-align:right; margin-top:16px;">
      Total: {{ doc.currency|default('IDR') }} {{ doc.grand_total|money_id(2) }}
    </h3>
  {% endif %}
</body>
</html>
TWIG,
        };
    }
}
