<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Holds the current tenant for this process and tells PostgreSQL about it.
 * Row-level security reads the same setting, so a missing tenant returns no rows instead of everyone's rows.
 */
final class Tenancy
{
    private static ?string $id = null;

    public static function id(): ?string
    {
        return self::$id;
    }

    public static function require(): string
    {
        return self::$id ?? throw new \LogicException('No tenant is set.');
    }

    public static function set(?string $id): void
    {
        self::$id = $id;
        DB::select("select set_config('app.tenant_id', ?, false)", [$id ?? '']);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function run(string $id, Closure $work): mixed
    {
        $before = self::$id;
        self::set($id);
        try {
            return $work();
        } finally {
            try {
                self::set($before);
            } catch (\Throwable) {
                // The transaction is already broken: drop the connection so the old setting cannot leak.
                self::$id = $before;
                DB::purge();
                if ($before) {
                    self::set($before);
                }
            }
        }
    }

    /** Runs the work once for each active tenant. One failing tenant does not stop the others. */
    public static function each(Closure $work): void
    {
        foreach (DB::select('select tenant_id from working_tenants()') as $row) {
            try {
                self::run($row->tenant_id, fn () => $work($row->tenant_id));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}
