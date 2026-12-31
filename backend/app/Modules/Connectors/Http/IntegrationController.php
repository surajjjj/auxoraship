<?php

namespace App\Modules\Connectors\Http;

use App\Models\Connector;
use App\Models\ConnectorVersion;
use App\Models\CustomConnector;
use App\Models\CustomConnectorVersion;
use App\Models\InboundEndpoint;
use App\Models\InboundEvent;
use App\Models\IntegrationAccount;
use App\Models\ProviderRequest;
use App\Models\SyncRun;
use App\Models\Warehouse;
use App\Modules\Connectors\Accounts;
use App\Modules\Connectors\Catalogue;
use App\Modules\Connectors\Custom\Definition;
use App\Modules\Connectors\OneClick;
use App\Modules\Connectors\Registry;
use App\Modules\Connectors\Vault;
use App\Modules\Files\PullFiles;
use App\Modules\Orders\PullOrders;
use App\Modules\Prepaid\Prepaid;
use App\Support\Actor;
use App\Support\Audit;
use App\Support\Listing;
use App\Support\Problem;
use App\Support\SafeUrl;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class IntegrationController
{
    private static function connector(Connector $c, bool $full = false): array
    {
        $v = ConnectorVersion::where('connector_id', $c->id)->orderByDesc('released_at')->first();
        $class = Registry::classFor($c->code);

        return $c->only('id', 'code', 'name', 'kind', 'status', 'docs_url', 'access_note') + ['one_click' => OneClick::info($c->code), 'can_connect' => $class && in_array($c->status, ['beta', 'live'], true) && ($c->code !== 'test_courier' || config('auxoraship.test_courier_enabled')), 'capabilities' => $v ? $v->connectorCapabilities->map(fn ($x) => $x->only('capability', 'support', 'evidence_url', 'verified_at', 'notes') + ['label' => Catalogue::CAPABILITIES[$x->capability] ?? $x->capability]) : []]
            + ($full ? ['fields' => $class ? $class::fields() : [], 'webhook_help' => $class ? $class::webhookHelp() : null] : []);
    }

    public function connectors(Request $r)
    {
        return Listing::page($r, Listing::filter($r, Connector::query(), ['kind', 'status']), self::connector(...), ['name' => 'name', 'created_at' => 'created_at'], 'name');
    }

    public function connectorInfo(string $code)
    {
        return response()->json(self::connector(Connector::where('code', $code)->first() ?? throw Problem::notFound('Connector'), true));
    }

    public function index(Request $r)
    {
        $q = IntegrationAccount::query();
        $r->query('status') || $q->where('status', '!=', 'revoked');

        return Listing::page($r, Listing::filter($r, $q, ['status', 'kind', 'environment']), fn ($a) => Accounts::present($a) + ['created_at' => $a->created_at]);
    }

    public function show(string $id)
    {
        $a = IntegrationAccount::findOrFail($id);

        return response()->json(Accounts::present($a, true) + ['syncs' => SyncRun::where('integration_account_id', $id)->orderByDesc('created_at')->limit(10)->get(), 'can_edit' => Actor::current()->can('integrations:write'),
            'version' => $a->custom_connector_version_id ? CustomConnectorVersion::find($a->custom_connector_version_id)->only('id', 'version', 'custom_connector_id') : null]);
    }

    public function store(Request $r)
    {
        $d = $r->validate(['connector_code' => 'required_without:custom_connector_id|string|max:60', 'custom_connector_id' => 'nullable|uuid', 'label' => 'required|string|max:120', 'environment' => 'required|in:sandbox,live', 'credentials' => 'nullable|array', 'settings' => 'nullable|array', 'import_from' => 'nullable|date|before:tomorrow', 'default_warehouse_id' => 'nullable|uuid']);
        if (! empty($d['default_warehouse_id'])) {
            Warehouse::findOrFail($d['default_warehouse_id']);
        }

        return response()->json(Accounts::present(Accounts::create($d), true), 201);
    }

    public function update(Request $r, string $id)
    {
        $a = IntegrationAccount::where('status', '!=', 'revoked')->findOrFail($id);
        Accounts::update($a, $r->validate(['label' => 'sometimes|required|string|max:120', 'settings' => 'sometimes|array', 'credentials' => 'sometimes|array']));

        return $this->show($id);
    }

    public function test(string $id)
    {
        return response()->json(Accounts::test(IntegrationAccount::findOrFail($id)));
    }

    public function sync(Request $r, string $id)
    {
        $d = $r->validate(['since' => 'nullable|date']);
        $a = IntegrationAccount::where('status', 'active')->findOrFail($id);
        if (Registry::code($a) === 'sftp') {
            PullFiles::dispatch($a->id, 'manual');

            return response()->json(['id' => $a->id, 'status' => 'queued', 'total' => 0, 'succeeded' => 0, 'failed' => 0, 'results' => []], 202);
        }
        if ($a->kind !== 'channel') {
            throw Problem::conflict('nothing_to_sync', 'Only stores have orders to read. Courier tracking is checked every few minutes.');
        }
        PullOrders::dispatch($a->id, isset($d['since']) ? 'backfill' : 'manual', isset($d['since']) ? CarbonImmutable::parse($d['since'])->utc()->toIso8601ZuluString() : null);

        return response()->json(['id' => $a->id, 'status' => 'queued', 'total' => 0, 'succeeded' => 0, 'failed' => 0, 'results' => []], 202);
    }

    public function pause(Request $r, string $id)
    {
        $on = $r->validate(['on' => 'required|boolean'])['on'];
        $a = IntegrationAccount::whereIn('status', $on ? ['disabled'] : ['active', 'error', 'pending'])->findOrFail($id);
        $a->status = $on ? 'pending' : 'disabled';
        Audit::save($on ? 'integration.turned_on' : 'integration.turned_off', $a);

        return response()->json($on ? Accounts::test($a) : ['succeeded' => true, 'checks' => []]);
    }

    public function destroy(string $id)
    {
        Accounts::disconnect(IntegrationAccount::where('status', '!=', 'revoked')->findOrFail($id));

        return response()->noContent();
    }

    /** Shows the secret again, or makes a new one. Some providers give their own secret, which can be typed in. */
    public function webhookSecret(Request $r, string $id)
    {
        $d = $r->validate(['action' => 'required|in:show,new,set', 'secret' => 'required_if:action,set|nullable|string|min:8|max:500']);
        $a = IntegrationAccount::where('status', '!=', 'revoked')->findOrFail($id);
        if ($d['action'] !== 'show') {
            Vault::put($a, 'webhook_secret', $d['action'] === 'new' ? Str::random(40) : $d['secret']);
            if ($d['action'] === 'new') {
                $a->update(['settings' => ['webhooks_on' => false] + ($a->settings ?? [])]);
            }
        }
        Audit::log('integration.webhook_secret_'.$d['action'], $a);

        return response()->json(['webhook_url' => Accounts::hookUrl($a), 'secret' => Vault::get($a, 'webhook_secret')]);
    }

    public function requests(Request $r, string $id)
    {
        $q = ProviderRequest::where('integration_account_id', IntegrationAccount::findOrFail($id)->id);
        if ($r->boolean('failed')) {
            $q->where(fn ($x) => $x->whereNull('response_status')->orWhere('response_status', '>=', 400));
        }

        return Listing::page($r, Listing::filter($r, $q, ['operation']), fn ($x) => $x->only('id', 'operation', 'method', 'url', 'request_redacted', 'response_status', 'response_redacted', 'duration_ms', 'correlation_id', 'created_at'));
    }

    public function inbound(Request $r, string $id)
    {
        $q = InboundEvent::whereIn('inbound_endpoint_id', InboundEndpoint::where('integration_account_id', $id)->select('id'));

        return Listing::page($r, $q, fn ($x) => $x->only('id', 'topic', 'signature_valid', 'status', 'last_error', 'created_at'));
    }

    // ---- Integration builder

    private static function custom(CustomConnector $c, bool $full = false): array
    {
        $v = CustomConnectorVersion::where('custom_connector_id', $c->id)->orderByDesc('version')->first();

        return $c->only('id', 'name', 'kind', 'status', 'created_at') + ['latest_version' => $v?->version, 'accounts' => IntegrationAccount::whereIn('custom_connector_version_id', CustomConnectorVersion::where('custom_connector_id', $c->id)->select('id'))->where('status', '!=', 'revoked')->count()]
            + ($full ? ['base_url' => $v?->base_url, 'auth_type' => $v?->auth_type ?? 'none', 'definition' => $v?->definition, 'fields' => $v ? Accounts::customFields($v) : [], 'versions' => CustomConnectorVersion::where('custom_connector_id', $c->id)->orderByDesc('version')->get(['id', 'version', 'created_at'])] : []);
    }

    public function customs(Request $r)
    {
        return Listing::page($r, CustomConnector::query(), self::custom(...));
    }

    public function customShow(string $id)
    {
        return response()->json(self::custom(CustomConnector::findOrFail($id), true));
    }

    public function customStore(Request $r)
    {
        $c = new CustomConnector($r->validate(['name' => 'required|string|max:120', 'kind' => 'required|in:channel,courier']));
        if ($c->kind === 'courier') {
            Prepaid::guardPrices();
        }
        Audit::save('custom_connector.created', $c);

        return response()->json(self::custom($c->refresh(), true), 201);
    }

    public function customVersion(Request $r, string $id)
    {
        $d = $r->validate(['base_url' => 'required|string|max:300', 'auth_type' => 'required|in:none,api_key,basic,bearer,oauth2', 'operations' => 'required|array|max:20', 'apply' => 'boolean']);
        SafeUrl::check($d['base_url'], 'base_url');
        $def = Definition::from($r->all());
        $c = CustomConnector::findOrFail($id);
        DB::transaction(function () use ($c, $d, $def) {
            CustomConnector::where('id', $c->id)->lockForUpdate()->first();
            $v = CustomConnectorVersion::create(['custom_connector_id' => $c->id, 'version' => 1 + (int) CustomConnectorVersion::where('custom_connector_id', $c->id)->max('version'), 'base_url' => $d['base_url'], 'auth_type' => $d['auth_type'], 'definition' => $def, 'published_at' => now(), 'created_by' => Actor::current()->userId()]);
            $c->update(['status' => 'active']);
            if ($d['apply'] ?? false) {
                IntegrationAccount::whereIn('custom_connector_version_id', CustomConnectorVersion::where('custom_connector_id', $c->id)->select('id'))->where('status', '!=', 'revoked')->update(['custom_connector_version_id' => $v->id]);
            }
            Audit::log('custom_connector.version', $c, null, ['version' => $v->version, 'applied' => $d['apply'] ?? false]);
        });

        return response()->json(self::custom($c->refresh(), true), 201);
    }

    /** Runs a sample answer through the mapping. Nothing is sent and nothing is saved. */
    public function customTest(Request $r, string $id)
    {
        $c = CustomConnector::findOrFail($id);
        $d = $r->validate(['step' => 'nullable|string|max:60', 'sample' => 'nullable|array', 'definition' => 'nullable|array']);
        $v = CustomConnectorVersion::where('custom_connector_id', $c->id)->orderByDesc('version')->first();
        $def = isset($d['definition']) ? Definition::from($d['definition']) : ($v?->definition ?? throw Problem::conflict('no_version', 'Save a version of this connector first.'));

        return response()->json(Definition::tryOut($c->kind, $def, $d['step'] ?? null, $d['sample'] ?? null));
    }
}
