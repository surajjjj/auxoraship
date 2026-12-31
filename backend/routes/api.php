<?php

/*
 * Served twice: at /v1 with an API key and at /panel/v1 with the panel's session.
 * Paths, permissions and answers follow docs/openapi.yaml.
 */

use App\Modules\Automation\Http\AutomationController as Automation;
use App\Modules\Connectors\Http\IntegrationController as Integrations;
use App\Modules\Events\Http\WebhookController as Webhooks;
use App\Modules\Files\Http\FileController as Files;
use App\Modules\Finance\Http\FinanceController as Finance;
use App\Modules\Intelligence\Http\InsightController as Insight;
use App\Modules\Inventory\Http\InventoryController as Inventory;
use App\Modules\Ndr\Http\NdrController as Ndr;
use App\Modules\Orders\Http\OrderController as Orders;
use App\Modules\Platform\Http\TeamController as Team;
use App\Modules\Rates\Http\RateController as Rates;
use App\Modules\Returns\Http\ReturnController as Returns;
use App\Modules\Shipments\Http\ShipmentController as Shipments;
use Illuminate\Support\Facades\Route;

$can = fn (string $scope, Closure $routes) => Route::middleware('scope:'.str_replace(':', ',', $scope))->group($routes);

$can('orders:read', function () {
    Route::get('orders', [Orders::class, 'index']);
    Route::get('orders/{id}', [Orders::class, 'show'])->whereUuid('id');
});
$can('orders:write', function () {
    Route::post('orders', [Orders::class, 'store']);
    Route::post('orders/import', [Files::class, 'importOrders']);
    Route::patch('orders/{id}', [Orders::class, 'update'])->whereUuid('id');
    Route::post('orders/{id}/cancel', [Orders::class, 'cancel']);
});
$can('inventory:read', function () {
    Route::get('products', [Inventory::class, 'products']);
    Route::get('inventory', [Inventory::class, 'inventory']);
    Route::get('warehouses', [Inventory::class, 'warehouses']);
});
$can('inventory:write', function () {
    Route::post('products', [Inventory::class, 'storeProduct']);
    Route::post('inventory/adjustments', [Inventory::class, 'adjust']);
    Route::post('warehouses', [Inventory::class, 'storeWarehouse']);
    Route::post('stock-transfers', [Inventory::class, 'storeTransfer']);
});
$can('shipments:write', function () {
    Route::post('scans', [Inventory::class, 'scan']);
    Route::post('shipments', [Shipments::class, 'store']);
    Route::post('shipments/bulk-book', [Shipments::class, 'bulkBook']);
    Route::post('shipments/bulk-cancel', [Shipments::class, 'bulkCancel']);
    Route::post('shipments/{id}/book', [Shipments::class, 'book']);
    Route::post('shipments/{id}/cancel', [Shipments::class, 'cancel']);
    Route::post('pickups', [Shipments::class, 'storePickup']);
    Route::post('manifests', [Shipments::class, 'storeManifest']);
    Route::post('manifests/{id}/close', [Shipments::class, 'closeManifest']);
});
$can('rates:read', function () {
    Route::post('rates/compare', [Rates::class, 'compare']);
    Route::get('allocation-rules', [Rates::class, 'rules']);
});
$can('rates:write', function () {
    Route::post('allocation-rules', [Rates::class, 'storeRule']);
});
$can('shipments:read', function () {
    Route::get('shipments', [Shipments::class, 'index']);
    Route::get('shipments/{id}', [Shipments::class, 'show'])->whereUuid('id');
    Route::get('shipments/{id}/documents', [Shipments::class, 'documents']);
    Route::post('labels', [Shipments::class, 'labels']);
    Route::get('pickups', [Shipments::class, 'pickups']);
    Route::get('jobs/{id}', [Shipments::class, 'jobStatus']);
});
$can('tracking:read', function () {
    Route::get('tracking/{awb}', [Shipments::class, 'track'])->where('awb', '[A-Za-z0-9\-]+');
    Route::post('shipments/{id}/refresh-tracking', [Shipments::class, 'refresh']);
});
$can('ndr:read', function () {
    Route::get('ndr-cases', [Ndr::class, 'index']);
    Route::get('ndr-cases/{id}', [Ndr::class, 'show']);
    Route::get('rtos', [Ndr::class, 'rtos']);
});
$can('ndr:write', fn () => Route::post('ndr-cases/{id}/actions', [Ndr::class, 'act']));
$can('returns:read', fn () => Route::get('returns', [Returns::class, 'index']));
$can('returns:write', function () {
    Route::post('returns', [Returns::class, 'store']);
    Route::post('returns/{id}/approve', [Returns::class, 'approve']);
    Route::post('returns/{id}/inspections', [Returns::class, 'inspect']);
});
$can('finance:read', function () {
    Route::get('wallets', [Finance::class, 'wallets']);
    Route::get('ledger-entries', [Finance::class, 'entries']);
    Route::get('courier-invoices', [Finance::class, 'bills']);
    Route::get('weight-discrepancies', [Finance::class, 'weights']);
    Route::get('cod-remittances', [Finance::class, 'remittances']);
    Route::get('invoices', [Finance::class, 'invoices']);
    Route::get('reconciliations/{id}', [Finance::class, 'reconciliation']);
});
$can('finance:write', function () {
    Route::post('courier-invoices/import', [Files::class, 'importBills']);
    Route::post('weight-discrepancies/{id}/dispute', [Finance::class, 'disputeWeight']);
    Route::post('cod-remittances/import', [Files::class, 'importCod']);
    Route::post('refunds', [Finance::class, 'storeRefund']);
    Route::post('reconciliations', [Finance::class, 'reconcile']);
});
$can('integrations:read', function () {
    Route::get('connectors', [Integrations::class, 'connectors']);
    Route::get('connectors/{code}', [Integrations::class, 'connectorInfo']);
    Route::get('integrations', [Integrations::class, 'index']);
    Route::get('custom-connectors', [Integrations::class, 'customs']);
});
$can('integrations:write', function () {
    Route::post('integrations', [Integrations::class, 'store']);
    Route::post('integrations/{id}/test', [Integrations::class, 'test']);
    Route::post('integrations/{id}/sync', [Integrations::class, 'sync']);
    Route::delete('integrations/{id}', [Integrations::class, 'destroy']);
    Route::post('custom-connectors/{id}/versions', [Integrations::class, 'customVersion']);
    Route::post('custom-connectors/{id}/test', [Integrations::class, 'customTest']);
});
$can('webhooks:read', function () {
    Route::get('webhook-subscriptions', [Webhooks::class, 'index']);
    Route::get('webhook-deliveries', [Webhooks::class, 'deliveries']);
});
$can('webhooks:write', function () {
    Route::post('webhook-subscriptions', [Webhooks::class, 'store']);
    Route::delete('webhook-subscriptions/{id}', [Webhooks::class, 'destroy']);
    Route::post('webhook-subscriptions/{id}/rotate-secret', [Webhooks::class, 'rotate']);
    Route::post('webhook-deliveries/{id}/replay', [Webhooks::class, 'replay']);
});
$can('automation:read', function () {
    Route::get('automation-rules', [Automation::class, 'index']);
    Route::get('automation-runs', [Automation::class, 'runs']);
});
$can('automation:write', function () {
    Route::post('automation-rules', [Automation::class, 'store']);
    Route::put('automation-rules/{id}', [Automation::class, 'update']);
});
$can('analytics:read', function () {
    Route::get('predictions', [Insight::class, 'predictions']);
    Route::post('analytics/ask', [Insight::class, 'ask']);
    Route::post('reports', [Insight::class, 'store']);
});
$can('admin:read', function () {
    Route::get('api-keys', [Team::class, 'keys']);
    Route::get('api-usage', [Team::class, 'usage']);
    Route::get('audit-logs', [Team::class, 'audit']);
});
$can('admin:write', function () {
    Route::post('api-keys', [Team::class, 'storeKey']);
    Route::delete('api-keys/{id}', [Team::class, 'revokeKey']);
});
// Files for imports, returns and disputes. The import itself checks the permission for its type.
Route::post('files', [Files::class, 'upload']);
Route::post('imports', [Files::class, 'importAny']);
