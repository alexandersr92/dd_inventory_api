# DipleBill promotions and wholesale pricing

## Scope and architecture

The authoritative implementation belongs in `alexandersr92/dd_inventory_api` (Laravel), with presentation/contracts in `ReneNieto/DipleBill` (Admin), `alexandersr92/DipleBill-seller` (Seller), and `alexandersr92/diplebill-core` (shared TypeScript contracts). The marketing/landing repo has no billing surface and is out of scope.

Existing flows to preserve: standard product `price`; registered `clients`; invoice/draft/proforma/invoice replacement flows; `invoice_details` snapshots; per-store inventory movement, including gifts; seller offline queues. Draft/proforma creation does not move stock. Issued invoices and replacement/reversal do. Historical issued invoices must not be repriced from current product/promotion settings.

## Conservative business defaults

- Wholesale is an explicit selectable tier for an invoice line and requires a real, same-organization registered `client_id`. A typed client name/“Consumidor Final” never qualifies. Registered status alone does not silently change the price.
- A sale uses at most one promotion per eligible line by default; do not stack promotion discounts with wholesale or another promotion unless a future explicit rule allows it. When several are eligible, resolve by explicit admin priority then stable promotion UUID; the API returns the selected promotion and reason. Manual invoice discount remains a separate existing invoice-level adjustment.
- Promotion date bounds are inclusive local business dates; tenant setting/timezone is authoritative (fallback `America/Managua`). Persist UTC instants, with end date mapped to the last instant of the local day. Quotes are revalidated on issue.
- Gifts are visible in invoice detail at zero sell price, retain their product/inventory identity, and move stock only when an invoice is issued. Do not hide gifts as unnamed free-form concepts.
- Amounts are clamped at zero and rounded once to two decimal places at the line calculation boundary. Reject malformed/negative quantities, unsupported cross-tenant IDs and invalid rules.

## Proposed schema / migrations

1. `2026_12_29_000001_add_wholesale_price_to_products_table`: nullable `decimal(12,2) wholesale_price`, constrained `>= 0` by request validation (and DB check where supported); down removes only this column.
2. `2026_12_29_000002_create_promotions_table`: UUID PK, `organization_id` FK, name, `type` (`percentage`, `fixed_amount`, `buy_x_get_x`, `buy_x_get_y`), status, `starts_at`/`ends_at` UTC timestamps, integer priority, `value` decimal nullable, `buy_quantity` decimal nullable, `buy_product_id`/`reward_product_id` nullable same-tenant product FKs, `reward_quantity` decimal nullable, `created_by`, timestamps and indexes on `(organization_id,status,starts_at,ends_at)` and scoped products. Use tenant-scoped relation validation in requests; a FK by ID alone is not sufficient tenancy validation.
3. `2026_12_29_000003_add_price_rule_snapshot_to_invoice_details_table`: nullable `price_tier` (`retail`/`wholesale`/`promotion`/`gift`), `promotion_id` nullable `nullOnDelete`, and JSON `pricing_snapshot` containing the applied rule name/type/rule values and calculated per-line discount. Snapshot is authoritative for issued invoices when the live promotion is changed or deleted. Existing rows remain `retail`/null and keep their current totals.

## API contracts and task sequence

1. **DB/model/validation:** update `Product` fillable/cast/resource plus create/update requests. Add tenant-scoped `Promotion` model, enum/rules, migrations and CRUD authorization. Reject a discount percentage outside 0–100, fixed amount <= 0, inverted dates, missing/irrelevant rule fields, cross-org products, and reward product equal to a missing/nonexistent item.
2. **Admin setup endpoints:** add under the authenticated v1 route group and product/invoice module permission boundaries:
   - `GET /v1/promotions?status=&active_at=` → paginated `{data:[promotion...]}`
   - `POST /v1/promotions`, `GET /v1/promotions/{id}`, `PUT /v1/promotions/{id}`, `DELETE /v1/promotions/{id}` → `{data:{id,name,type,status,priority,starts_at,ends_at,value,buy_quantity,buy_product_id,reward_product_id,reward_quantity}}`
   - Product resource adds `wholesale_price: number|null`.
