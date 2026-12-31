-- ============ Box and weight that a person set for an order ============
alter table orders add column package jsonb;
comment on column orders.package is 'Set by a person: {weight_g, length_mm, width_mm, height_mm}. Without it the size comes from the products or the company default';
