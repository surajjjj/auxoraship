<?php

namespace App\Modules\Intelligence\Http;

use App\Models\AiPrediction;
use App\Models\Order;
use App\Models\ReportExport;
use App\Models\Shipment;
use App\Modules\Files\Http\FileController;
use App\Modules\Intelligence\Ask;
use App\Modules\Intelligence\MakeReport;
use App\Modules\Intelligence\Overview;
use App\Modules\Intelligence\Reports;
use App\Modules\Intelligence\Scorer;
use App\Support\Actor;
use App\Support\Audit;
use App\Support\Listing;
use App\Support\Problem;
use Illuminate\Http\Request;

final class InsightController
{
    public function overview(Request $r)
    {
        return response()->json(Overview::get(max(7, min(90, (int) $r->query('days', 30)))));
    }

    public function predictions(Request $r)
    {
        $q = Listing::filter($r, AiPrediction::query(), ['type', 'label', 'subject_type', 'subject_id']);

        return Listing::page($r, $q, fn ($p) => $p->only('id', 'type', 'subject_type', 'subject_id', 'score', 'label', 'reasons', 'model_version', 'created_at') + ['subject' => $p->subject_type === 'orders' ? Order::whereKey($p->subject_id)->value('order_number') : ($p->subject_type === 'shipments' ? Shipment::whereKey($p->subject_id)->value('number') : null)]);
    }

    public function ask(Request $r)
    {
        return response()->json(Ask::answer($r->validate(['question' => 'required|string|max:300'])['question']));
    }

    public function forecast()
    {
        return response()->json(['couriers' => Reports::forecast(), 'repeat_returners' => Scorer::repeatReturners()]);
    }

    public static function type(string $t): void
    {
        $x = Reports::TYPES[$t] ?? throw Problem::invalid('type', 'Unknown report. Use one of: '.implode(', ', array_keys(Reports::TYPES)).'.');
        if (! Actor::current()->can($x[1].':read')) {
            throw new Problem(403, 'missing_permission', "This report needs the {$x[1]}:read permission.");
        }
    }

    public function types()
    {
        return response()->json(['data' => array_map(fn ($k, $v) => ['type' => $k, 'name' => $v[0], 'allowed' => Actor::current()->can($v[1].':read')], array_keys(Reports::TYPES), Reports::TYPES)]);
    }

    private static function filters(Request $r): array
    {
        return array_filter($r->validate(['filters' => 'nullable|array', 'filters.from' => 'nullable|date', 'filters.to' => 'nullable|date', 'filters.status' => 'nullable|string|max:60', 'filters.warehouse_id' => 'nullable|uuid', 'filters.sales_channel_id' => 'nullable|uuid', 'filters.integration_account_id' => 'nullable|uuid'])['filters'] ?? [], fn ($v) => $v !== null && $v !== '');
    }

    public function preview(Request $r)
    {
        $t = (string) $r->input('type');
        self::type($t);

        return response()->json(Reports::preview($t, self::filters($r)));
    }

    public function store(Request $r)
    {
        $t = (string) $r->input('type');
        self::type($t);
        $e = ReportExport::create(['type' => $t, 'filters' => self::filters($r) ?: new \stdClass, 'requested_by' => Actor::current()->userId()]);
        Audit::log('report.exported', $e, null, ['type' => $t]);
        MakeReport::dispatch($e->id);

        return response()->json(FileController::report($e->refresh()), 202);
    }

    public function index(Request $r)
    {
        return Listing::page($r, ReportExport::whereIn('type', array_keys(array_filter(Reports::TYPES, fn ($v) => Actor::current()->can($v[1].':read')))), FileController::report(...));
    }
}