3. **Pricing service + preview endpoint:** introduce one server-authoritative calculator used by draft, proforma, direct issue, convert and replace. `POST /v1/invoices/quote` accepts `{client_id:null|string,store_id,invoice_date,products:[{product_id,inventory_id,quantity,price_tier:'retail'|'wholesale',promotion_id?:string}]}`. The server resolves base price, validates registered same-org client for wholesale, evaluates promotion/date/product/quantity/stock scope, and returns `{data:{items:[{product_id,quantity,unit_price,price_tier,promotion:{id,name,type}|null,discount,gift_items:[{product_id,inventory_id,quantity,unit_price:0,promotion_id}]}],total,discount,tax,grand_total,requires_requote:boolean}}`. `price`, `discount`, `total`, and `grand_total` submitted by the client are display-only; server recomputes on save/issue.
4. **Promotion math:** `percentage` applies to eligible product line base total; `fixed_amount` means fixed amount off that line (capped at base total); `buy_x_get_x` creates quantity `floor(eligible_qty/(buy_qty+reward_qty))*reward_qty` as zero-price same-product gift rows; `buy_x_get_y` creates reward quantity `floor(eligible_qty/buy_qty)*reward_qty` on configured reward product. Threshold calculation is deterministic across duplicate lines for the same product. Discount is not negative and only one selected rule applies per qualifying product/cart line.
5. **Invoice snapshot/stock/idempotence:** use DB transaction, lock promotion/product/inventory rows at issue, reject insufficient stock for reward products under existing negative-stock policy, persist price tier and rule snapshot with each detail. Draft saves may store a quote snapshot but do not mutate stock. Conversion always requotes/validates and surfaces a 409/requote response if currently applied rule, unit price, line composition, or grand total changed; require cashier confirmation at UI. Idempotent offline sync must not silently apply an unverified promotion; offline sales may keep the cached retail/explicit wholesale quote but server validates registration, price and current rule on sync, returning conflict for seller review. Avoid changing established credit/abono behavior.
6. **Admin UI:** add a promotions list/create/edit/status screen, required type-specific form fields, start/end date and priority, product/reward selectors, clear rule explanation and active/inactive state; add optional wholesale price to product create/edit. For edited replacement invoice, preserve all original snapshots on old invoice and recalculate only the new replacement according to the explicit quote confirmed by user.
7. **Seller UI + shared Core:** extend shared product/promotion/quote/invoice detail types and API client; show line tier and selected discount, let cashier choose wholesale only after registered client is selected, show zero-price gifts with their stock-bearing SKU, and require explicit confirmation on preview and changed totals. Never expose wholesale on public/walk-in sales. Offline state clearly labels promotion as “pendiente de validar” and avoids promising a server-only active promo.

## Test / rollout matrix

- Migration up/down on fresh and existing DB; null wholesale prices preserve retail behavior; tenant scoping; permissions/CRUD and invalid payloads.
- Calculator tests: percent, fixed cap, BOGO same product (including multiple groups/decimals), buy X get Y, duplicate lines, one winning priority/tie, no stacking, disabled/future/expired boundaries and timezone end-of-day, deleted/changed rule snapshot, manual discount, cents rounding/no-negative-total, same-tenant registered vs walk-in/typed name/cross-tenant client.
- API feature tests: preview, draft save/update, proforma, direct issued invoice, convert and replacement; server ignores forged price/discount/total; stock not moved for draft/proforma; issue removes paid and reward inventory; insufficient reward stock rejects atomically; lock contention/duplicate offline reference; reversal/restock retains original invoice snapshot; credit/initial abono unchanged.
- UI tests: form validation and tier visibility, preview, changed-price confirmation, gift row, offline conflict; `npm test`/`npm run build` for Admin, Seller and Core, `php artisan test` for API (including invoice draft/proforma/free-item/replace suites).
- Rollout: take ordinary backup per deployment procedure; deploy compatible nullable additive migrations and API first; deploy Core package/release then Admin/Seller; smoke-test one staged registered-client wholesale invoice, one walk-in rejection, each promotion class, and gift stock movement; enable feature only after checks. Rollback is UI disable/feature flag and additive migration rollback only if no saved snapshots/references. Never run production migrations/deployments or modify real customer/invoice rows without a separate explicit authorization.

## Implementation checklist/status

- [x] Inspect Core/API/Admin/Seller/Landing split and local working-tree state.
- [x] Identify API draft, direct issue, conversion, replacement, inventory, and offline paths; confirm Seller repository identity.
- [x] Create isolated clean API/Core/Admin/Seller clones from current `main`, each on `feat/promotions-wholesale`; no original working trees modified.
- [x] Record architecture and detailed rollout/test plan in this file.
- [x] Implement additive schema, API promotion CRUD/quote and pricing integration, Admin configuration/checkout, and shared Core contracts in isolated branches. Seller integration is coordinated separately.
- [x] Run Core build, Admin build/type checks and tests; API real MySQL regression and promotion quote/issue/reversal checks in disposable database.
- [ ] Before release, validate final combined staging UI with the Seller PR, expired-rule draft conversion, credit/multiple-payment, alternate store inventory, gift stock shortages, duplicate lines, replacement/receipt rendering and offline replay. Draft PRs intentionally remain unmerged.
- [x] Deliver only isolated feature branches; no production migration, main merge or deployment performed.

## Known implementation risks

- Existing invoice endpoints accept client-calculated totals and line prices; replacing all relevant entry points is required for authoritative pricing. A change limited to the drafts endpoint is unsafe/incomplete.
- Existing free-item invoice detail rows have no product/inventory identity, so they cannot represent a real gift with stock movement. Gifts need a product-backed, zero-priced detail path.
- Invoice cancellation/replacement and credit-abono reversal interact with inventory and balances. Pricing changes must not modify past issued data or old credit behavior; replacement must use a new confirmed snapshot.
- Seller has an offline queue; current promotions cannot be verified without API. This is intentionally a conflict/review path, not a reason to claim offline promotion validity.
- First implementation retains existing manually entered retail prices for compatibility; pricing rules, wholesale eligibility and gifts are resolved by the server. Payment confirmation uses optional `pricing_expected_total` to reject changed quotes on issue. Promotions are evaluated at current business time rather than a caller-supplied backdate. Additional line-level eligibility/stacking and UI QA remain release gates.
