<?php

declare(strict_types=1);

namespace ErpQu\Bridges\InvoicingAccounting;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use ErpQu\Platform\Kernel\TenantContext;
use ErpQu\Platform\Kernel\TenantDb;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Auto-Bridge: `invoicing` <-> `accounting` (`bridge.invoicing_accounting`).
 *
 * Note: Atomic General Ledger Posting for AR/AP Invoices, Credit Notes, and Payments
 * executes inside the single Rust transaction (`RustEngineClient::postInvoice` and
 * `RustEngineClient::postPayment` automatically set `post_accounting_gl = true`
 * whenever `bridge.invoicing_accounting` is active, eliminating split-brain!).
 *
 * This Bridge exposes the AR/AP Sub-Ledger vs General Ledger Control Account Audit endpoint.
 */
final class InvoicingAccountingBridgeProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::prefix('api/v1/bridges/invoicing-accounting')
            ->middleware(['api', 'erpqu.auth', 'erpqu.module:bridge.invoicing_accounting', 'erpqu.perm:accounting.reports.read'])
            ->get('/reconciliation', function (TenantContext $ctx): JsonResponse {
                [$arSub, $apSub, $arGl, $apGl] = TenantDb::transaction($ctx, static function () use ($ctx): array {
                    $arSubRow = DB::selectOne(
                        <<<'SQL'
                        SELECT COALESCE(SUM(
                            CASE WHEN invoice_kind = 'CREDIT_NOTE' THEN -outstanding_amount ELSE outstanding_amount END * exchange_rate
                        ), 0) AS bal
                        FROM invoicing.invoices
                        WHERE company_id = ?::uuid AND invoice_direction = 'AR_SALES' AND status IN ('POSTED', 'PARTIALLY_PAID')
                        SQL,
                        [$ctx->companyId]
                    );
                    $apSubRow = DB::selectOne(
                        <<<'SQL'
                        SELECT COALESCE(SUM(
                            CASE WHEN invoice_kind = 'CREDIT_NOTE' THEN -outstanding_amount ELSE outstanding_amount END * exchange_rate
                        ), 0) AS bal
                        FROM invoicing.invoices
                        WHERE company_id = ?::uuid AND invoice_direction = 'AP_PURCHASE' AND status IN ('POSTED', 'PARTIALLY_PAID')
                        SQL,
                        [$ctx->companyId]
                    );
                    $arGlRow = DB::selectOne(
                        <<<'SQL'
                        SELECT COALESCE(SUM(gl.debit - gl.credit), 0) AS bal
                        FROM accounting.gl_entries gl
                        JOIN accounting.chart_of_accounts c ON c.id = gl.account_id
                        WHERE gl.company_id = ?::uuid AND c.account_role = 'RECEIVABLE'
                        SQL,
                        [$ctx->companyId]
                    );
                    $apGlRow = DB::selectOne(
                        <<<'SQL'
                        SELECT COALESCE(SUM(gl.credit - gl.debit), 0) AS bal
                        FROM accounting.gl_entries gl
                        JOIN accounting.chart_of_accounts c ON c.id = gl.account_id
                        WHERE gl.company_id = ?::uuid AND c.account_role = 'PAYABLE'
                        SQL,
                        [$ctx->companyId]
                    );

                    return [$arSubRow, $apSubRow, $arGlRow, $apGlRow];
                });

                $arSubVal = BigDecimal::of((string) ($arSub->bal ?? '0'))->toScale(4, RoundingMode::HALF_UP);
                $arGlVal = BigDecimal::of((string) ($arGl->bal ?? '0'))->toScale(4, RoundingMode::HALF_UP);
                $apSubVal = BigDecimal::of((string) ($apSub->bal ?? '0'))->toScale(4, RoundingMode::HALF_UP);
                $apGlVal = BigDecimal::of((string) ($apGl->bal ?? '0'))->toScale(4, RoundingMode::HALF_UP);
                $arVar = $arSubVal->minus($arGlVal)->toScale(4, RoundingMode::HALF_UP);
                $apVar = $apSubVal->minus($apGlVal)->toScale(4, RoundingMode::HALF_UP);

                return response()->json([
                    'is_reconciled' => $arVar->isZero() && $apVar->isZero(),
                    'ar_subledger' => (string) $arSubVal,
                    'ar_gl_control' => (string) $arGlVal,
                    'ar_variance' => (string) $arVar,
                    'ap_subledger' => (string) $apSubVal,
                    'ap_gl_control' => (string) $apGlVal,
                    'ap_variance' => (string) $apVar,
                ]);
            });
    }
}
