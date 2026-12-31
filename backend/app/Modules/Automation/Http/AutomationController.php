<?php

namespace App\Modules\Automation\Http;

use App\Models\AutomationRule;
use App\Models\AutomationRuleVersion;
use App\Models\AutomationRun;
use App\Modules\Automation\Engine;
use App\Modules\Notifications\Templates;
use App\Support\Actor;
use App\Support\Audit;
use App\Support\Conditions;
use App\Support\Listing;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AutomationController
{
    public function meta()
    {
        return response()->json(['triggers' => Engine::TRIGGERS, 'actions' => Engine::ACTIONS, 'fields' => Conditions::FIELDS, 'ops' => Conditions::OPS, 'templates' => array_keys(Templates::ALL)]);
    }

    /** No conditions means {} in JSON, not []. */
    private static function shape(array $d): array
    {
        return ['conditions' => (object) ($d['conditions'] ?? []), 'actions' => $d['actions'] ?? []];
    }

    private static function rule(AutomationRule $x): array
    {
        return $x->only('id', 'name', 'trigger_event', 'priority', 'status', 'created_at', 'updated_at') + ['version' => $x->current_version, 'definition' => self::shape(AutomationRuleVersion::where('automation_rule_id', $x->id)->where('version', $x->current_version)->value('definition') ?? []),
            'last_run' => AutomationRun::whereIn('automation_rule_version_id', AutomationRuleVersion::where('automation_rule_id', $x->id)->select('id'))->orderByDesc('created_at')->first()?->only('status', 'created_at', 'error')];
    }

    public function index(Request $r)
    {
        return Listing::page($r, Listing::filter($r, AutomationRule::query(), ['status', 'trigger_event']), self::rule(...), ['priority' => 'priority', 'created_at' => 'created_at'], 'priority');
    }

    public function store(Request $r)
    {
        return $this->save(new AutomationRule, $r, 201);
    }

    public function update(Request $r, string $id)
    {
        return $this->save(AutomationRule::findOrFail($id), $r, 200);
    }

    private function save(AutomationRule $x, Request $r, int $status)
    {
        $d = $r->validate(['name' => 'required|string|max:120', 'trigger_event' => 'required|in:'.implode(',', array_keys(Engine::TRIGGERS)), 'priority' => 'integer|min:1|max:10000', 'status' => 'in:draft,active,paused', 'definition' => 'required|array']);
        $def = array_intersect_key($d['definition'], array_flip(['conditions', 'actions']));
        Engine::validate($def);

        return DB::transaction(function () use ($x, $d, $def, $status) {
            $x->fill(array_diff_key($d, ['definition' => 1]));
            $old = $x->exists ? AutomationRuleVersion::where('automation_rule_id', $x->id)->where('version', $x->current_version)->value('definition') : null;
            $changed = json_encode($old) !== json_encode($def);
            if ($x->exists && $changed) {
                $x->current_version++;
            }
            $x->exists || $x->current_version = 1;
            Audit::save($x->exists ? 'automation.updated' : 'automation.created', $x);
            // Runs keep pointing to the version they used, so history stays true.
            $changed && AutomationRuleVersion::create(['automation_rule_id' => $x->id, 'version' => $x->current_version, 'definition' => $def, 'created_by' => Actor::current()->userId()]);

            return response()->json(self::rule($x->refresh()), $status);
        });
    }

    public function status(Request $r, string $id)
    {
        $x = AutomationRule::findOrFail($id);
        $x->fill($r->validate(['status' => 'required|in:active,paused']));
        Audit::save('automation.'.$x->status, $x);

        return response()->json(self::rule($x));
    }

    public function runs(Request $r)
    {
        $q = AutomationRun::with('automationRuleVersion.automationRule', 'automationRunSteps');
        if ($id = $r->query('rule_id')) {
            $q->whereIn('automation_rule_version_id', AutomationRuleVersion::where('automation_rule_id', $id)->select('id'));
        }

        return Listing::page($r, Listing::filter($r, $q, ['status']), fn ($x) => $x->only('id', 'status', 'resume_at', 'error', 'finished_at', 'created_at') + ['rule_id' => $x->automationRuleVersion->automation_rule_id, 'rule_name' => $x->automationRuleVersion->automationRule->name, 'version' => $x->automationRuleVersion->version,
            'steps' => $x->automationRunSteps->sortBy('step_key', SORT_NATURAL)->map(fn ($s) => $s->only('step_key', 'type', 'status', 'attempts', 'input', 'output', 'error'))->values()]);
    }
}
