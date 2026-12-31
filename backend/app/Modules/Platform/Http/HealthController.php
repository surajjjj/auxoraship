<?php

namespace App\Modules\Platform\Http;

use App\Modules\Platform\Access;
use App\Modules\Platform\Monitor;
use App\Support\Problem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

final class HealthController
{
    public function show()
    {
        Access::staff();

        return response()->json(Monitor::present());
    }

    public function save(Request $r)
    {
        $u = Access::staff(true);
        Monitor::save($r->validate(['emails' => 'nullable|array|max:5', 'emails.*' => 'email:rfc|max:190', 'webhook_url' => 'nullable|string|max:1000', 'heartbeat_url' => 'nullable|string|max:1000']), $u->id);
        Log::notice('alert settings saved', ['user' => $u->id]);

        return $this->show();
    }

    public function test()
    {
        Access::staff(true);
        $sent = Monitor::send('Test from Auxoraship', 'If you read this, server alerts reach you.') ?: throw Problem::conflict('nobody', 'Save an email address or a webhook first.');
        $errors = array_filter($sent);

        return $errors ? throw Problem::conflict('not_sent', implode(' ', array_map(fn ($k, $e) => "$k: $e", array_keys($errors), $errors))) : response()->json(['sent_to' => array_keys($sent)]);
    }
}
