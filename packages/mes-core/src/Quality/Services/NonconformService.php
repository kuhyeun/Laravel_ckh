<?php

namespace MesCore\Quality\Services;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Menu\Services\MenuPermissionService;
use MesCore\Order\Models\SalesOrderLine;
use MesCore\Production\Models\ProductionPlan;
use MesCore\Production\Models\WorkOrder;
use MesCore\Quality\Models\Defect;
use MesCore\Quality\Models\NonconformAction;

/**
 * 부적합품 처리 ( 12-09 · 품질관리 6012 )
 *   대상 = 공정 · 외주 · 출하검사 불량 ( 초 · 중 · 종물 · 취소된 불량 제외 )
 *   처리 = 폐기 / 새로 생산( 작업지시 또는 생산계획 ) — 수량을 나눠 여러 번 ( 현물수정은 12-09 재설계로 뺐다 — 현물수정관리 )
 *     재고는 움직이지 않는다 : 출하검사 불량은 검사 때 이미 재고에서 빠졌고( SCRAP_INSP ) 공정 불량은 재고에 들어온 적이 없다
 *   재생산 계획 · 지시는 원래 수주 줄에 잇되( rework_action_idx ) 수주의 계획 · 지시 수량 집계에서 뺀다 · 수량은 불량의 남은 처리 수량 안에서
 *   계획 · 지시를 지우거나 취소하면 그 처리는 살아 있지 않은 것이 된다( LIVE ) → 저절로 처리 대기로 돌아온다
 */
class NonconformService {
    use \MesCore\Support\FormatsQty;

    public const PAGE = 'Quality/NonconformManage';
    public const INSP_TYPES = ['PROCESS', 'SUBCON', 'SHIPPING'];
    private const EPS = 0.000001;

