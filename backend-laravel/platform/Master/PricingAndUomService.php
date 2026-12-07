<?php

declare(strict_types=1);

namespace ErpQu\Platform\Master;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use ErpQu\Platform\Kernel\BusinessRuleViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Multi-UoM Barcode Resolver & Wholesale Tiered Cascading Discount Calculator.
 * Uses `Brick\Math\BigDecimal` for exact fixed-point decimal parity with `rust_decimal`.
 */
final class PricingAndUomService
{
    /**
     * Resolves a scanned retail or carton barcode directly to its Item + Specific UoM + Conversion Factor!
     * Example: Scanning barcode A returns Indomie (PCS, factor 1); barcode B returns Indomie (CTN, factor 40).
     *
     * @return array<string, mixed>|null
     */
    public function resolveByBarcode(string $barcode): ?array
    {
        $row = DB::selectOne(
            <<<'SQL'
            SELECT
                i.id AS item_id,
                i.sku,
                i.name AS item_name,
                i.category_id,
                i.base_selling_price,
                i.tax_group_code,
                COALESCE(t.rate_pct, 0) AS tax_rate_pct,
                c.uom_id,
                u.code AS uom_code,
                c.conversion_factor,
                c.barcode
            FROM master.item_uom_conversions c
            JOIN master.items i ON i.id = c.item_id
            JOIN master.uoms u ON u.id = c.uom_id
            LEFT JOIN master.tax_groups t ON t.tenant_id = i.tenant_id AND t.code = i.tax_group_code
            WHERE c.barcode = ? AND i.is_active = TRUE
            LIMIT 1
            SQL,
            [trim($barcode)]
        );

        return $row !== null ? (array) $row : null;
    }

