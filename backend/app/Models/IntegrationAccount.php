<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A connected store, courier or ERP account. */
class IntegrationAccount extends TenantModel
{
    protected $table = 'integration_accounts';

    protected $attributes = ['environment' => 'live', 'status' => 'pending', 'settings' => '{}'];

    protected $casts = [
        'last_success_at' => 'immutable_datetime',
        'settings' => 'array',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function connectorVersion(): BelongsTo
    {
        return $this->belongsTo(ConnectorVersion::class, 'connector_version_id');
    }

    public function customConnectorVersion(): BelongsTo
    {
        return $this->belongsTo(CustomConnectorVersion::class, 'custom_connector_version_id');
    }

    public function integrationCredentials(): HasMany
    {
        return $this->hasMany(IntegrationCredential::class, 'integration_account_id');
    }

    public function syncCursors(): HasMany
    {
        return $this->hasMany(SyncCursor::class, 'integration_account_id');
    }

    public function syncRuns(): HasMany
    {
        return $this->hasMany(SyncRun::class, 'integration_account_id');
    }

    public function providerRequests(): HasMany
    {
        return $this->hasMany(ProviderRequest::class, 'integration_account_id');
    }

    public function salesChannels(): HasMany
    {
        return $this->hasMany(SalesChannel::class, 'integration_account_id');
    }

    public function warehouseProviderLocations(): HasMany
    {
        return $this->hasMany(WarehouseProviderLocation::class, 'integration_account_id');
    }

    public function courierServices(): HasMany
    {
        return $this->hasMany(CourierService::class, 'integration_account_id');
    }

    public function rateCards(): HasMany
    {
        return $this->hasMany(RateCard::class, 'integration_account_id');
    }

    public function awbs(): HasMany
    {
        return $this->hasMany(Awb::class, 'integration_account_id');
    }

    public function pickups(): HasMany
    {
        return $this->hasMany(Pickup::class, 'integration_account_id');
    }

    public function manifests(): HasMany
    {
        return $this->hasMany(Manifest::class, 'integration_account_id');
    }

    public function ledgerAccounts(): HasMany
    {
        return $this->hasMany(LedgerAccount::class, 'integration_account_id');
    }

    public function wallets(): HasMany
    {
        return $this->hasMany(Wallet::class, 'integration_account_id');
    }

    public function courierInvoices(): HasMany
    {
        return $this->hasMany(CourierInvoice::class, 'integration_account_id');
    }

    public function codRemittances(): HasMany
    {
        return $this->hasMany(CodRemittance::class, 'integration_account_id');
    }

    public function reconciliationRuns(): HasMany
    {
        return $this->hasMany(ReconciliationRun::class, 'integration_account_id');
    }

    public function inboundEndpoints(): HasMany
    {
        return $this->hasMany(InboundEndpoint::class, 'integration_account_id');
    }
}
