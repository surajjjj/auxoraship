<?php

namespace App\Support;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;

final class Audit
{
    public static function log(string $action, ?Model $subject = null, ?array $before = null, ?array $after = null, ?string $subjectType = null): void
    {
        $actor = Actor::current();
        $request = app()->runningInConsole() ? null : request();
        AuditLog::create([
            'actor_type' => $actor->type,
            'actor_id' => $actor->id,
            'action' => $action,
            'subject_type' => $subjectType ?? ($subject ? $subject->getTable() : 'tenant'),
            'subject_id' => $subject?->getKey() ?? Tenancy::id(),
            'before_data' => $before,
            'after_data' => $after,
            'ip' => $request?->ip(),
            'user_agent' => $request ? substr((string) $request->userAgent(), 0, 300) : null,
            'request_id' => $request?->attributes->get('request_id'),
        ]);
    }

    /** Saves the model and records only the fields that changed. */
    public static function save(string $action, Model $model): void
    {
        $new = $model->getDirty();
        $old = array_intersect_key($model->getRawOriginal(), $new);
        $isNew = ! $model->exists;
        $model->save();
        if ($new) {
            self::log($action, $model, $isNew ? null : $old, $new);
        }
    }
}