    /**
     * Evaluates Wholesale / Retail Price Rules + Cascading Discounts (e.g. Disc 1: 5% + Disc 2: 2% + Rp Cut) + VAT.
     *
     * @return array{
     *   unit_price: string,
     *   conversion_factor: string,
     *   base_qty: string,
     *   disc_1_pct: string,
     *   disc_2_pct: string,
     *   disc_amount: string,
     *   net_before_tax: string,
     *   tax_amount: string,
     *   line_total: string
     * }
     */
    public function calculateCommercialLine(
        string $itemId,
        string $uomId,
        string $qtyStr,
        ?string $priceListId = null,
        ?string $branchId = null,
        ?string $partnerGroup = null,
        ?string $overrideUnitPrice = null,
        ?string $overrideDisc1Pct = null,
        ?string $overrideDisc2Pct = null,
        string $overrideDiscAmount = '0',
    ): array {
        $qty = BigDecimal::of($qtyStr);
        if ($qty->isLessThanOrEqualTo(BigDecimal::zero())) {
            throw new BusinessRuleViolationException('Line quantity must be strictly positive.', 'invalid_quantity');
        }

        $itemRow = DB::selectOne(
            <<<'SQL'
            SELECT
                i.base_uom_id,
                i.base_selling_price,
                i.tax_group_code,
                COALESCE(c.conversion_factor, CASE WHEN i.base_uom_id = ?::uuid THEN 1 ELSE NULL END) AS conversion_factor,
                COALESCE(t.rate_pct, 0) AS tax_rate_pct
            FROM master.items i
            LEFT JOIN master.item_uom_conversions c
                ON c.item_id = i.id AND c.uom_id = ?::uuid
            LEFT JOIN master.tax_groups t
                ON t.tenant_id = i.tenant_id AND t.code = i.tax_group_code
            WHERE i.id = ?::uuid
            SQL,
            [$uomId, $uomId, $itemId]
        );

        if ($itemRow === null || $itemRow->conversion_factor === null) {
            throw new BusinessRuleViolationException("UoM {$uomId} is not configured for item {$itemId}.", 'uom_not_configured');
        }

        $convFactor = BigDecimal::of((string) $itemRow->conversion_factor);
        $baseQty = $qty->multipliedBy($convFactor)->toScale(6, RoundingMode::HALF_UP);

        $isTaxInclusive = false;
        $unitPrice = BigDecimal::of((string) $itemRow->base_selling_price)->multipliedBy($convFactor);
        $disc1 = BigDecimal::zero();
        $disc2 = BigDecimal::zero();
        $discAmt = BigDecimal::zero();

        if ($priceListId !== null && $priceListId !== '') {
            $pl = DB::selectOne(
                'SELECT is_tax_inclusive FROM master.price_lists WHERE id = ?::uuid',
                [$priceListId]
            );
            if ($pl !== null) {
                $isTaxInclusive = (bool) $pl->is_tax_inclusive;
            }

            $rule = DB::selectOne(
                <<<'SQL'
                SELECT unit_price, disc_1_pct, disc_2_pct, disc_amount
                FROM master.price_rules
                WHERE price_list_id = ?::uuid
                  AND item_id = ?::uuid
                  AND uom_id = ?::uuid
                  AND min_qty <= ?::numeric
                  AND (branch_id IS NULL OR branch_id = NULLIF(?, '')::uuid)
                  AND (partner_group IS NULL OR partner_group = NULLIF(?, ''))
                  AND (valid_from IS NULL OR valid_from <= CURRENT_DATE)
                  AND (valid_until IS NULL OR valid_until >= CURRENT_DATE)
                ORDER BY
                    (CASE WHEN branch_id IS NOT NULL THEN 4 ELSE 0 END +
                     CASE WHEN partner_group IS NOT NULL THEN 2 ELSE 0 END) DESC,
                    min_qty DESC
                LIMIT 1
                SQL,
                [$priceListId, $itemId, $uomId, (string) $qty, $branchId ?? '', $partnerGroup ?? '']
            );

            if ($rule !== null) {
                $unitPrice = BigDecimal::of((string) $rule->unit_price);
                $disc1 = BigDecimal::of((string) $rule->disc_1_pct);
                $disc2 = BigDecimal::of((string) $rule->disc_2_pct);
                $discAmt = BigDecimal::of((string) $rule->disc_amount);
            }
        }

        if ($overrideUnitPrice !== null) {
            $unitPrice = BigDecimal::of($overrideUnitPrice);
        }
        if ($overrideDisc1Pct !== null) {
            $disc1 = BigDecimal::of($overrideDisc1Pct);
        }
        if ($overrideDisc2Pct !== null) {
            $disc2 = BigDecimal::of($overrideDisc2Pct);
        }
        if ($overrideDiscAmount !== '0') {
            $discAmt = BigDecimal::of($overrideDiscAmount);
        }

        $hundred = BigDecimal::of('100');
        $gross = $qty->multipliedBy($unitPrice);
        $afterD1 = $gross->multipliedBy($hundred->minus($disc1))->dividedBy($hundred, 8, RoundingMode::HALF_UP);
        $afterD2 = $afterD1->multipliedBy($hundred->minus($disc2))->dividedBy($hundred, 8, RoundingMode::HALF_UP);
        $netAmount = $afterD2->minus($discAmt);
        if ($netAmount->isNegative()) {
            $netAmount = BigDecimal::zero();
        }

        $taxRate = BigDecimal::of((string) $itemRow->tax_rate_pct);
        if ($taxRate->isZero()) {
            $netBeforeTax = $netAmount->toScale(4, RoundingMode::HALF_UP);
            $taxAmount = BigDecimal::zero()->toScale(4, RoundingMode::HALF_UP);
            $lineTotal = $netBeforeTax;
        } elseif ($isTaxInclusive) {
            // Retail B2C Tax-Inclusive: Grand Total = netAmount; DPP = Grand / (1 + rate/100)
            $divisor = BigDecimal::one()->plus($taxRate->dividedBy($hundred, 8, RoundingMode::HALF_UP));
            $lineTotal = $netAmount->toScale(4, RoundingMode::HALF_UP);
            $netBeforeTax = $lineTotal->dividedBy($divisor, 4, RoundingMode::HALF_UP);
            $taxAmount = $lineTotal->minus($netBeforeTax)->toScale(4, RoundingMode::HALF_UP);
        } else {
            // Wholesale B2B Tax-Exclusive: Tax = DPP * rate/100
            $netBeforeTax = $netAmount->toScale(4, RoundingMode::HALF_UP);
            $taxAmount = $netBeforeTax->multipliedBy($taxRate)->dividedBy($hundred, 4, RoundingMode::HALF_UP);
            $lineTotal = $netBeforeTax->plus($taxAmount)->toScale(4, RoundingMode::HALF_UP);
        }

        return [
            'unit_price' => (string) $unitPrice->toScale(4, RoundingMode::HALF_UP),
            'conversion_factor' => (string) $convFactor->toScale(6, RoundingMode::HALF_UP),
            'base_qty' => (string) $baseQty,
            'disc_1_pct' => (string) $disc1->toScale(3, RoundingMode::HALF_UP),
            'disc_2_pct' => (string) $disc2->toScale(3, RoundingMode::HALF_UP),
            'disc_amount' => (string) $discAmt->toScale(4, RoundingMode::HALF_UP),
            'net_before_tax' => (string) $netBeforeTax,
            'tax_amount' => (string) $taxAmount,
            'line_total' => (string) $lineTotal,
        ];
    }
}
