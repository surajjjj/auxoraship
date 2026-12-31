<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Cursor pages in the shape the public API promises: {data, page: {next_cursor, has_more, total?}}. */
final class Listing
{
    /**
     * @param  array<string, string>  $sorts  public name => column
     * @param  callable(Model): array|null  $map
     */
    public static function page(Request $r, Builder $q, ?callable $map = null, array $sorts = ['created_at' => 'created_at'], string $default = '-created_at'): JsonResponse
    {
        $limit = max(1, min(200, (int) $r->query('limit', 50)));
        $sort = (string) $r->query('sort', $default);
        $dir = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $name = ltrim($sort, '-');
        $table = $q->getModel()->getTable();
        $column = $sorts[$name] ?? throw Problem::invalid('sort', 'Sort by one of: '.implode(', ', array_keys($sorts)).'.');
        $total = $r->boolean('with_total') ? (clone $q)->toBase()->getCountForPagination() : null;
        $page = $q->orderBy("$table.$column", $dir)->orderBy("$table.id", $dir)
            ->cursorPaginate($limit, ["$table.*"], 'cursor', $r->query('cursor'));

        return response()->json([
            'data' => array_map($map ?? fn ($m) => $m->toArray(), $page->items()),
            'page' => array_filter([
                'next_cursor' => $page->nextCursor()?->encode(),
                'has_more' => $page->hasMorePages(),
                'total' => $total,
            ], fn ($v) => $v !== null),
        ]);
    }

    /** Applies ?name=a,b filters for plain columns. */
    public static function filter(Request $r, Builder $q, array $columns): Builder
    {
        foreach ($columns as $name => $column) {
            $name = is_int($name) ? $column : $name;
            $value = $r->query($name);
            if (is_string($value) && $value !== '') {
                $q->whereIn($q->getModel()->getTable().'.'.$column, explode(',', $value));
            }
        }

        return $q;
    }

    public static function dates(Request $r, Builder $q, string $column, string $prefix): Builder
    {
        $tz = Settings::timezone();
        if ($from = $r->query("{$prefix}_from")) {
            $q->where($column, '>=', CarbonImmutable::parse($from, $tz)->utc());
        }
        if ($to = $r->query("{$prefix}_to")) {
            $at = CarbonImmutable::parse($to, $tz);
            $q->where($column, '<=', (strlen($to) <= 10 ? $at->endOfDay() : $at)->utc());
        }

        return $q;
    }
}
