export interface PaginationMeta {
  page: number;
  per_page: number;
  total: number;
  last_page: number;
}

export interface PaginatedResponse<T> {
  data: T[];
  meta: PaginationMeta;
}

export interface ModuleManifest {
  id: string;
  name: string;
  ring: number;
  kind: 'platform' | 'module' | 'bridge';
  sellable: boolean;
  requires: string[];
  description: string;
}

export interface CompanyInfo {
  id: string;
  code: string;
  legal_name: string;
  base_currency: string;
  costing_method: string;
  is_pkp?: boolean;
}

export interface BranchInfo {
  id: string;
  code: string;
  name: string;
  branch_type: string;
}

export interface UomInfo {
  id: string;
  code: string;
  name: string;
  precision: number;
}

export interface TaxGroupInfo {
  id: string;
  code: string;
  name: string;
  rate_pct: string;
  is_withholding: boolean;
}

export interface ItemCategoryInfo {
  id: string;
  code: string;
  name: string;
}

export interface CustomFieldDefinition {
  id: string;
  target_doctype: string;
  field_key: string;
  field_label: string;
  field_type: 'TEXT' | 'NUMBER' | 'DECIMAL' | 'DATE' | 'DATETIME' | 'BOOLEAN' | 'SELECT';
  is_required: boolean;
  default_value: string | null;
  options_json: string[] | string | null;
  sort_order: number;
}

export interface BootstrapPayload {
  tenant_id: string;
  company: CompanyInfo | null;
  accessible_companies: CompanyInfo[];
  active_branch_id: string | null;
  branches: BranchInfo[];
  roles: string[];
  permissions: string[];
  effective_modules_and_bridges: string[];
  custom_fields: CustomFieldDefinition[];
  uoms: UomInfo[];
  tax_groups: TaxGroupInfo[];
  item_categories: ItemCategoryInfo[];
}

export interface PartnerRow {
  id: string;
  code: string;
  name: string;
  is_customer: boolean;
  is_vendor: boolean;
  partner_group: string;
  tax_id_npwp: string | null;
  payment_term_days: number;
  credit_limit: string;
  custom_data?: Record<string, unknown> | string;
}

export interface ItemUomConversion {
  uom_id: string;
  uom_code: string;
  conversion_factor: number | string;
  barcode: string | null;
}

export interface ItemRow {
  id: string;
  sku: string;
  name: string;
  item_type: string;
  category_id: string;
  category_code: string;
  category_name: string;
  base_uom_id: string;
  base_uom_code: string;
  standard_cost: string;
  base_selling_price: string;
  tax_group_code: string;
  tax_rate_pct: string;
  track_batch: boolean;
  track_serial: boolean;
  uom_conversions: ItemUomConversion[];
}

export interface SalesOrderRow {
  id: string;
  order_no: string;
  order_date: string;
  status: string;
  fulfillment_status: string;
  billing_status: string;
  customer_id: string;
  customer_name: string;
  grand_total: string;
  currency: string;
  custom_data?: Record<string, unknown> | string;
}

export interface SalesOrderLineDetail {
  id: string;
  line_no: number;
  sku: string;
  item_name: string;
  uom_code: string;
  qty: string;
  base_qty: string;
  qty_delivered_base: string;
  is_free_good: boolean;
  unit_price: string;
  disc_1_pct: string;
  disc_2_pct: string;
  tax_amount: string;
  line_total: string;
}

export interface PurchaseOrderRow {
  id: string;
  po_no: string;
  order_date: string;
  status: string;
  receipt_status: string;
  billing_status: string;
  vendor_id: string;
  vendor_name: string;
  grand_total: string;
  currency: string;
  custom_data?: Record<string, unknown> | string;
}

export interface PurchaseOrderLineDetail {
  id: string;
  line_no: number;
  sku: string;
  item_name: string;
  uom_code: string;
  qty: string;
  base_qty: string;
  qty_received_base: string;
  qty_billed: string;
  unit_price: string;
  disc_pct: string;
  tax_amount: string;
  line_total: string;
}

