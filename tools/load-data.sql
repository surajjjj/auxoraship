-- Fills the demo company with 100,000 orders and about 85,000 shipments, to measure speed. Never run it on a real database.
-- Use: psql -v ON_ERROR_STOP=1 -v email=demo2@example.com -f tools/load-data.sql <a copy of the database>
begin;
create temp table t as select m.tenant_id as id from memberships m join users u on u.id = m.user_id where u.email = :'email' limit 1;
create temp table tpl as select o.*, row_number() over (order by placed_at) - 1 as k, count(*) over () as c from orders o where tenant_id = (select id from t);
create temp table n as select g, gen_random_uuid() as oid, gen_random_uuid() as sid, gen_random_uuid() as aid, x.id as src, now() - (g % 129600) * interval '1 minute' as at
  from generate_series(1, 100000) g join tpl x on x.k = g % x.c;
insert into orders (id,tenant_id,sales_channel_id,customer_id,external_order_id,order_number,status,fulfillment_status,payment_method,payment_status,currency,subtotal_minor,discount_minor,shipping_minor,tax_minor,total_minor,cod_amount_minor,warehouse_id,placed_at,tags,created_at)
  select n.oid,o.tenant_id,o.sales_channel_id,o.customer_id,'L'||g,'L'||g,o.status,o.fulfillment_status,o.payment_method,o.payment_status,o.currency,o.subtotal_minor,o.discount_minor,o.shipping_minor,o.tax_minor,o.total_minor,o.cod_amount_minor,o.warehouse_id,n.at,o.tags,n.at from n join orders o on o.id = n.src;
insert into order_items (tenant_id,order_id,sku_id,external_item_id,name,quantity,fulfilled_quantity,unit_price_minor,discount_minor,tax_minor,total_minor,hsn_code)
  select i.tenant_id,n.oid,i.sku_id,i.external_item_id,i.name,i.quantity,i.fulfilled_quantity,i.unit_price_minor,i.discount_minor,i.tax_minor,i.total_minor,i.hsn_code from n join order_items i on i.order_id = n.src;
insert into order_addresses (tenant_id,order_id,type,name,phone_e164,line1,line2,landmark,city,state,postal_code,country,quality)
  select a.tenant_id,n.oid,a.type,a.name,'+9198'||lpad((g*7919%100000000)::text,8,'0'),a.line1,a.line2,a.landmark,a.city,a.state,a.postal_code,a.country,a.quality from n join order_addresses a on a.order_id = n.src;
create temp table s as select distinct on (order_id) * from shipments where tenant_id = (select id from t) and direction = 'forward' order by order_id, created_at;
insert into shipments (id,tenant_id,order_id,warehouse_id,courier_service_id,number,direction,status,payment_method,cod_amount_minor,declared_value_minor,currency,provider_shipment_id,provider_confirmed_at,chargeable_weight_g,promised_delivery_on,picked_up_at,delivered_at,created_at,is_test)
  select n.sid,s.tenant_id,n.oid,s.warehouse_id,s.courier_service_id,'L-'||g,s.direction,s.status,s.payment_method,s.cod_amount_minor,s.declared_value_minor,s.currency,null,n.at + interval '1 hour',s.chargeable_weight_g,(n.at + interval '5 days')::date,case when s.picked_up_at is not null then n.at + interval '1 day' end,case when s.delivered_at is not null then n.at + interval '4 days' end,n.at + interval '1 hour',false from n join s on s.order_id = n.src;
insert into packages (tenant_id,shipment_id,sequence,weight_g,length_mm,width_mm,height_mm,barcode)
  select p.tenant_id,n.sid,p.sequence,p.weight_g,p.length_mm,p.width_mm,p.height_mm,'L-'||g||'-'||p.sequence from n join s on s.order_id = n.src join packages p on p.shipment_id = s.id;
insert into awbs (id,tenant_id,shipment_id,integration_account_id,awb_number,is_primary,source,status,provider_request_id)
  select n.aid,a.tenant_id,n.sid,a.integration_account_id,'LOAD'||g,true,a.source,a.status,a.provider_request_id from n join s on s.order_id = n.src join awbs a on a.shipment_id = s.id and a.is_primary;
insert into tracking_events (tenant_id,shipment_id,awb_id,source,dedupe_hash,provider_status,canonical_status,location,occurred_at)
  select e.tenant_id,n.sid,n.aid,e.source,e.dedupe_hash,e.provider_status,e.canonical_status,e.location,n.at + (e.occurred_at - s.created_at) from n join s on s.order_id = n.src join tracking_events e on e.shipment_id = s.id;
insert into ndr_cases (tenant_id,shipment_id,case_number,status,reason,provider_reason,attempt_count,respond_by,created_at)
  select c.tenant_id,n.sid,'LN-'||g,c.status,c.reason,c.provider_reason,c.attempt_count,c.respond_by,n.at from n join s on s.order_id = n.src join ndr_cases c on c.shipment_id = s.id;
commit;
analyze;
