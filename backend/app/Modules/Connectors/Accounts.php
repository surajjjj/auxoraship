<?php

namespace App\Modules\Connectors;

use App\Models\Connector;
use App\Models\ConnectorVersion;
use App\Models\Courier;
use App\Models\CourierService;
use App\Models\CustomConnector;
use App\Models\CustomConnectorVersion;
use App\Models\InboundEndpoint;
use App\Models\IntegrationAccount;
use App\Models\IntegrationCredential;
use App\Models\SalesChannel;
use App\Models\Shipment;
use App\Models\SyncCursor;
use App\Models\Wallet;
use App\Models\Warehouse;
use App\Models\WarehouseProviderLocation;
use App\Modules\Events\Outbox;
use App\Modules\Finance\Ledger;
use App\Support\Audit;
use App\Support\Problem;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Connecting, testing and disconnecting stores and couriers. */
final class Accounts
{
    /** @param  ?array  $granted  what the provider gave after a one-click sign-in (see OneClick) */
    public static function create(array $d, ?array $granted = null): IntegrationAccount
    {
        if (! empty($d['custom_connector_id'])) {
            $custom = CustomConnector::findOrFail($d['custom_connector_id']);
            $version = CustomConnectorVersion::where('custom_connector_id', $custom->id)->orderByDesc('version')->first() ?? throw Problem::conflict('no_version', 'Save a version of this connector first.');
            $kind = $custom->kind;
            if (! in_array($kind, ['channel', 'courier'], true)) {
                throw Problem::conflict('kind_not_supported', 'Only store and courier connectors can be connected.');
            }
            $link = ['custom_connector_version_id' => $version->id];
            $class = $kind === 'courier' ? Custom\CustomCourier::class : Custom\CustomChannel::class;
            $fields = self::customFields($version);
        } else {
            $c = Connector::where('code', $d['connector_code'])->first() ?? throw Problem::notFound('Connector');
            $class = Registry::classFor($c->code) ?? throw Problem::conflict('not_built', "{$c->name} is not built yet. {$c->access_note}");
            if (! in_array($c->status, ['beta', 'live'], true)) {
                throw Problem::conflict('not_available', "{$c->name} cannot be connected yet. {$c->access_note}");
            }
            if ($c->code === 'test_courier' && ! config('auxoraship.test_courier_enabled')) {
                throw Problem::conflict('test_courier_off', 'The test courier is switched off on this server.');
            }
            $kind = in_array($c->kind, ['channel', 'service'], true) ? $c->kind : 'courier';
            $link = ['connector_version_id' => ConnectorVersion::where('connector_id', $c->id)->orderByDesc('released_at')->firstOrFail()->id];
            $fields = $class::fields();
            if ($c->code === 'test_courier') {
                $d['environment'] = 'sandbox';
            }
        }
        $credentials = $granted ? $granted['credentials'] : self::clean($fields, $d['credentials'] ?? [], []);

        $a = DB::transaction(function () use ($d, $kind, $link, $credentials, $class, $granted) {
            $a = IntegrationAccount::create($link + ['kind' => $kind, 'label' => $d['label'], 'environment' => $d['environment'] ?? 'live', 'settings' => $d['settings'] ?? []]);
            Vault::put($a, 'api_key', $credentials);
            self::putTokens($a, $granted ?? []);
            $secret = Str::random(40);
            Vault::put($a, 'webhook_secret', $secret);
            InboundEndpoint::create(['integration_account_id' => $a->id, 'public_token' => Str::lower(Str::random(40)), 'verification' => $kind === 'courier' ? $class::webhookVerification() : 'hmac_sha256']);
            if ($kind === 'channel') {
                $name = $d['label'];
                for ($i = 2; SalesChannel::where('name', $name)->exists(); $i++) {
                    $name = "{$d['label']} $i";
                }
                SalesChannel::create(['integration_account_id' => $a->id, 'name' => $name, 'type' => 'connected', 'import_from' => $d['import_from'] ?? now()->subDays(7), 'default_warehouse_id' => $d['default_warehouse_id'] ?? null]);
            } elseif ($kind === 'courier') {
                $courier = $a->custom_connector_version_id ? null : Courier::where('code', Registry::code($a))->value('id');
                self::addServices($a, $courier, $class::services());
                Wallet::create(['integration_account_id' => $a->id, 'ledger_account_id' => Ledger::account('1300', $a)->id]);
            }
            Audit::log('integration.connected', $a, null, ['label' => $a->label, 'environment' => $a->environment]);

            return $a;
        });

        self::test($a);

        return $a->refresh();
    }