export interface WarehouseRow {
  id: string;
  branch_id: string;
  code: string;
  name: string;
  warehouse_type: string;
  allow_negative: boolean;
}

export interface StockBalanceRow {
  warehouse_id: string;
  warehouse_code: string;
  item_id: string;
  sku: string;
  item_name: string;
  base_uom_code: string;
  batch_no: string;
  qty_on_hand: string;
  qty_reserved: string;
  qty_available_atp: string;
  moving_avg_cost: string;
  stock_value: string;
}

export interface StockDocumentRow {
  id: string;
  doc_no: string;
  doc_type: string;
  status: string;
  posting_date: string;
  source_warehouse_id: string | null;
  target_warehouse_id: string | null;
  partner_id: string | null;
  source_doctype: string | null;
  source_id: string | null;
  gl_posted: boolean;
}

export interface StockLedgerRow {
  id: string;
  posting_date: string;
  posting_datetime: string;
  voucher_doctype: string;
  voucher_no: string;
  warehouse_id: string;
  item_id: string;
  batch_no: string;
  tx_qty: string;
  base_qty_change: string;
  qty_after_tx: string;
  valuation_rate_base: string;
  stock_value_diff: string;
  is_reversal: boolean;
  is_adjustment: boolean;
}

export interface InventoryReconciliation {
  is_reconciled: boolean;
  subledger_stock_value: string;
  gl_inventory_asset_balance: string;
  variance: string;
}

export interface InvoiceRow {
  id: string;
  invoice_no: string;
  invoice_direction: 'AR_SALES' | 'AP_PURCHASE';
  invoice_kind: string;
  partner_id: string;
  partner_name: string;
  invoice_date: string;
  due_date: string;
  currency: string;
  exchange_rate: string;
  status: string;
  grand_total: string;
  outstanding_amount: string;
  gl_posted: boolean;
  three_way_match_ok: boolean | null;
}

export interface AgingRow {
  partner_id: string;
  partner_code: string;
  partner_name: string;
  current_not_due: string;
  days_1_30: string;
  days_31_60: string;
  days_over_60: string;
  total_outstanding: string;
}

export interface InvoicingReconciliation {
  is_reconciled: boolean;
  ar_subledger: string;
  ar_gl_control: string;
  ar_variance: string;
  ap_subledger: string;
  ap_gl_control: string;
  ap_variance: string;
}

export interface CoaAccountRow {
  id: string;
  parent_id: string | null;
  code: string;
  name: string;
  root_type: 'ASSET' | 'LIABILITY' | 'EQUITY' | 'REVENUE' | 'EXPENSE';
  account_role: string;
  is_group: boolean;
  is_frozen: boolean;
  is_active: boolean;
}

export interface DeterminationRuleRow {
  id: string;
  event_key: string;
  branch_id: string | null;
  warehouse_id: string | null;
  item_category_id: string | null;
  partner_group: string | null;
  payment_method: string | null;
  target_account_id: string;
  account_code: string;
  account_name: string;
}

export interface TrialBalanceAccount {
  account_id: string;
  account_code: string;
  account_name: string;
  root_type: string;
  account_role: string;
  total_debit: string;
  total_credit: string;
  net_balance: string;
}

export interface TrialBalanceResponse {
  period: { from_date: string; to_date: string };
  is_balanced: boolean;
  total_debit: string;
  total_credit: string;
  accounts: TrialBalanceAccount[];
}

export interface AuditLogRow {
  id: string;
  action: string;
  doctype: string;
  document_id: string;
  actor_user_id: string | null;
  actor_email: string | null;
  actor_name: string | null;
  diff_json: Record<string, unknown> | string;
  created_at: string;
}

export interface ApiScope {
  token: string;
  companyId?: string | null;
  branchId?: string | null;
}
