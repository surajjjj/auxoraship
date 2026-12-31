<?php

/* What only the panel needs, on top of the public API. Always behind a signed-in session. */

use App\Modules\Automation\Http\AutomationController as Automation;
use App\Modules\Connectors\Http\IntegrationController as Integrations;
use App\Modules\Connectors\Http\OneClickController;
use App\Modules\Events\Http\WebhookController as Webhooks;
use App\Modules\Files\Http\FileController as Files;
use App\Modules\Finance\Http\FinanceController as Finance;
use App\Modules\Intelligence\Http\InsightController as Insight;
use App\Modules\Inventory\Http\InventoryController as Inventory;
use App\Modules\Ndr\Http\NdrController as Ndr;
use App\Modules\OAuth\OAuthController as OAuth;
use App\Modules\Orders\Http\OrderController as Orders;
use App\Modules\Platform\Http\MeController as Me;
use App\Modules\Platform\Http\TeamController as Team;
use App\Modules\Prepaid\Http\WalletController as Prepaid;
use App\Modules\Rates\Http\RateController as Rates;
use App\Modules\Returns\Http\ReturnController as Returns;
use App\Modules\Shipments\Http\ShipmentController as Shipments;
use Illuminate\Support\Facades\Route;

$can = fn (string $scope, Closure $routes) => Route::middleware('scope:'.str_replace(':', ',', $scope))->group($routes);

Route::get('me', [Me::class, 'show']);
Route::post('me/password', [Me::class, 'changePassword']);
Route::post('me/mfa/start', [Me::class, 'mfaStart']);
Route::post('me/mfa/confirm', [Me::class, 'mfaConfirm']);
Route::post('me/mfa/disable', [Me::class, 'mfaDisable']);
Route::get('notifications', [Me::class, 'notifications']);
Route::post('notifications/read', [Me::class, 'readNotifications']);
Route::get('views', [Team::class, 'views']);
Route::post('views', [Team::class, 'storeView']);
Route::delete('views/{id}', [Team::class, 'deleteView']);
Route::get('imports', [Files::class, 'imports']);
Route::get('imports/fields/{type}', [Files::class, 'fields']);
Route::get('files/photo', [Files::class, 'photo']);
Route::get('pincodes/{code}', [Inventory::class, 'pincode']);
Route::get('settings', [Me::class, 'settings']);

