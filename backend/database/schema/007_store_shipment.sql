-- ============ Orders that the store itself ships, outside Auxoraship ============
alter table orders add column store_shipment jsonb;
comment on column orders.store_shipment is 'Set while the store ships this order itself: {state, by, courier, awb, url, note}. No courier can be booked here for it';
