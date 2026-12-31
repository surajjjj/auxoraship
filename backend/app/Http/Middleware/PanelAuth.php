<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Modules\Platform\Access;
use App\Support\Actor;
use App\Support\Problem;
use App\Support\Tenancy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class PanelAuth
{
    public function handle(Request $request, Closure $next)
    {
        $user = Auth::user() ?? throw new Problem(401, 'unauthenticated', 'Sign in first.');
        if ($user->status !== 'active') {
            Auth::logout();
            throw new Problem(401, 'account_locked', 'This account is not active.');
        }
        $tenant = $request->session()->get('tenant_id') ?? throw new Problem(409, 'choose_company', 'Choose a company first.');
        Tenancy::set($tenant);
        if (in_array(Tenant::whereKey($tenant)->value('status'), ['suspended', 'closed'], true)) {
            throw new Problem(403, 'company_suspended', 'This company account is switched off. Contact Auxoraship support.');
        }
        $access = Access::forUser($user->id) ?? throw new Problem(403, 'no_membership', 'You no longer have access to this company.');
        if ($access['must_enable_mfa'] && ! $request->is('panel/v1/me', 'panel/v1/me/*')) {
            throw new Problem(403, 'mfa_required', 'Turn on two-step sign-in to continue.');
        }
        Actor::become(new Actor('user', $user->id, $access['scopes'], 'live', $access['warehouses']));

        return $next($request);
    }
}
