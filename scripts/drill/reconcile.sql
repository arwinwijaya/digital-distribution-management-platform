-- Reconciliation figures for the representative backup/restore drill (PostgreSQL, read-only).
--
-- Usage (one row per check, "name|value", sorted, deterministic, comparable between source and restored database):
--   psql -v ON_ERROR_STOP=1 -At -F'|' -d <database> -f scripts/drill/reconcile.sql > figures.txt
--   diff figures.pre.txt figures.post.txt          -- must be empty after a faithful restore
--   grep '^invariant\.' figures.txt | awk -F'|' '$2 != 0'   -- must be empty: every invariant is a violation count
--
-- Naming: `rows.*` row counts, `hash.*` content fingerprint of every table, `inv.*`/`pay.*`/`credit.*`/`stock.*`/`cancel.*`/
-- `pos.*`/`audit.*`/`seq.*`/`schema.*` business and structural figures, and `invariant.*` = number of violations (0 expected).
-- Nothing here depends on time, OIDs, sizes or physical row order.
--
-- Definitions follow the application code:
--   effective payment      payments.status = 'completed' (the only financially effective state, PaymentService)
--   credit exposure        CreditLimitService: per outlet, sum over orders in status New/Confirmed/Delivered/Partially Paid of
--                          max(0, round(total*100) - round(paid*100)) cents; no credit_limits row = unlimited
--   stock ledger           stock_movements is append-only and products.stock_quantity is the balance of record
--   B2B cancellation       order_cancellation rows point at the order_deduction they reverse (reverses_movement_id, unique)

