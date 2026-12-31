<?php

namespace App\Modules\Connectors;

use App\Models\Connector;
use App\Models\ConnectorVersion;
use App\Models\IntegrationAccount;
use App\Support\Problem;

final class Registry
{
    public const COURIERS = [Couriers\Delhivery::class, Couriers\Shadowfax::class, Couriers\AmazonShipping::class, Couriers\Ekart::class, Couriers\Shipway::class, Couriers\Shiprocket::class, Couriers\Fedex::class, Couriers\Dhl::class, Couriers\Aramex::class, Couriers\TestCourier::class];

    public const CHANNELS = [Channels\Shopify::class, Channels\WooCommerce::class, Channels\Magento::class, Channels\BigCommerce::class, Channels\PrestaShop::class, Channels\Wix::class, Channels\AmazonSeller::class, Channels\Flipkart::class, Channels\OpenCart::class];

    public const SERVICES = [Services\Msg91::class, Services\WhatsApp::class, Services\ClearTax::class, Services\Sftp::class];

    /** @return class-string<CourierAdapter|ChannelAdapter|ServiceAdapter>|null */
    public static function classFor(string $code): ?string
    {
        foreach ([...self::COURIERS, ...self::CHANNELS, ...self::SERVICES] as $c) {
            if ($c::code() === $code) {
                return $c;
            }
        }

        return null;
    }

    public static function code(IntegrationAccount $a): string
    {
        return $a->custom_connector_version_id ? 'custom' : Connector::findOrFail(ConnectorVersion::findOrFail($a->connector_version_id)->connector_id)->code;
    }

    /** @return class-string */
    public static function classOf(IntegrationAccount $a): string
    {
        return $a->custom_connector_version_id ? ($a->kind === 'courier' ? Custom\CustomCourier::class : Custom\CustomChannel::class)
            : (self::classFor(self::code($a)) ?? throw Problem::conflict('no_adapter', 'This connector is not built yet.'));
    }

    public static function courier(IntegrationAccount $a): CourierAdapter
    {
        $c = self::classOf($a);

        return new $c($a);
    }

    public static function channel(IntegrationAccount $a): ChannelAdapter
    {
        $c = self::classOf($a);

        return new $c($a);
    }

    public static function service(IntegrationAccount $a): ServiceAdapter
    {
        $c = self::classOf($a);

        return new $c($a);
    }

    /** The adapter for any kind of account. */
    public static function adapter(IntegrationAccount $a): CourierAdapter|ChannelAdapter|ServiceAdapter
    {
        return match ($a->kind) {
            'courier' => self::courier($a), 'channel' => self::channel($a), default => self::service($a)
        };
    }

    /** The working account for one service, such as whatsapp_cloud. */
    public static function active(string $code): ?IntegrationAccount
    {
        $versions = ConnectorVersion::whereIn('connector_id', Connector::where('code', $code)->select('id'))->pluck('id');

        return IntegrationAccount::where('kind', 'service')->where('status', 'active')->whereIn('connector_version_id', $versions)->orderBy('created_at')->first();
    }

    /** Runs an adapter call and turns a failed login into a normal answer. */
    public static function safely(IntegrationAccount $a, \Closure $call): Result
    {
        try {
            $r = $call();
        } catch (LoginFailed $e) {
            if ($e->credentialsRejected) {
                Accounts::markError($a, $e->getMessage());
            }

            return Result::refused('login_failed', $e->getMessage());
        } catch (Problem $e) {
            return Result::refused($e->problemCode, $e->getMessage());
        }
        if ($r->code === 'login_failed') {
            Accounts::markError($a, $r->message);
        } elseif ($r->isOk() && ($a->status === 'error' || ! $a->last_success_at || $a->last_success_at->lt(now()->subMinutes(10)))) {
            $a->update(['status' => $a->status === 'error' ? 'active' : $a->status, 'last_error' => null, 'last_success_at' => now()]);
        }

        return $r;
    }
}
