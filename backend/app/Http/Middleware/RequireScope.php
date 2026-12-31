<?php

namespace App\Http\Middleware;

use App\Support\Actor;
use App\Support\Problem;
use Closure;
use Illuminate\Http\Request;

final class RequireScope
{
    public function handle(Request $request, Closure $next, string $module, string $right)
    {
        $scope = "$module:$right";
        if (! Actor::current()->can($scope)) {
            throw new Problem(403, 'missing_permission', "This needs the $scope permission.");
        }

        return $next($request);
    }
}