with
-- ---------------------------------------------------------------- structural helpers
tbl as (
    select c.relname as t
    from pg_class c
    join pg_namespace n on n.oid = c.relnamespace
    where n.nspname = 'public' and c.relkind = 'r'
),
rowcounts as (
    select 'rows.' || t as name,
           (xpath('/row/c/text()', query_to_xml(format('select count(*) as c from public.%I', t), false, true, '')))[1]::text as value
    from tbl
),
-- content fingerprint of every table: md5 over the sorted text form of every row (all columns)
hashes as (
    select 'hash.' || t as name,
           (xpath('/row/c/text()', query_to_xml(
               format('select coalesce(md5(string_agg(x::text, E''\n'' order by x::text)), ''empty'') as c from public.%I x', t),
               false, true, '')))[1]::text as value
    from tbl
),
fks as (
    select con.conname, cl.relname as child, pcl.relname as parent, con.conkey, con.confkey, con.conrelid, con.confrelid, con.convalidated
    from pg_constraint con
    join pg_class cl on cl.oid = con.conrelid
    join pg_namespace n on n.oid = cl.relnamespace
    join pg_class pcl on pcl.oid = con.confrelid
    where con.contype = 'f' and n.nspname = 'public'
),
fk_orphans as (
    select 'invariant.fk_orphans.' || child || '.' || conname as name,
           (xpath('/row/c/text()', query_to_xml(
               format('select count(*) as c from public.%I c where %s and not exists (select 1 from public.%I p where %s)',
                      child,
                      (select string_agg(format('c.%I is not null', a.attname), ' and ' order by k.ord)
                         from unnest(f.conkey) with ordinality k(attnum, ord)
                         join pg_attribute a on a.attrelid = f.conrelid and a.attnum = k.attnum),
                      parent,
                      (select string_agg(format('p.%I = c.%I', pa.attname, ca.attname), ' and ' order by k.ord)
                         from unnest(f.conkey) with ordinality k(attnum, ord)
                         join unnest(f.confkey) with ordinality fk(attnum, ord) on fk.ord = k.ord
                         join pg_attribute ca on ca.attrelid = f.conrelid and ca.attnum = k.attnum
                         join pg_attribute pa on pa.attrelid = f.confrelid and pa.attnum = fk.attnum)),
               false, true, '')))[1]::text as value
    from fks f
),
seqs as (
    select s.relname as seq, t.relname as tbl, a.attname as col
    from pg_class s
    join pg_namespace n on n.oid = s.relnamespace
    join pg_depend d on d.objid = s.oid and d.deptype in ('a', 'i')
    join pg_class t on t.oid = d.refobjid
    join pg_attribute a on a.attrelid = t.oid and a.attnum = d.refobjsubid
    where s.relkind = 'S' and n.nspname = 'public'
),
seqstate as (
    select q.seq, q.tbl, q.col, ps.last_value,
           coalesce((xpath('/row/c/text()', query_to_xml(format('select coalesce(max(%I), 0) as c from public.%I', q.col, q.tbl), false, true, '')))[1]::text::bigint, 0) as maxv
    from seqs q
    left join pg_sequences ps on ps.schemaname = 'public' and ps.sequencename = q.seq
),
-- ---------------------------------------------------------------- order-level effective payments
eff as (
    select order_id, sum(amount) as paid, count(*) as n
    from payments where status = 'completed' group by order_id
),
-- credit exposure exactly as CreditLimitService defines it (cents)
outstanding as (
    select outlet_id, sum(greatest(0, round(total_amount * 100) - round(paid_amount * 100)))::bigint as cents
    from orders
    where status in ('New', 'Confirmed', 'Delivered', 'Partially Paid')
    group by outlet_id
),
credit as (
    select cl.outlet_id, round(cl.limit_amount * 100)::bigint as limit_cents, coalesce(o.cents, 0) as out_cents
    from credit_limits cl
    left join outstanding o on o.outlet_id = cl.outlet_id
),
checks(name, value) as (
    -- ===== row counts of the key tables (named, in addition to the dynamic rows.* for every table)
    select 'count.users', count(*)::text from users
    union all select 'count.outlets', count(*)::text from outlets
    union all select 'count.products', count(*)::text from products
    union all select 'count.orders', count(*)::text from orders
    union all select 'count.orders.b2b', count(*)::text from orders where source = 'b2b'
    union all select 'count.orders.pos', count(*)::text from orders where source = 'pos'
    union all select 'count.order_items', count(*)::text from order_items
    union all select 'count.invoices', count(*)::text from invoices
    union all select 'count.payments', count(*)::text from payments
    union all select 'count.payment_reversals', count(*)::text from payment_reversals
    union all select 'count.deliveries', count(*)::text from deliveries
    union all select 'count.stock_movements', count(*)::text from stock_movements
    union all select 'count.pos_refunds', count(*)::text from pos_refunds
    union all select 'count.credit_limits', count(*)::text from credit_limits
    union all select 'count.audit_logs', count(*)::text from audit_logs
    union all select 'count.sales_channels', count(*)::text from sales_channels
    union all select 'count.products.with_barcode', count(*)::text from products where barcode is not null
    union all select 'users.role.' || role, count(*)::text from users group by role
    union all select 'orders.status.' || source || '.' || status, count(*)::text from orders group by source, status
    union all select 'invoices.status.' || status, count(*)::text from invoices group by status
    union all select 'deliveries.status.' || status, count(*)::text from deliveries group by status
    union all select 'payments.status.' || status, count(*)::text from payments group by status

    -- ===== effective payments vs invoice paid amounts, invoice balances
    union all select 'pay.effective.count', count(*)::text from payments where status = 'completed'
    union all select 'pay.effective.amount', coalesce(sum(amount), 0)::text from payments where status = 'completed'
    union all select 'pay.effective.amount.b2b', coalesce(sum(p.amount), 0)::text from payments p join orders o on o.id = p.order_id where p.status = 'completed' and o.source = 'b2b'
    union all select 'pay.effective.amount.pos', coalesce(sum(p.amount), 0)::text from payments p join orders o on o.id = p.order_id where p.status = 'completed' and o.source = 'pos'
    union all select 'pay.reversed.amount', coalesce(sum(amount), 0)::text from payments where status = 'reversed'
    union all select 'pay.pending.amount', coalesce(sum(amount), 0)::text from payments where status = 'pending_verification'
    union all select 'inv.total.amount', coalesce(sum(total_amount), 0)::text from invoices
    union all select 'inv.paid.amount', coalesce(sum(paid_amount), 0)::text from invoices
    union all select 'inv.balance.amount.open', coalesce(sum(balance_amount), 0)::text from invoices where status in ('unpaid', 'partially_paid')
    union all select 'inv.balance.amount.open.b2b', coalesce(sum(i.balance_amount), 0)::text from invoices i join orders o on o.id = i.order_id where i.status in ('unpaid', 'partially_paid') and o.source = 'b2b'
    union all select 'inv.orders.paid_amount', coalesce(sum(paid_amount), 0)::text from orders
    union all select 'invariant.invoice_paid_vs_effective_payments',
        count(*)::text from invoices i left join eff e on e.order_id = i.order_id
        where i.status <> 'cancelled' and round(i.paid_amount * 100) <> round(coalesce(e.paid, 0) * 100)
    union all select 'invariant.order_paid_vs_effective_payments',
        count(*)::text from orders o left join eff e on e.order_id = o.id
        where round(o.paid_amount * 100) <> round(coalesce(e.paid, 0) * 100)
    union all select 'invariant.invoice_balance_not_total_minus_paid',
        count(*)::text from invoices where status <> 'cancelled' and round(balance_amount * 100) <> round((total_amount - paid_amount) * 100)
    union all select 'invariant.cancelled_invoice_with_balance',
        count(*)::text from invoices where status = 'cancelled' and balance_amount <> 0
    union all select 'invariant.invoice_status_inconsistent',
        count(*)::text from invoices
        where status <> 'cancelled'
          and status <> case when paid_amount = total_amount and total_amount > 0 then 'paid' when paid_amount > 0 then 'partially_paid' else 'unpaid' end
    union all select 'invariant.effective_payments_exceed_invoice_total',
        count(*)::text from invoices i join eff e on e.order_id = i.order_id where round(e.paid * 100) > round(i.total_amount * 100)
    union all select 'invariant.reversed_payment_without_reversal_record',
        count(*)::text from payments p where p.status = 'reversed' and not exists (select 1 from payment_reversals r where r.payment_id = p.id)
    union all select 'invariant.reversal_record_for_non_reversed_payment',
        count(*)::text from payment_reversals r join payments p on p.id = r.payment_id where p.status <> 'reversed'
    union all select 'invariant.effective_payment_without_verification_trail',
        count(*)::text from payments p where p.status = 'completed' and p.verification_source is not null and p.verified_at is null
    union all select 'invariant.maker_checker_verifier_is_recorder',
        count(*)::text from payments where verification_source = 'reviewer' and verified_by = recorded_by
    union all select 'invariant.maker_checker_reverser_is_recorder_or_verifier',
        count(*)::text from payment_reversals r join payments p on p.id = r.payment_id where r.reversed_by in (p.recorded_by, p.verified_by)
    union all select 'invariant.new_order_with_invoice_or_payment',
        count(*)::text from orders o where o.status = 'New' and (exists (select 1 from invoices i where i.order_id = o.id) or exists (select 1 from payments p where p.order_id = o.id))

    -- ===== receivables and credit-limit consumption (application definition)
    union all select 'credit.limits.count', count(*)::text from credit
    union all select 'credit.limits.sum', coalesce(sum(limit_cents), 0)::text from credit
    union all select 'credit.outstanding.sum.limited_outlets', coalesce(sum(out_cents), 0)::text from credit
    union all select 'credit.outstanding.sum.all_outlets', coalesce(sum(cents), 0)::text from outstanding
    union all select 'credit.outlets_over_limit', count(*)::text from credit where out_cents > limit_cents
    union all select 'credit.outlets_with_outstanding', count(*)::text from credit where out_cents > 0
    union all select 'credit.outlet.' || lpad(outlet_id::text, 6, '0'), limit_cents || '/' || out_cents || '/' || greatest(0, limit_cents - out_cents) from credit
    union all select 'invariant.receivable_vs_invoice_balance',
        count(*)::text from orders o join invoices i on i.order_id = o.id
        where o.status in ('Confirmed', 'Delivered', 'Partially Paid')
          and round(o.total_amount * 100) - round(o.paid_amount * 100) <> round(i.balance_amount * 100)
    union all select 'invariant.credit_outlet_missing',
        count(*)::text from credit_limits cl where not exists (select 1 from outlets o where o.id = cl.outlet_id)

    -- ===== stock balance vs ledger
    union all select 'stock.total_units', coalesce(sum(stock_quantity), 0)::text from products
    union all select 'stock.movement.' || type || '.rows', count(*)::text from stock_movements group by type
    union all select 'stock.movement.' || type || '.units', sum(quantity_change)::text from stock_movements group by type
    union all select 'invariant.stock_balance_vs_ledger_sum',
        count(*)::text from products p
        where p.stock_quantity <> coalesce((select sum(m.quantity_change) from stock_movements m where m.product_id = p.id), 0)
    union all select 'invariant.stock_last_balance_after',
        count(*)::text from products p
        join lateral (select balance_after from stock_movements m where m.product_id = p.id order by m.id desc limit 1) l on true
        where p.stock_quantity <> l.balance_after
    union all select 'invariant.stock_running_balance',
        count(*)::text from (
            select balance_after, sum(quantity_change) over (partition by product_id order by id) as running from stock_movements
        ) r where r.balance_after <> r.running
    union all select 'invariant.stock_negative_balance', count(*)::text from products where stock_quantity < 0
    union all select 'invariant.b2b_deduction_vs_items',
        count(*)::text from orders o
        where o.source = 'b2b' and o.status <> 'Cancelled'
          and coalesce((select sum(m.quantity_change) from stock_movements m where m.type = 'order_deduction' and m.reference_type = 'order' and m.reference_id = o.id), 0)
              <> -coalesce((select sum(oi.quantity) from order_items oi where oi.order_id = o.id), 0)

    -- ===== B2B cancellation compensation (BD-08)
    union all select 'cancel.orders', count(*)::text from orders where source = 'b2b' and status = 'Cancelled'
    union all select 'cancel.compensation.rows', count(*)::text from stock_movements where type = 'order_cancellation'
    union all select 'cancel.compensation.units', coalesce(sum(quantity_change), 0)::text from stock_movements where type = 'order_cancellation'
    union all select 'cancel.orders.with_compensation', count(distinct reference_id)::text from stock_movements where type = 'order_cancellation'
    union all select 'invariant.cancel_duplicate_compensation',
        count(*)::text from (select reverses_movement_id from stock_movements where reverses_movement_id is not null group by 1 having count(*) > 1) d
    union all select 'invariant.cancel_compensation_not_matching_original',
        count(*)::text from stock_movements c
        left join stock_movements o on o.id = c.reverses_movement_id
        where c.type = 'order_cancellation'
          and (o.id is null or o.type <> 'order_deduction' or o.product_id <> c.product_id or o.quantity_change <> -c.quantity_change
               or o.reference_id is distinct from c.reference_id)
    union all select 'invariant.cancel_reverses_on_non_cancellation_row',
        count(*)::text from stock_movements where reverses_movement_id is not null and type <> 'order_cancellation'
    union all select 'invariant.cancel_uncompensated_deduction',
        count(*)::text from stock_movements d join orders o on o.id = d.reference_id and d.reference_type = 'order'
        where d.type = 'order_deduction' and o.status = 'Cancelled'
          and not exists (select 1 from stock_movements c where c.reverses_movement_id = d.id)
    union all select 'invariant.cancel_compensation_for_non_cancelled_order',
        count(*)::text from stock_movements c join orders o on o.id = c.reference_id
        where c.type = 'order_cancellation' and o.status <> 'Cancelled'
    union all select 'invariant.cancel_with_payment_rows',
        count(*)::text from orders o where o.status = 'Cancelled' and exists (select 1 from payments p where p.order_id = o.id)

    -- ===== POS sales vs refunds (sale and collection restate the original period on refund, D8)
    union all select 'pos.sales.count', count(*)::text from orders where source = 'pos'
    union all select 'pos.sales.total', coalesce(sum(total_amount), 0)::text from orders where source = 'pos'
    union all select 'pos.sales.delivery_fee.total', coalesce(sum(d.delivery_fee), 0)::text from pos_delivery_details d
    union all select 'pos.refunds.count', count(*)::text from pos_refunds
    union all select 'pos.refunds.amount', coalesce(sum(amount), 0)::text from pos_refunds
    union all select 'pos.refunds.units_restocked', coalesce(sum(quantity_restocked), 0)::text from pos_refund_items
    union all select 'pos.refunds.units_sold', coalesce(sum(quantity_sold), 0)::text from pos_refund_items
    union all select 'pos.net_sales.restated', (coalesce(sum(total_amount), 0))::text
        from orders o where o.source = 'pos' and not exists (select 1 from pos_refunds r where r.order_id = o.id)
    union all select 'pos.sales.by_method.' || p.payment_method || '.count', count(*)::text from payments p join orders o on o.id = p.order_id where o.source = 'pos' group by p.payment_method
    union all select 'pos.sales.by_method.' || p.payment_method || '.amount', sum(p.amount)::text from payments p join orders o on o.id = p.order_id where o.source = 'pos' group by p.payment_method
    union all select 'pos.deliveries.returns_recorded', count(*)::text from pos_delivery_returns
    union all select 'pos.buyer_details', count(*)::text from pos_buyer_details
    union all select 'invariant.pos_order_payment_invoice_cardinality',
        count(*)::text from orders o
        where o.source = 'pos'
          and ((select count(*) from payments p where p.order_id = o.id) <> 1 or (select count(*) from invoices i where i.order_id = o.id) <> 1)
    union all select 'invariant.pos_order_total_vs_items_and_fee',
        count(*)::text from orders o
        where o.source = 'pos'
          and round(o.total_amount * 100) <> round((coalesce((select sum(subtotal) from order_items i where i.order_id = o.id), 0)
                                                     + coalesce((select delivery_fee from pos_delivery_details d where d.order_id = o.id), 0)) * 100)
    union all select 'invariant.pos_order_status_not_paid', count(*)::text from orders where source = 'pos' and status <> 'Paid'
    union all select 'invariant.pos_refund_vs_payment',
        count(*)::text from pos_refunds r join payments p on p.id = r.payment_id
        where p.status <> 'completed' or p.order_id <> r.order_id or round(p.amount * 100) <> round(r.amount * 100)
    union all select 'invariant.pos_refund_restoration_mismatch',
        count(*)::text from pos_refunds r
        where (select count(*) from stock_movements m where m.type = 'pos_refund' and m.reference_type = 'pos_refund' and m.reference_id = r.id)
              <> (select count(*) from pos_refund_items i where i.pos_refund_id = r.id and i.quantity_restocked > 0)
           or coalesce((select sum(m.quantity_change) from stock_movements m where m.type = 'pos_refund' and m.reference_type = 'pos_refund' and m.reference_id = r.id), 0)
              <> coalesce((select sum(i.quantity_restocked) from pos_refund_items i where i.pos_refund_id = r.id), 0)
    union all select 'invariant.pos_refund_item_exceeds_sold',
        count(*)::text from pos_refund_items where quantity_restocked > quantity_sold
    union all select 'invariant.pos_refund_movement_without_refund',
        count(*)::text from stock_movements m where m.type = 'pos_refund' and not exists (select 1 from pos_refunds r where r.id = m.reference_id)
    union all select 'invariant.pos_sale_ledger_vs_items',
        count(*)::text from orders o
        where o.source = 'pos'
          and coalesce((select sum(m.quantity_change) from stock_movements m where m.type = 'pos_sale' and m.reference_type = 'order' and m.reference_id = o.id), 0)
              <> -coalesce((select sum(i.quantity) from order_items i where i.order_id = o.id), 0)
    union all select 'invariant.pos_refunds_per_order_gt_one',
        count(*)::text from (select order_id from pos_refunds group by order_id having count(*) > 1) d
    union all select 'invariant.pos_refund_while_delivery_in_progress',
        count(*)::text from pos_refunds r join deliveries d on d.order_id = r.order_id where d.status in ('assigned', 'in_progress')
    union all select 'invariant.delivery_per_order_gt_one',
        count(*)::text from (select order_id from deliveries group by order_id having count(*) > 1) d

    -- ===== audit log
    union all select 'audit.count', count(*)::text from audit_logs
    union all select 'audit.action.' || action || '.' || result, count(*)::text from audit_logs group by action, result
    union all select 'audit.trigger.present',
        count(*)::text from pg_trigger t join pg_class c on c.oid = t.tgrelid
        where c.relname = 'audit_logs' and t.tgname = 'audit_logs_guard_trigger' and not t.tgisinternal and t.tgenabled = 'O'
    union all select 'audit.guard_function.present', count(*)::text from pg_proc where proname = 'audit_logs_guard'
    union all select 'invariant.audit_trigger_missing',
        (1 - count(*))::text from pg_trigger t join pg_class c on c.oid = t.tgrelid
        where c.relname = 'audit_logs' and t.tgname = 'audit_logs_guard_trigger' and not t.tgisinternal and t.tgenabled = 'O'
    union all select 'invariant.audit_guard_function_missing', (1 - count(*))::text from pg_proc where proname = 'audit_logs_guard'
    union all select 'schema.triggers.user_defined',
        coalesce(string_agg(c.relname || '.' || t.tgname, ',' order by c.relname, t.tgname), '')
        from pg_trigger t join pg_class c on c.oid = t.tgrelid join pg_namespace n on n.oid = c.relnamespace
        where n.nspname = 'public' and not t.tgisinternal

    -- ===== structure, referential integrity, sequences
    union all select 'schema.tables', count(*)::text from tbl
    union all select 'schema.foreign_keys', count(*)::text from fks
    union all select 'schema.constraints.total', count(*)::text from pg_constraint con join pg_namespace n on n.oid = con.connamespace where n.nspname = 'public'
    union all select 'schema.indexes', count(*)::text from pg_indexes where schemaname = 'public'
    union all select 'schema.sequences', count(*)::text from seqs
    union all select 'invariant.constraints_not_validated',
        count(*)::text from pg_constraint con join pg_namespace n on n.oid = con.connamespace where n.nspname = 'public' and not con.convalidated
    union all select 'invariant.invalid_indexes',
        count(*)::text from pg_index i join pg_class c on c.oid = i.indrelid join pg_namespace n on n.oid = c.relnamespace where n.nspname = 'public' and not i.indisvalid
    union all select 'seq.' || seq || '.last_value', coalesce(last_value::text, 'null') from seqstate
    union all select 'invariant.sequence_behind_max_of_column', count(*)::text from seqstate where coalesce(last_value, 0) < maxv
)
select name, value from (
    select name, value from rowcounts
    union all select name, value from hashes
    union all select name, value from fk_orphans
    union all select name, value from checks
) all_figures
order by name collate "C";