    /** Adds the services that are missing. Services a person switched off stay off. */
    private static function addServices(IntegrationAccount $a, ?string $courier, array $services): int
    {
        $have = CourierService::where('integration_account_id', $a->id)->get()->keyBy('provider_service_code');
        $new = 0;
        foreach ($services as $s) {
            $facts = ['name' => mb_substr($s['name'], 0, 120), 'mode' => $s['mode'], 'supports_cod' => $s['cod'], 'supports_reverse' => $s['reverse'], 'supports_multi_package' => $s['multi'], 'max_weight_g' => $s['max_weight_g'], 'volumetric_divisor' => $s['divisor']];
            if ($old = $have->get($s['code'])) {
                $old->update($facts);
            } else {
                CourierService::create($facts + ['integration_account_id' => $a->id, 'courier_id' => $courier, 'provider_service_code' => $s['code']]);
                $new++;
            }
        }

        return $new;
    }

    public static function customFields(CustomConnectorVersion $v): array
    {
        $f = fn ($k, $l, $t = 'password') => ['key' => $k, 'label' => $l, 'type' => $t, 'required' => true];

        return [...match ($v->auth_type) {
            'none' => [], 'api_key' => [$f('api_key', 'API key')], 'bearer' => [$f('token', 'Token')],
            'basic' => [$f('username', 'User name', 'text'), $f('password', 'Password')], 'oauth2' => [$f('client_id', 'Client ID', 'text'), $f('client_secret', 'Client secret')],
        }, ...($v->definition['fields'] ?? [])];
    }

    public static function clean(array $fields, array $given, array $old): array
    {
        $out = [];
        foreach ($fields as $f) {
            $v = trim((string) ($given[$f['key']] ?? ''));
            $v = $v === '' ? ($old[$f['key']] ?? '') : $v;
            if ($v === '' && ! empty($f['required'])) {
                throw Problem::invalid('credentials.'.$f['key'], "{$f['label']} is needed.", 'required');
            }
            if (isset($f['options']) && $v !== '' && ! array_key_exists($v, $f['options'])) {
                throw Problem::invalid('credentials.'.$f['key'], "Choose a value for {$f['label']}.");
            }
            if (mb_strlen($v) > 8000) {
                throw Problem::invalid('credentials.'.$f['key'], "{$f['label']} is too long.");
            }
            $out[$f['key']] = $v;
        }

        return $out;
    }

    public static function fields(IntegrationAccount $a): array
    {
        return $a->custom_connector_version_id ? self::customFields(CustomConnectorVersion::findOrFail($a->custom_connector_version_id)) : Registry::classOf($a)::fields();
    }

    public static function update(IntegrationAccount $a, array $d): void
    {
        if (isset($d['label'])) {
            $a->label = $d['label'];
        }
        if (isset($d['settings'])) {
            $a->settings = array_replace($a->settings ?? [], $d['settings']);
        }
        Audit::save('integration.updated', $a);
        if (! empty($d['credentials'])) {
            if (self::viaApp($a)) {
                throw Problem::conflict('one_click', 'This account was connected by signing in, so it has no keys to change. Connect it again instead.');
            }
            Vault::put($a, 'api_key', self::clean(self::fields($a), $d['credentials'], Vault::get($a, 'api_key') ?: []));
            self::dropTokens($a);
            Audit::log('integration.credentials_changed', $a);
            self::test($a);
        }
    }

    /** A new sign-in for an account that exists. Its orders, shipments and settings stay. */
    public static function renew(IntegrationAccount $a, array $granted): void
    {
        DB::transaction(function () use ($a, $granted) {
            $was = self::viaApp($a);
            Vault::put($a, 'api_key', $granted['credentials']);
            self::dropTokens($a);
            self::putTokens($a, $granted);
            // Another app signs webhooks in another way, so they are registered again.
            $same = $was === (($granted['credentials']['via'] ?? '') === 'app');
            $a->update(['status' => 'pending', 'settings' => ($same ? [] : ['webhooks_on' => false]) + ($a->settings ?? [])]);
            Audit::log('integration.connected_again', $a);
        });
        self::test($a);
    }

    private static function putTokens(IntegrationAccount $a, array $granted): void
    {
        foreach (['access' => 300, 'refresh' => 0] as $k => $early) {
            if (isset($granted[$k])) {
                Vault::put($a, "oauth_$k", $granted[$k][0], now()->addSeconds(max(60, $granted[$k][1] - $early)));
            }
        }
    }