$can('orders:read', function () {
    Route::get('overview', [Insight::class, 'overview']);
    Route::get('orders/counts', [Orders::class, 'counts']);
    Route::get('orders/{id}/plan', [Orders::class, 'plan']);
    Route::get('sales-channels', [Orders::class, 'channels']);
    Route::get('customers', [Orders::class, 'customers']);
});
$can('orders:write', function () {
    Route::post('orders/{id}/hold', [Orders::class, 'hold']);
    Route::post('orders/{id}/release', [Orders::class, 'release']);
    Route::post('orders/{id}/cod-confirmation', [Orders::class, 'codConfirmation']);
    Route::post('orders/bulk', [Orders::class, 'bulk']);
    Route::post('customers/{id}/block', [Orders::class, 'blockCustomer']);
});
$can('inventory:read', function () {
    Route::get('inventory/movements', [Inventory::class, 'movements']);
    Route::get('warehouses/{id}/locations', [Inventory::class, 'locations']);
    Route::get('stock-transfers', [Inventory::class, 'transfers']);
    Route::get('vendors', [Inventory::class, 'vendors']);
    Route::get('purchase-orders', [Inventory::class, 'purchaseOrders']);
});
$can('inventory:write', function () {
    Route::put('products/{id}', [Inventory::class, 'updateProduct']);
    Route::put('warehouses/{id}', [Inventory::class, 'updateWarehouse']);
    Route::post('warehouses/{id}/courier-link', [Inventory::class, 'linkWarehouse']);
    Route::post('warehouses/{id}/locations', [Inventory::class, 'storeLocation']);
    Route::post('stock-transfers/{id}/send', [Inventory::class, 'sendTransfer']);
    Route::post('stock-transfers/{id}/receive', [Inventory::class, 'receiveTransfer']);
    Route::post('stock-transfers/{id}/cancel', [Inventory::class, 'cancelTransfer']);
    Route::post('vendors', [Inventory::class, 'storeVendor']);
    Route::post('purchase-orders', [Inventory::class, 'storePurchaseOrder']);
    Route::post('purchase-orders/{id}/receive', [Inventory::class, 'receivePurchaseOrder']);
});
$can('rates:read', function () {
    Route::get('courier-services', [Rates::class, 'services']);
    Route::get('rate-cards', [Rates::class, 'cards']);
    Route::post('rate-cards/{id}/try', [Rates::class, 'tryCard']);
});
$can('rates:write', function () {
    Route::put('allocation-rules/{id}', [Rates::class, 'updateRule']);
    Route::delete('allocation-rules/{id}', [Rates::class, 'deleteRule']);
    Route::post('courier-services', [Rates::class, 'storeService']);
    Route::patch('courier-services/{id}', [Rates::class, 'updateService']);
    Route::post('rate-cards', [Rates::class, 'storeCard']);
    Route::put('rate-cards/{id}', [Rates::class, 'updateCard']);
    Route::post('rate-cards/{id}/activate', [Rates::class, 'activateCard']);
    Route::post('rate-cards/{id}/retire', [Rates::class, 'retireCard']);
});
$can('shipments:read', function () {
    Route::get('shipments/counts', [Shipments::class, 'counts']);
    Route::get('manifests', [Shipments::class, 'manifests']);
});
$can('shipments:write', function () {
    Route::post('shipments/{id}/compare', [Shipments::class, 'compare']);
    Route::post('shipments/{id}/resolve', [Shipments::class, 'resolve']);
    Route::post('shipments/{id}/test-scan', [Shipments::class, 'testScan']);
    Route::post('exceptions/{id}/resolve', [Shipments::class, 'resolveException']);
    Route::post('packages/{id}/packed', [Inventory::class, 'packed']);
    Route::post('manifests/{id}/hand-over', [Shipments::class, 'handOver']);
});
$can('ndr:write', function () {
    Route::post('ndr-cases/{id}/actions/{action}/send', [Ndr::class, 'send']);
    Route::post('ndr-cases/{id}/assign', [Ndr::class, 'assign']);
});
$can('returns:read', function () {
    Route::get('return-reasons', [Returns::class, 'reasons']);
    Route::get('returns/{id}', [Returns::class, 'show']);
});
$can('returns:write', function () {
    Route::post('returns/{id}/reject', [Returns::class, 'reject']);
    Route::post('returns/{id}/receive', [Returns::class, 'receive']);
    Route::post('rtos/{id}/receive', [Ndr::class, 'receiveRto']);
});
$can('finance:read', function () {
    Route::get('wallet', [Prepaid::class, 'show']);
    Route::get('wallet/entries', [Prepaid::class, 'entries']);
    Route::get('wallet/recharges', [Prepaid::class, 'recharges']);
    Route::get('wallet/recharges/{id}', [Prepaid::class, 'showRecharge']);
    Route::get('ledger-accounts', [Finance::class, 'accounts']);
    Route::get('wallets/{id}/transactions', [Finance::class, 'walletTransactions']);
    Route::get('courier-invoices/{id}/lines', [Finance::class, 'billLines']);
    Route::get('disputes', [Finance::class, 'disputes']);
    Route::get('cod-due', [Finance::class, 'codDue']);
    Route::get('cod-remittances/{id}/lines', [Finance::class, 'remittanceLines']);
    Route::get('refunds', [Finance::class, 'refunds']);
    Route::get('reconciliations', [Finance::class, 'reconciliations']);
});
$can('finance:write', function () {
    Route::patch('wallet', [Prepaid::class, 'update']);
    Route::post('wallet/recharges', [Prepaid::class, 'start'])->middleware('throttle:10,1');
    Route::post('wallet/recharges/{id}/confirm', [Prepaid::class, 'confirm'])->middleware('throttle:30,1');
    Route::patch('wallets/{id}', [Finance::class, 'updateWallet']);
    Route::post('wallets/{id}/transactions', [Finance::class, 'addWalletTransaction']);
    Route::post('courier-invoice-lines/{id}/accept', [Finance::class, 'acceptLine']);
    Route::post('courier-invoices/{id}/approve', [Finance::class, 'approveBill']);
    Route::post('courier-invoices/{id}/paid', [Finance::class, 'payBill']);
    Route::post('courier-invoices/{id}/dispute', [Finance::class, 'disputeBill']);
    Route::post('weight-discrepancies/{id}/accept', [Finance::class, 'acceptWeight']);
    Route::post('disputes/{id}/settle', [Finance::class, 'settleDispute']);
    Route::post('cod-remittances/{id}/received', [Finance::class, 'codReceived']);
    Route::post('cod-remittances/{id}/dispute', [Finance::class, 'disputeCod']);
    Route::post('orders/{id}/invoice', [Finance::class, 'makeInvoice']);
    Route::post('invoices/{id}/irn', [Finance::class, 'registerInvoice']);
    Route::post('invoices/{id}/irn/cancel', [Finance::class, 'cancelRegistration']);
    Route::post('invoices/{id}/credit-note', [Finance::class, 'creditNote']);
    Route::post('refunds/{id}/close', [Finance::class, 'closeRefund']);
    Route::post('reconciliation-items/{id}', [Finance::class, 'explainItem']);
});
$can('integrations:read', function () {
    Route::get('integrations/{id}', [Integrations::class, 'show']);
    Route::get('integrations/{id}/requests', [Integrations::class, 'requests']);
    Route::get('integrations/{id}/inbound', [Integrations::class, 'inbound']);
    Route::get('custom-connectors/{id}', [Integrations::class, 'customShow']);
});
$can('integrations:write', function () {
    Route::post('connect/start', [OneClickController::class, 'start'])->middleware('throttle:20,1');
    Route::post('connect/finish', [OneClickController::class, 'finish'])->middleware('throttle:20,1');
    Route::patch('integrations/{id}', [Integrations::class, 'update']);
    Route::post('integrations/{id}/power', [Integrations::class, 'pause']);
    Route::post('integrations/{id}/webhook-secret', [Integrations::class, 'webhookSecret']);
    Route::patch('sales-channels/{id}', [Orders::class, 'updateChannel']);
    Route::post('custom-connectors', [Integrations::class, 'customStore']);
});
$can('webhooks:read', function () {
    Route::get('webhook-events', [Webhooks::class, 'events']);
    Route::get('webhook-deliveries/{id}', [Webhooks::class, 'showDelivery']);
    Route::get('events', [Webhooks::class, 'log']);
});
$can('webhooks:write', function () {
    Route::patch('webhook-subscriptions/{id}', [Webhooks::class, 'update']);
    Route::post('webhook-subscriptions/{id}/test', [Webhooks::class, 'test']);
});
$can('automation:read', fn () => Route::get('automation-meta', [Automation::class, 'meta']));
$can('automation:write', fn () => Route::post('automation-rules/{id}/status', [Automation::class, 'status']));
$can('analytics:read', function () {
    Route::get('forecast', [Insight::class, 'forecast']);
    Route::get('report-types', [Insight::class, 'types']);
    Route::post('reports/preview', [Insight::class, 'preview']);
    Route::get('reports', [Insight::class, 'index']);
});
$can('admin:read', function () {
    Route::get('team', [Team::class, 'members']);
    Route::get('roles', [Team::class, 'roles']);
    Route::get('api-clients', [Team::class, 'clients']);
    Route::get('data-requests', [Team::class, 'dataRequests']);
    Route::get('oauth-apps', [OAuth::class, 'apps']);
    Route::get('oauth-grants', [OAuth::class, 'grants']);
    Route::get('templates', [Team::class, 'templates']);
});
$can('admin:write', function () {
    Route::put('settings', [Me::class, 'saveSettings']);
    Route::post('team/invites', [Team::class, 'invite']);
    Route::delete('team/invites/{id}', [Team::class, 'deleteInvite']);
    Route::patch('team/{id}', [Team::class, 'updateMember']);
    Route::post('roles', [Team::class, 'saveRole']);
    Route::put('roles/{id}', [Team::class, 'saveRole']);
    Route::delete('roles/{id}', [Team::class, 'deleteRole']);
    Route::post('api-clients', [Team::class, 'saveClient']);
    Route::patch('api-clients/{id}', [Team::class, 'saveClient']);
    Route::post('data-requests', [Team::class, 'storeDataRequest']);
    Route::post('data-requests/{id}/close', [Team::class, 'closeDataRequest']);
    Route::get('data-requests/{id}/export', [Team::class, 'buyerData']);
    Route::post('oauth-apps', [OAuth::class, 'saveApp']);
    Route::patch('oauth-apps/{id}', [OAuth::class, 'saveApp']);
    Route::post('oauth-apps/{id}/secret', [OAuth::class, 'newSecret']);
    Route::get('oauth/consent', [OAuth::class, 'consent']);
    Route::post('oauth/consent', [OAuth::class, 'decide']);
    Route::delete('oauth-grants/{id}', [OAuth::class, 'revokeGrant']);
    Route::put('templates/{id}', [Team::class, 'updateTemplate']);
    Route::post('templates/{id}/reset', [Team::class, 'resetTemplate']);
});
