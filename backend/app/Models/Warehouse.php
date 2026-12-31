<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Ship-from and return location. */
class Warehouse extends TenantModel
{
    protected $table = 'warehouses';

    protected $attributes = ['country' => 'IN', 'timezone' => 'Asia/Kolkata', 'is_return_location' => true, 'is_active' => true];

    protected $casts = [
        'is_return_location' => 'boolean',
        'is_active' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function salesChannelsByDefaultWarehouse(): HasMany
    {
        return $this->hasMany(SalesChannel::class, 'default_warehouse_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'warehouse_id');
    }

    public function warehouseProviderLocations(): HasMany
    {
        return $this->hasMany(WarehouseProviderLocation::class, 'warehouse_id');
    }

    public function locations(): HasMany
    {
        return $this->hasMany(Location::class, 'warehouse_id');
    }

    public function inventoryLevels(): HasMany
    {
        return $this->hasMany(InventoryLevel::class, 'warehouse_id');
    }

    public function stockTransfersByFromWarehouse(): HasMany
    {
        return $this->hasMany(StockTransfer::class, 'from_warehouse_id');
    }

    public function stockTransfersByToWarehouse(): HasMany
    {
        return $this->hasMany(StockTransfer::class, 'to_warehouse_id');
    }

    public function purchaseOrders(): HasMany
    {
        return $this->hasMany(PurchaseOrder::class, 'warehouse_id');
    }

    public function pickLists(): HasMany
    {
        return $this->hasMany(PickList::class, 'warehouse_id');
    }

    public function scanEvents(): HasMany
    {
        return $this->hasMany(ScanEvent::class, 'warehouse_id');
    }

    public function shipments(): HasMany
    {
        return $this->hasMany(Shipment::class, 'warehouse_id');
    }

    public function pickups(): HasMany
    {
        return $this->hasMany(Pickup::class, 'warehouse_id');
    }

    public function manifests(): HasMany
    {
        return $this->hasMany(Manifest::class, 'warehouse_id');
    }
}