    public static function viaApp(IntegrationAccount $a): bool
    {
        return ((Vault::get($a, 'api_key') ?: [])['via'] ?? '') === 'app';
    }

    private static function dropTokens(IntegrationAccount $a): void
    {
        IntegrationCredential::where('integration_account_id', $a->id)->whereIn('credential_type', ['oauth_access', 'oauth_refresh'])->whereNull('superseded_at')->update(['superseded_at' => now(), 'ciphertext' => '\\x', 'wrapped_data_key' => '\\x']);
    }

    /** @return array{succeeded: bool, checks: list<array{name: string, passed: bool, message: string}>} */
    public static function test(IntegrationAccount $a): array
    {
        if (in_array($a->status, ['revoked', 'disabled'], true)) {
            throw Problem::conflict('account_off', 'Turn this account on first.');
        }
        $adapter = Registry::adapter($a);
        $r = Registry::safely($a, fn () => $adapter->check());
        $checks = [['name' => 'Login', 'passed' => $r->isOk(), 'message' => $r->isOk() ? 'The provider accepted the login.' : (string) $r->message]];
        if (! $r->isOk()) {
            $a->update(['status' => 'error', 'last_error' => $r->message]);

            return ['succeeded' => false, 'checks' => $checks];
        }
        $external = $r->data['external_account_id'] ?? null;
        if ($external && IntegrationAccount::where('id', '!=', $a->id)->where('connector_version_id', $a->connector_version_id)->where('environment', $a->environment)->where('external_account_id', $external)->exists()) {
            $a->update(['status' => 'error', 'last_error' => 'This store is already connected.']);

            return ['succeeded' => false, 'checks' => [['name' => 'Account', 'passed' => false, 'message' => 'This store is already connected under another name.']]];
        }
        $first = $a->last_success_at === null;
        $a->update(['status' => 'active', 'last_error' => null, 'last_success_at' => now(), 'external_account_id' => $external ?? $a->external_account_id]);
        if ($first) {
            Outbox::emit('integration.connected', $a, ['integration_id' => $a->id, 'label' => $a->label, 'kind' => $a->kind]);
        }
        if ($a->kind === 'channel') {
            SyncCursor::firstOrCreate(['integration_account_id' => $a->id, 'resource' => 'orders'], ['next_poll_at' => now()]);
            if (empty($a->settings['webhooks_on'])) {
                $w = Registry::safely($a, fn () => $adapter->registerWebhooks(self::hookUrl($a), (string) Vault::get($a, 'webhook_secret')));
                $a->update(['settings' => ['webhooks_on' => $w->isOk()] + ($a->settings ?? [])]);
                $checks[] = ['name' => 'Webhooks', 'passed' => $w->isOk(), 'message' => $w->isOk() ? 'New orders arrive at once.' : $w->message.' Orders are still checked every 5 minutes.'];
            }
        } elseif ($adapter instanceof Services\Sftp) {
            SyncCursor::firstOrCreate(['integration_account_id' => $a->id, 'resource' => 'files'], ['next_poll_at' => now()]);
        } elseif ($a->kind === 'courier') {
            $list = Registry::safely($a, fn () => $adapter->accountServices() ?? Result::ok());
            if (! $list->isOk()) {
                $checks[] = ['name' => 'Couriers', 'passed' => false, 'message' => (string) $list->message];
            } elseif (isset($list->data['services'])) {
                $courier = Courier::where('code', Registry::code($a))->value('id');
                $new = self::addServices($a, $courier, $list->data['services']);
                CourierService::where('integration_account_id', $a->id)->whereNotIn('provider_service_code', array_column($list->data['services'], 'code'))->update(['is_enabled' => false]);
                $checks[] = ['name' => 'Couriers', 'passed' => true, 'message' => count($list->data['services'])." couriers in this account, $new of them new here."];
            }
            foreach ($first ? Warehouse::where('is_active', true)->get() : [] as $wh) {
                $w = self::registerWarehouse($a, $wh);
                $checks[] = ['name' => "Warehouse {$wh->code}", 'passed' => $w->isOk(), 'message' => $w->isOk() ? 'Registered with the courier.' : (string) $w->message];
            }
        }

        return ['succeeded' => true, 'checks' => $checks];
    }