    // 살아 있는 처리 ( 별칭 a )
    public const LIVE = "a.is_canceled = 'N' AND (a.action IN ('SCRAP','CLOSED')
        OR EXISTS (SELECT 1 FROM work_order w2 WHERE w2.work_order_idx = a.work_order_idx AND w2.status <> 'CANCELED')
        OR EXISTS (SELECT 1 FROM production_plan p2 WHERE p2.production_plan_idx = a.production_plan_idx AND p2.status <> 'CANCELED'))";

    public static function live() {
        return DB::table('nonconform_action as a')->whereRaw('(' . self::LIVE . ')');
    }

    // 처리 대상인 불량인가 — 아니면 오류
    public function defect(int $defectIdx, bool $lock = false): Defect {
        $d = Defect::whereKey($defectIdx)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $stage = $d?->inspection_idx ? (string) DB::table('inspection')->where('inspection_idx', $d->inspection_idx)->value('insp_type') : '';
        if (!$d || $d->is_canceled === 'Y' || !in_array($d->insp_type, self::INSP_TYPES, true) || str_starts_with($stage, 'IFL_')) {
            throw ValidationException::withMessages(['rework' => ['처리할 수 있는 불량이 아닙니다. 새로고침하세요.']]);
        }
        return $d;
    }

    public function remaining(Defect $d, ?int $exceptAction = null): float {
        $done = (float) self::live()->where('a.defect_idx', $d->defect_idx)->when($exceptAction, fn ($q) => $q->where('a.action_idx', '!=', $exceptAction))->sum('a.qty');
        return max(0, round((float) $d->qty - $done, 6));
    }

    // 폐기
    public function scrap(int $defectIdx, float $qty, ?string $remark): void {
        DB::transaction(function () use ($defectIdx, $qty, $remark) {
            $d = $this->defect($defectIdx, true);
            $left = $this->remaining($d);
            if ($qty > $left + self::EPS) {
                throw ValidationException::withMessages(['qty' => ['남은 처리 수량( ' . $this->num($left) . ' )보다 많습니다.']]);
            }
            NonconformAction::create(['defect_idx' => $d->defect_idx, 'action' => 'SCRAP', 'qty' => $this->str($qty), 'remark' => $remark]);
        });
    }

    // 처리 취소 — 폐기 · 기존 처리만 ( 재생산은 그 계획 · 지시를 취소하면 저절로 돌아온다 )
    public function cancel(int $actionIdx): void {
        $a = NonconformAction::find($actionIdx);
        if (!$a || $a->is_canceled === 'Y') {
            throw ValidationException::withMessages(['action' => ['이미 취소된 처리입니다. 새로고침하세요.']]);
        }
        if (!in_array($a->action, ['SCRAP', 'CLOSED'], true)) {
            throw ValidationException::withMessages(['action' => ['만든 작업지시나 생산계획을 취소하면 처리 대기로 돌아옵니다.']]);
        }
        $a->fill(['is_canceled' => 'Y', 'canceled_by' => Auth::id(), 'canceled_at' => now()])->save();
    }

    // 재생산을 이을 수주 줄 — 출하 불량 = 그 출하 줄의 수주 / 공정 불량 = 그 작업지시가 담은 수주 ( 확정 · 진행 중 · 같은 품목만 )
    public function orderLines(Defect $d) {
        $ids = $d->shipment_line_idx
            ? DB::table('shipment_line')->where('shipment_line_idx', $d->shipment_line_idx)->whereNotNull('sales_order_line_idx')->pluck('sales_order_line_idx')
            : DB::table('work_order_op as o')->join('work_order_source as s', 's.work_order_idx', '=', 'o.work_order_idx')
                ->where('o.work_order_op_idx', $d->work_order_op_idx ?? 0)->pluck('s.sales_order_line_idx');
        return SalesOrderLine::with(['order.partner:partner_idx,partner_name'])->whereIn('sales_order_line_idx', $ids)
            ->where('item_idx', $d->item_idx)->where('line_status', 'OPEN')->whereHas('order', fn ($q) => $q->where('status', 'CONFIRMED'))
            ->orderBy('due_date')->get();
    }

    // ---- 재생산 계획 · 작업지시 ( WorkOrderService · ProductionPlanService 가 부른다 ) ----

    /**
     * 저장하려는 계획 · 지시가 재생산인가
     *   새로 만들 때 화면이 보낸 rework { defect_idx, action } / 고칠 때 저장된 rework_action_idx / 재생산 계획에서 만든 지시는 계획의 것을 물려받는다( direct = false )
     * @return array{type:string, defect:Defect, action:?NonconformAction, direct:bool}|null
     */
    public function context(array $data, WorkOrder|ProductionPlan|null $doc): ?array {
        $actionIdx = null;
        if ($doc?->exists) {
            $actionIdx = $doc->rework_action_idx;
        } elseif (!empty($data['rework']['defect_idx'])) {
            if (!app(MenuPermissionService::class)->canPageForMe(self::PAGE, 'can_write')) {
                throw ValidationException::withMessages(['rework' => ['부적합품 처리 권한이 없습니다.']]);
            }
            return ['type' => $data['rework']['action'], 'defect' => $this->defect((int) $data['rework']['defect_idx']), 'action' => null, 'direct' => true];
        } elseif (!empty($data['production_plan_idx']) && !$doc instanceof ProductionPlan) {
            $actionIdx = ProductionPlan::whereKey($data['production_plan_idx'])->value('rework_action_idx');
        }
        $action = $actionIdx ? NonconformAction::find($actionIdx) : null;
        $defect = $action ? Defect::find($action->defect_idx) : null;
        if (!$action || !$defect) {
            return null;
        }
        $key = $doc instanceof ProductionPlan ? 'production_plan_idx' : 'work_order_idx';
        return ['type' => $action->action, 'defect' => $defect, 'action' => $action,
            'direct' => $doc?->exists && (int) $action->{$key} === (int) $doc->{$key}];
    }

    /** 품목 · 수주 줄 · 수량 검사 — 오류 [ 칸 => 문구 ] */
    public function check(array $ctx, ?int $itemIdx, float $qty, array $sources, WorkOrder|ProductionPlan|null $doc, string $qtyKey): array {
        $d = $ctx['defect'];
        if ((int) $itemIdx !== (int) $d->item_idx) {
            return [$qtyKey => ['부적합품 처리로 만드는 건은 불량 품목을 바꿀 수 없습니다.']];
        }
        $ids = array_values(array_filter(array_map(fn ($s) => (int) ($s['sales_order_line_idx'] ?? 0), $sources)));
        $ok  = $this->orderLines($d)->pluck('sales_order_line_idx')->map(fn ($v) => (int) $v)->all();
        if ($doc?->exists) {
            $ok = array_merge($ok, $doc->sources()->pluck('sales_order_line_idx')->map(fn ($v) => (int) $v)->all());
        } elseif (!$ctx['direct'] && !empty($ctx['action']->production_plan_idx)) {
            $ok = array_merge($ok, DB::table('production_plan_source')->where('production_plan_idx', $ctx['action']->production_plan_idx)->pluck('sales_order_line_idx')->map(fn ($v) => (int) $v)->all());
        }
        if (count($ids) > 1 || array_diff($ids, $ok)) {
            return [$qtyKey => ['부적합품 처리로 만드는 건에는 그 불량이 나온 수주 품목 하나만 담을 수 있습니다.']];
        }
        return $ctx['direct'] ? $this->checkQty($ctx, $qty, $qtyKey) : [];
    }

    private function checkQty(array $ctx, float $qty, string $qtyKey): array {
        $left = $this->remaining($ctx['defect'], $ctx['action']?->action_idx);
        return $qty > $left + self::EPS ? [$qtyKey => ['불량의 남은 처리 수량( ' . $this->num($left) . ' )보다 많습니다.']] : [];
    }

    // 저장한 계획 · 지시에 처리 기록을 잇는다 ( 같은 트랜잭션 — 불량을 잠그고 수량을 다시 본다 )
    public function attach(array $ctx, WorkOrder|ProductionPlan $doc, float $qty, string $qtyKey): void {
        if ($ctx['direct']) {
            $ctx['defect'] = $ctx['action'] ? Defect::whereKey($ctx['defect']->defect_idx)->lockForUpdate()->first() : $this->defect($ctx['defect']->defect_idx, true);
            if ($err = $this->checkQty($ctx, $qty, $qtyKey)) {
                throw ValidationException::withMessages($err);
            }
            $key = $doc instanceof ProductionPlan ? 'production_plan_idx' : 'work_order_idx';
            if ($ctx['action']) {
                $ctx['action']->update(['qty' => $this->str($qty)]);
            } else {
                $ctx['action'] = NonconformAction::create(['defect_idx' => $ctx['defect']->defect_idx, 'action' => $ctx['type'], 'qty' => $this->str($qty), $key => $doc->getKey()]);
            }
        }
        if ((int) $doc->rework_action_idx !== (int) $ctx['action']->action_idx) {
            $doc->rework_action_idx = $ctx['action']->action_idx;
            $doc->save();
        }
    }

    // 계획 · 지시의 재생산 구분 [ 처리 IDX => REMAKE ]
    public static function types(iterable $actionIdxs): array {
        $ids = collect($actionIdxs)->filter()->unique()->all();
        return $ids ? DB::table('nonconform_action')->whereIn('action_idx', $ids)->pluck('action', 'action_idx')->all() : [];
    }

    // 불량( 검사 · 실적 )을 취소하기 전 — 재생산이 살아 있으면 막는다
    public function assertCancelable(array $defectIdxs): void {
        if (!$defectIdxs) return;
        $nos = self::live()->whereIn('a.defect_idx', $defectIdxs)->where('a.action', 'REMAKE')
            ->leftJoin('work_order as w', 'w.work_order_idx', '=', 'a.work_order_idx')
            ->leftJoin('production_plan as p', 'p.production_plan_idx', '=', 'a.production_plan_idx')
            ->selectRaw('COALESCE(w.wo_no, p.plan_no) AS no')->pluck('no')->filter()->unique();
        if ($nos->isNotEmpty()) {
            throw ValidationException::withMessages(['status' => ["이 불량으로 재생산( {$nos->implode(', ')} )을 만들어 취소할 수 없습니다. 그 작업지시 · 생산계획을 먼저 취소하세요."]]);
        }
    }
}
