<?php

namespace App\Models;

use App\Support\TenantModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Message templates by channel and language. */
class NotificationTemplate extends TenantModel
{
    protected $table = 'notification_templates';

    protected $attributes = ['language' => 'en', 'status' => 'draft'];

    protected $casts = [
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    public function notificationsByTemplate(): HasMany
    {
        return $this->hasMany(Notification::class, 'template_id');
    }
}