    public static function registerWarehouse(IntegrationAccount $a, Warehouse $wh): Result
    {
        $r = Registry::safely($a, fn () => Registry::courier($a)->registerWarehouse(self::warehouse($wh)));
        WarehouseProviderLocation::updateOrCreate(['warehouse_id' => $wh->id, 'integration_account_id' => $a->id],
            ['provider_location_id' => (string) ($r->data['location_id'] ?? $wh->code), 'status' => $r->isOk() ? 'verified' : ($r->status === 'refused' ? 'rejected' : 'pending'), 'verified_at' => $r->isOk() ? now() : null]);

        return $r;
    }

    public static function warehouse(Warehouse $w): array
    {
        return ['code' => $w->code, 'provider_name' => $w->name, 'name' => $w->contact_name ?: $w->name, 'warehouse_name' => $w->name, 'phone' => $w->phone, 'email' => Settings::get('brand.support_email'), 'line1' => $w->line1, 'line2' => $w->line2, 'city' => $w->city, 'state' => $w->state, 'postal_code' => $w->postal_code, 'country' => $w->country, 'gstin' => $w->gstin];
    }

    public static function hookUrl(IntegrationAccount $a): string
    {
        return rtrim(config('auxoraship.public_url'), '/').'/hooks/'.InboundEndpoint::where('integration_account_id', $a->id)->value('public_token');
    }

    public static function markError(IntegrationAccount $a, ?string $message): void
    {
        $was = $a->status;
        $a->update(['status' => 'error', 'last_error' => mb_substr((string) $message, 0, 500)]);
        if ($was === 'active') {
            Outbox::emit('integration.error', $a, ['integration_id' => $a->id, 'label' => $a->label, 'error' => $a->last_error]);
        }
    }

    public static function disconnect(IntegrationAccount $a): void
    {
        $open = Shipment::whereIn('courier_service_id', CourierService::where('integration_account_id', $a->id)->select('id'))->whereIn('status', ['booking', 'booking_unknown', 'booked', 'pickup_scheduled', 'picked_up', 'in_transit', 'out_for_delivery', 'ndr', 'rto_initiated', 'rto_in_transit', 'cancel_requested'])->where('is_test', false)->count();
        if ($open) {
            throw Problem::conflict('open_shipments', "$open shipments are still moving with this account. Turn it off for new bookings instead, and disconnect it later.");
        }
        DB::transaction(function () use ($a) {
            $a->update(['status' => 'revoked', 'last_error' => null, 'external_account_id' => null]);
            IntegrationCredential::where('integration_account_id', $a->id)->whereNull('superseded_at')->update(['superseded_at' => now(), 'ciphertext' => '\\x', 'wrapped_data_key' => '\\x']);
            InboundEndpoint::where('integration_account_id', $a->id)->update(['is_active' => false]);
            SyncCursor::where('integration_account_id', $a->id)->delete();
            CourierService::where('integration_account_id', $a->id)->update(['is_enabled' => false]);
            SalesChannel::where('integration_account_id', $a->id)->update(['is_active' => false]);
            Audit::log('integration.disconnected', $a);
        });
    }

    public static function present(IntegrationAccount $a, bool $full = false): array
    {
        $code = Registry::code($a);
        $out = ['id' => $a->id, 'connector_code' => $code, 'label' => $a->label, 'kind' => $a->kind, 'environment' => $a->environment, 'status' => $a->status, 'last_success_at' => $a->last_success_at, 'last_error' => $a->last_error,
            'connector_name' => $a->custom_connector_version_id ? CustomConnector::find(CustomConnectorVersion::find($a->custom_connector_version_id)?->custom_connector_id)?->name : Connector::where('code', $code)->value('name')];
        if ($full) {
            $via = $a->status !== 'revoked' && self::viaApp($a);
            $c = $a->status === 'revoked' ? [] : (Vault::get($a, 'api_key') ?: []);
            $class = Registry::classOf($a);
            $out += ['via_app' => $via, 'one_click' => OneClick::info($code), 'fields' => $via ? [] : array_map(fn ($f) => $f + ['value' => ($f['type'] ?? '') === 'password' ? null : ($c[$f['key']] ?? null), 'is_set' => ($c[$f['key']] ?? '') !== ''], self::fields($a)),
                'settings' => $a->settings, 'webhook_url' => self::hookUrl($a), 'webhook_help' => $class::webhookHelp(), 'webhook_secret_set' => Vault::get($a, 'webhook_secret') !== null];
        }

        return $out;
    }
}
