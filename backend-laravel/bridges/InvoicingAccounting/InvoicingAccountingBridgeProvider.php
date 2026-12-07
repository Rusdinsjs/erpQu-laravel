<?php

declare(strict_types=1);

namespace ErpQu\Bridges\InvoicingAccounting;

use Brick\Math\BigDecimal;
use ErpQu\Platform\Kernel\BridgeHookBus;
use ErpQu\Platform\Kernel\RustEngineClient;
use ErpQu\Platform\Kernel\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

/**
 * Auto-Bridge: `invoicing` <-> `accounting` (`bridge.invoicing_accounting`).
 * Automatically translates AR/AP Invoices & Payments into SAP Account Determination Matrix instructions
 * and posts balanced General Ledger entries atomically via Rust `erpqu-gl-engine`!
 */
final class InvoicingAccountingBridgeProvider extends ServiceProvider
{
    public function boot(BridgeHookBus $hookBus, RustEngineClient $rustEngine): void
    {
        // 1. Auto-post General Ledger entries when an AR Invoice or AP Bill is posted
        $hookBus->registerForBridge('bridge.invoicing_accounting', 'invoicing.invoice.posted', function (TenantContext $ctx, array $payload) use ($rustEngine): array {
            /** @var array<string, mixed> $inv */
            $inv = $payload['invoice'];
            $invId = (string) $inv['id'];
            $branchId = (string) ($inv['branch_id'] ?? $ctx->branchId);
            $partnerId = (string) $inv['partner_id'];
            $currency = (string) ($inv['currency'] ?? 'IDR');
            $rate = (string) ($inv['exchange_rate'] ?? '1');

            $partner = DB::selectOne('SELECT partner_group FROM master.partners WHERE id = ?::uuid', [$partnerId]);
            $partnerGroup = $partner !== null ? (string) $partner->partner_group : 'GENERAL';

            $netBase = BigDecimal::of((string) $inv['subtotal'])->minus(BigDecimal::of((string) $inv['discount_total']));
            $taxAmt = BigDecimal::of((string) $inv['tax_total']);
            $grand = BigDecimal::of((string) $inv['grand_total']);

            $lines = [];
            if (($inv['invoice_direction'] ?? '') === 'AR_SALES') {
                $lines[] = $this->makeLine('AR_CONTROL', $branchId, $partnerGroup, null, 'CUSTOMER', $partnerId, $currency, $rate, (string) $grand, '0');
                $lines[] = $this->makeLine('SALES_REVENUE', $branchId, $partnerGroup, null, null, null, $currency, $rate, '0', (string) $netBase);
                if ($taxAmt->isGreaterThan(BigDecimal::zero())) {
                    $lines[] = $this->makeLine('OUTPUT_TAX', $branchId, null, null, null, null, $currency, $rate, '0', (string) $taxAmt);
                }
            } else {
                // AP Vendor Bill: Clears GR/IR Clearing (SAP Perpetual P2P) + Input Tax -> AP Control
                $lines[] = $this->makeLine('GRIR_CLEARING', $branchId, $partnerGroup, null, null, null, $currency, $rate, (string) $netBase, '0');
                if ($taxAmt->isGreaterThan(BigDecimal::zero())) {
                    $lines[] = $this->makeLine('INPUT_TAX', $branchId, null, null, null, null, $currency, $rate, (string) $taxAmt, '0');
                }
                $lines[] = $this->makeLine('AP_CONTROL', $branchId, $partnerGroup, null, 'VENDOR', $partnerId, $currency, $rate, '0', (string) $grand);
            }

            return $rustEngine->postAccountingVoucher($ctx, [
                'voucher_doctype' => 'invoicing.invoice',
                'voucher_id' => $invId,
                'voucher_no' => (string) $inv['invoice_no'],
                'posting_date' => (string) $inv['invoice_date'],
                'idempotency_key' => "bridge-inv-gl:{$invId}",
                'lines' => $lines,
            ]);
        });

        // 2. Auto-post General Ledger entries when an AR Receipt or AP Payment is posted
        $hookBus->registerForBridge('bridge.invoicing_accounting', 'invoicing.payment.posted', function (TenantContext $ctx, array $payload) use ($rustEngine): array {
            /** @var array<string, mixed> $pay */
            $pay = $payload['payment'];
            $payId = (string) $pay['id'];
            $branchId = (string) ($pay['branch_id'] ?? $ctx->branchId);
            $partnerId = (string) $pay['partner_id'];
            $method = (string) $pay['payment_method'];
            $amt = (string) $pay['amount'];

            $partner = DB::selectOne('SELECT partner_group FROM master.partners WHERE id = ?::uuid', [$partnerId]);
            $partnerGroup = $partner !== null ? (string) $partner->partner_group : 'GENERAL';

            $lines = [];
            if (($pay['payment_type'] ?? '') === 'RECEIVE_AR') {
                $lines[] = $this->makeLine('CASH_DEFAULT', $branchId, null, $method, null, null, 'IDR', '1', $amt, '0');
                $lines[] = $this->makeLine('AR_CONTROL', $branchId, $partnerGroup, null, 'CUSTOMER', $partnerId, 'IDR', '1', '0', $amt);
            } else {
                $lines[] = $this->makeLine('AP_CONTROL', $branchId, $partnerGroup, null, 'VENDOR', $partnerId, 'IDR', '1', $amt, '0');
                $lines[] = $this->makeLine('CASH_DEFAULT', $branchId, null, $method, null, null, 'IDR', '1', '0', $amt);
            }

            return $rustEngine->postAccountingVoucher($ctx, [
                'voucher_doctype' => 'invoicing.payment',
                'voucher_id' => $payId,
                'voucher_no' => (string) $pay['payment_no'],
                'posting_date' => (string) $pay['payment_date'],
                'idempotency_key' => "bridge-pay-gl:{$payId}",
                'lines' => $lines,
            ]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function makeLine(
        string $eventKey,
        ?string $branchId,
        ?string $partnerGroup,
        ?string $paymentMethod,
        ?string $partyType,
        ?string $partyId,
        string $currency,
        string $exchangeRate,
        string $debitTx,
        string $creditTx,
    ): array {
        return [
            'event_key' => $eventKey,
            'explicit_account_id' => null,
            'branch_id' => $branchId,
            'warehouse_id' => null,
            'item_category_id' => null,
            'partner_group' => $partnerGroup,
            'payment_method' => $paymentMethod,
            'cost_center_id' => null,
            'party_type' => $partyType,
            'party_id' => $partyId,
            'currency' => $currency,
            'exchange_rate' => $exchangeRate,
            'debit_tx' => $debitTx,
            'credit_tx' => $creditTx,
        ];
    }
}
