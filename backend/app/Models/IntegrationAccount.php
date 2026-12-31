<?php

namespace App\Models;

use App\Support\TenantModel;

/** A connected store, courier or ERP account. */
class IntegrationAccount extends TenantModel
{
    protected $table = 'integration_accounts';

    protected $casts = [
        'last_success_at' => 'immutable_datetime',
        'settings' => 'array',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function connectorVersion(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\ConnectorVersion::class, 'connector_version_id');
    }

    public function customConnectorVersion(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\CustomConnectorVersion::class, 'custom_connector_version_id');
    }

    public function integrationCredentials(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\IntegrationCredential::class, 'integration_account_id');
    }

    public function syncCursors(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\SyncCursor::class, 'integration_account_id');
    }

    public function syncRuns(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\SyncRun::class, 'integration_account_id');
    }

    public function providerRequests(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ProviderRequest::class, 'integration_account_id');
    }

    public function salesChannels(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\SalesChannel::class, 'integration_account_id');
    }

    public function warehouseProviderLocations(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\WarehouseProviderLocation::class, 'integration_account_id');
    }

    public function courierServices(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\CourierService::class, 'integration_account_id');
    }

    public function rateCards(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\RateCard::class, 'integration_account_id');
    }

    public function awbs(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Awb::class, 'integration_account_id');
    }

    public function pickups(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Pickup::class, 'integration_account_id');
    }

    public function manifests(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Manifest::class, 'integration_account_id');
    }

    public function ledgerAccounts(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\LedgerAccount::class, 'integration_account_id');
    }

    public function wallets(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Wallet::class, 'integration_account_id');
    }

    public function courierInvoices(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\CourierInvoice::class, 'integration_account_id');
    }

    public function codRemittances(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\CodRemittance::class, 'integration_account_id');
    }

    public function reconciliationRuns(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\ReconciliationRun::class, 'integration_account_id');
    }

    public function inboundEndpoints(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\InboundEndpoint::class, 'integration_account_id');
    }
}
