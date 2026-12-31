<?php

namespace App\Models;

use App\Support\TenantModel;

/** Message templates by channel and language. */
class NotificationTemplate extends TenantModel
{
    protected $table = 'notification_templates';

    protected $casts = [
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function notificationsByTemplate(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(\App\Models\Notification::class, 'template_id');
    }
}
