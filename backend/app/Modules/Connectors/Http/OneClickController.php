<?php

namespace App\Modules\Connectors\Http;

use App\Modules\Connectors\Accounts;
use App\Modules\Connectors\OneClick;
use App\Modules\Connectors\PlatformApps;
use App\Support\Problem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

final class OneClickController
{
    public function start(Request $r)
    {
        $d = $r->validate(['connector_code' => 'required|string|max:60', 'shop' => 'nullable|string|max:255', 'url' => 'nullable|string|max:255', 'integration_id' => 'nullable|uuid']);

        return response()->json(['url' => OneClick::start($d['connector_code'], $d)]);
    }

    public function finish(Request $r)
    {
        $q = $r->validate(['answer' => 'required|array|max:30', 'answer.*' => 'nullable|string|max:4000'])['answer'];

        return response()->json(Accounts::present(OneClick::finish(array_map(strval(...), $q)), true));
    }

    /** Called by the WooCommerce store. It must get a 200, or it deletes the new key again. */
    public function woocommerce(Request $r)
    {
        return OneClick::wooKeys((array) json_decode($r->getContent(), true)) ? response()->json(['ok' => true]) : throw Problem::notFound('Attempt');
    }

    // ---- Platform administrator

    public function apps()
    {
        self::admin();

        return response()->json(['return_url' => OneClick::returnUrl(), 'woocommerce_ready' => OneClick::info('woocommerce')['ready'], 'data' => PlatformApps::present()]);
    }

    public function saveApp(Request $r, string $code)
    {
        $u = self::admin(true);
        PlatformApps::save($code, $r->validate(['credentials' => 'required|array'])['credentials'], $u->id);
        Log::notice('platform app saved', ['app' => $code, 'user' => $u->id]);

        return $this->apps();
    }

    private static function admin(bool $write = false)
    {
        $u = Auth::user() ?? throw new Problem(401, 'unauthenticated', 'Sign in first.');
        if (! $u->is_platform_admin) {
            throw new Problem(403, 'missing_permission', 'Only Auxoraship staff can see this.');
        }
        // These apps open the stores of every company, so a password alone is not enough.
        if ($write && ! $u->userMfaMethods()->where('type', 'totp')->whereNotNull('confirmed_at')->exists()) {
            throw new Problem(403, 'mfa_required', 'Turn on two-step sign-in to continue.');
        }

        return $u;
    }
}
