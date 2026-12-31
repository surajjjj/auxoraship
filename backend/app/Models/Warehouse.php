<?php

namespace App\Models;

use App\Support\TenantModel;

/** Ship-from and return location. */
class Warehouse extends TenantModel
{
    protected $table = 'warehouses';

    protected $casts = [
        'is_return_location' => 'boolean',
        'is_active' => 'boolean',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function salesChannelsByDefaultWarehouse(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\SalesChannel::class, 'default_warehouse_id');
    }

    public function orders(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Order::class, 'warehouse_id');
    }

    public function warehouseProviderLocations(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\WarehouseProviderLocation::class, 'warehouse_id');
    }

    public function locations(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Location::class, 'warehouse_id');
    }

    public function inventoryLevels(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\InventoryLevel::class, 'warehouse_id');
    }

    public function stockTransfersByFromWarehouse(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\StockTransfer::class, 'from_warehouse_id');
    }

    public function stockTransfersByToWarehouse(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\StockTransfer::class, 'to_warehouse_id');
    }

    public function purchaseOrders(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\PurchaseOrder::class, 'warehouse_id');
    }

    public function pickLists(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\PickList::class, 'warehouse_id');
    }

    public function scanEvents(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ScanEvent::class, 'warehouse_id');
    }

    public function shipments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Shipment::class, 'warehouse_id');
    }

    public function pickups(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Pickup::class, 'warehouse_id');
    }

    public function manifests(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Manifest::class, 'warehouse_id');
    }
}
