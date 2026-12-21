<?php

namespace MesCore\Production\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Config\Models\Bom;
use MesCore\Config\Models\Item;
use MesCore\Config\Models\Process;
use MesCore\Config\Models\ProcessEquipment;
use MesCore\Config\Models\RoutingChangeLog;
use MesCore\Config\Models\RoutingLine;
use MesCore\Config\Services\RoutingService;
use MesCore\Config\Services\BomService;
use MesCore\Order\Models\SalesOrderLine;
use MesCore\Production\Models\ProductionPlan;
use MesCore\Production\Models\WorkOrder;
use MesCore\Production\Models\WorkOrderMaterial;
use MesCore\Production\Models\WorkOrderOp;
use MesCore\Production\Models\WorkOrderSheet;
use MesCore\Production\Models\WorkOrderSource;
use MesCore\Stock\Services\LotService;

/**
 * 작업지시 품목 줄 저장 · LOT · 사본 · 취소 — docs/screens/50-생산.md
 *   지시서( 머리 ) 단위 저장 · 채번 · 상태는 WorkOrderSheetService 가 부르고, 이 서비스는 줄 하나를 다룬다
 *   줄 번호 = 지시서 번호 + 순번 ( WO-YYMMDD-NNN-01 )
 *
 *   공정 : 화면이 보낸 순서 그대로 사본을 만든다. 라우팅에서 온 공정은 표준시간 · 선행 승인 조건을 라우팅 줄에서 다시 읽는다( 화면 값을 믿지 않음 )
 *   자재 : 대기 상태에서 저장할 때마다 사용 중 BOM 에서 다시 복사 ( 투입 지점은 같은 라우팅 줄을 가진 지시 공정으로 )
 *          출고된 자재가 있으면 다시 복사하지 않고 투입 지점 · 단순 소요만 맞춘다 ( 출고 줄이 자재 줄을 가리킨다 ) · 품목 변경 · 취소도 막는다
 *   LOT  : 새 지시 · 품목이나 LOT 규칙이 바뀐 대기 지시에 새로 발급 ( 앞 번호는 미사용으로 남긴다 — 결정 §9-7 )
 *   수주 : 연결 표로 분할 · 병합. 남은 지시 수량 초과는 경고만 ( 초과 생산 ). 연결은 바뀐 것만 고친다 ( 병합 이력 유지 )
 *   진행 중 : 날짜 · 공정 기한 · 작업자 · 비고만 ( 수량 · 공정 구성은 잠금 )
 *   라우팅 3단계 ( docs/라우팅-3단계-설계.md ) : 수주에서 온 지시는 수주 라우팅( ③ ) 공정 — 공정 순서가 다른 수주 줄은 한 지시에 못 담는다
 *     공정 변경 이력( scope WORK_ORDER ) : 처음 = CREATE + 불러온 라우팅과 다른 점 / 수정 = 바뀐 줄 · 공정 구성 + 표준시간 · 검사만
 *     투입 지점 : BOM 줄은 품목 라우팅( ② ) 줄을 가리킨다 → 지시 공정의 라우팅 줄 또는 그 원본 줄로 맞춘다
 *   자재 ( docs/대체자재-수주자재-설계.md ) : 수주에서 온 지시 = 첫 수주 줄의 수주 자재 / 재고 · 수동 = 품목 활성 BOM
 *     대체 자재도 행으로 복사 ( substitute_of_idx = 주 자재 행 · 투입 공정은 주 자재와 같다 )
 *     자재 구성이 다른 수주 줄은 한 지시에 못 담는다 ( 공정 순서와 같은 규칙 )
 */
class WorkOrderService {
    use \MesCore\Support\FormatsQty;   // str() · num() ( 코드 검사 C-1 )

    // 화면( toForm )이 쓰는 관계
    public const FORM_RELATIONS = ['item', 'lot', 'ops.process', 'materials.childItem', 'materials.substitutes.childItem', 'sources.salesOrderLine.order', 'sources.creator', 'parent.item'];

    public function __construct(private LotService $lots, private RoutingService $routings, private BomService $boms) {}

    /**
     * 품목 줄 하나 저장. 새 줄은 $sheet( 저장된 지시서 )에 순번을 매겨 붙인다
     * @return array{0: WorkOrder, 1: string[]}
     */
    public function save(array $data, ?WorkOrder $wo, ?WorkOrderSheet $sheet = null): array {
        if ($wo && in_array($wo->status, ['DONE', 'CANCELED'], true)) {
            throw ValidationException::withMessages(['status' => [WorkOrder::STATUSES[$wo->status] . ' 상태의 작업지시는 고칠 수 없습니다.']]);
        }
        if ($wo && $wo->status === 'RUN') {
            return $this->saveRunning($wo, $data);
        }

        $wo       = $wo ?? new WorkOrder();
        $errors   = [];
        $warnings = [];

        // 부적합품 처리로 만드는 지시 ( 12-09 · 새로 생산 ) — 수주 지시 수량에 세지 않는다
        $nc     = app(\MesCore\Quality\Services\NonconformService::class);
        $rework = $nc->context($data, $wo);

        // 품목 : 제품 대분류 · 사용 중 ( 수정할 때 원래 품목이면 통과 )
        $item = Item::find($data['item_idx']);
        $sameItem = $wo->exists && (int) $wo->item_idx === (int) $data['item_idx'];
        //   현물품( REPAIR · 12-09 )은 지시 품목이 아니라 현물수정 지시의 자재
        if (!$item || (!$sameItem && ($item->item_type !== 'PRODUCT' || $item->item_kind === Item::KIND_REPAIR || $item->is_use !== 'Y'))) {
            $errors['item_idx'] = ['작업지시할 수 있는 품목이 아닙니다. ( 제품 대분류의 사용 중 품목 )'];   // E_WO_ITEM_NOT_PRODUCT
        }

        // 출고된 자재가 있으면 품목을 바꿀 수 없다 ( 다른 제품의 자재가 지시에 남는다 )
        $issued = $wo->exists && $this->hasIssue($wo->work_order_idx);
        if ($issued && (int) $wo->item_idx !== (int) $data['item_idx']) {
            $errors['item_idx'] = ['출고된 자재가 있어 품목을 바꿀 수 없습니다. 자재출고에서 출고를 먼저 취소하세요.'];
        }

        // LOT 규칙 : 생산 기준 사용 중 ( LOT 를 쓸 때 )
        $rule = null;
        if ($this->lots->enabled()) {
            $rules = $this->lots->productionRules();
            $rule  = !empty($data['lot_rule_idx']) ? $rules->firstWhere('lot_rule_idx', (int) $data['lot_rule_idx']) : $rules->first();
            if (!$rule && !($wo->exists && $wo->lot_rule_idx && (int) $wo->lot_rule_idx === (int) ($data['lot_rule_idx'] ?? 0))) {
                $errors['lot_rule_idx'] = [$rules->isEmpty() ? 'LOT규칙관리에서 생산 기준( 생산일 · 종료일 ) LOT 규칙을 등록하세요.' : '사용 중인 생산 기준 LOT 규칙을 고르세요.'];
            }
        }

        // 공정
        $ops          = array_values($data['ops']);
        $processes    = Process::whereIn('process_idx', array_column($ops, 'process_idx'))->get()->keyBy('process_idx');
        $routingLines = RoutingLine::whereIn('routing_line_idx', array_filter(array_column($ops, 'routing_line_idx')))->get()->keyBy('routing_line_idx');
        $errors      += $this->checkOps($ops);

        // 수주 연결
        $sources = array_values($data['sources'] ?? []);
        $soLines = SalesOrderLine::with('order')->whereIn('sales_order_line_idx', array_column($sources, 'sales_order_line_idx'))->get()->keyBy('sales_order_line_idx');
        $sumSrc  = 0;
        foreach ($sources as $i => $s) {
            $line = $soLines->get($s['sales_order_line_idx']);
            if (!$line || !$line->order) {
                $errors["sources.{$i}.qty"] = ['수주 품목을 찾을 수 없습니다.'];
                continue;
            }
            if ((int) $line->item_idx !== (int) $data['item_idx']) {
                $errors["sources.{$i}.qty"] = ["{$line->order->order_no} 의 품목이 지시 품목과 다릅니다."];
                continue;
            }
            if ($line->order->status !== 'CONFIRMED' || $line->line_status === 'CANCELED') {
                $errors["sources.{$i}.qty"] = ["{$line->order->order_no} 는 확정 수주가 아닙니다."];
                continue;
            }
            $remain = $this->remainingQty($line, $wo->work_order_idx);
            if (!$rework && (float) $s['qty'] > $remain) {
                $warnings[] = "{$line->order->order_no} #{$line->line_no} : 남은 지시 수량( " . $this->num(max(0, $remain)) . ' )보다 많이 담았습니다. ( 초과 생산 )';   // E_WO_SOURCE_OVER — 경고
            }
            $sumSrc += (float) $s['qty'];
        }
        // 공정 순서가 다른 수주 줄은 한 지시에 담지 않는다 ( 수주마다 공정이 다를 수 있다 — 첫 줄 기준 )
        if (count($sources) > 1) {
            $keys  = $this->routings->orderLineProcessKeys(array_column($sources, 'sales_order_line_idx'));
            $first = $keys[$sources[0]['sales_order_line_idx']] ?? '';
            foreach ($sources as $i => $s) {
                if ($i > 0 && ($keys[$s['sales_order_line_idx']] ?? '') !== $first && $line = $soLines->get($s['sales_order_line_idx'])) {
                    $errors["sources.{$i}.qty"] = ["{$line->order->order_no} #{$line->line_no} 는 첫 수주 품목과 공정이 달라 같이 담을 수 없습니다. 따로 지시하세요."];   // E_WO_SOURCE_ROUTING
                }
            }
        }
        // 자재 구성이 다른 수주 줄도 한 지시에 담지 않는다 ( 수주마다 자재가 다를 수 있다 — 첫 줄 기준 )
        if (count($sources) > 1) {
            $mkeys = $this->boms->orderLineMaterialKeys(array_column($sources, 'sales_order_line_idx'));
            $first = $mkeys[$sources[0]['sales_order_line_idx']] ?? '';
            foreach ($sources as $i => $s) {
                if ($i > 0 && !isset($errors["sources.{$i}.qty"]) && ($mkeys[$s['sales_order_line_idx']] ?? '') !== $first && $line = $soLines->get($s['sales_order_line_idx'])) {
                    $errors["sources.{$i}.qty"] = ["{$line->order->order_no} #{$line->line_no} 는 첫 수주 품목과 자재가 달라 같이 담을 수 없습니다. 따로 지시하세요."];   // E_WO_SOURCE_BOM
                }
            }
        }
        if ($sources && abs($sumSrc - (float) $data['target_qty']) > 0.000001) {
            $warnings[] = '수주 연결 수량 합( ' . $this->num($sumSrc) . ' )이 지시 수량과 다릅니다.';   // W_WO_SOURCE_SUM
        }
        $source = $sources ? 'ORDER' : (($data['source'] ?? 'MANUAL') === 'STOCK' ? 'STOCK' : 'MANUAL');

        // 출처 생산계획 ( 계획에서 만든 지시 ) : 품목이 같고 · 수주 연결은 그 계획에 담긴 수주 줄 안에서 · 취소된 계획은 안 됨 ( 이미 연결된 지시는 그대로 )
        $planIdx = !empty($data['production_plan_idx']) ? (int) $data['production_plan_idx'] : null;
        if ($planIdx && $planIdx !== (int) $wo->production_plan_idx) {
            $plan = ProductionPlan::find($planIdx);
            if (!$plan || $plan->status === 'CANCELED') {
                $errors['production_plan_idx'] = ['생산계획을 찾을 수 없거나 취소된 계획입니다.'];
            } elseif ((int) $plan->item_idx !== (int) $data['item_idx']) {
                $errors['production_plan_idx'] = ["{$plan->plan_no} 의 품목이 지시 품목과 다릅니다."];
            } else {
                $planLines = $plan->sources()->pluck('sales_order_line_idx')->map(fn ($v) => (int) $v)->all();
                if (!$planLines && $sources) {   // 수주 없이 품목으로 잡은 계획 ( 12-08 )
                    $errors['production_plan_idx'] = ["{$plan->plan_no} 는 수주 없이 잡은 계획이라 수주 품목을 담을 수 없습니다."];
                } elseif ($planLines && (!$sources || array_diff(array_map(fn ($s) => (int) $s['sales_order_line_idx'], $sources), $planLines))) {
                    $errors['production_plan_idx'] = ["{$plan->plan_no} 에서 만든 지시는 그 계획에 담긴 수주 품목만 담습니다."];
                }
            }
        }
        if ($planIdx && !isset($errors['production_plan_idx']) && ($plan ??= ProductionPlan::find($planIdx))) {
            $left = (float) $plan->qty - $plan->directedQty($wo->work_order_idx);
            if ((float) $data['target_qty'] > $left + 1e-9) {
                $warnings[] = "{$plan->plan_no} : 계획의 남은 수량( " . $this->num(max(0, $left)) . ' )보다 많이 지시합니다.';   // W_WO_OVER_PLAN
            }
        }
        if ($rework) {
            $errors += $nc->check($rework, (int) $data['item_idx'], (float) $data['target_qty'], $sources, $wo, 'target_qty');
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        // 경고
        // 자재 원본 : 수주에서 온 지시 = 첫 수주 줄의 수주 자재 ( 없으면 품목 BOM ) / 재고 · 수동 = 품목 활성 BOM
        //   현물수정 수주( 12-09 재설계 4단계 )의 수주 자재 = 현물품 1:1 ( RepairOrderService ) — 자재출고로 현물 출고
        $bom = ($sources ? $this->boms->orderLineBom((int) $sources[0]['sales_order_line_idx']) : null)
            ?? Bom::itemBoms()->where('item_idx', $item->item_idx)->where('is_active', 'Y')->first();
        $fromRepair = $sources && SalesOrderLine::with('order:sales_order_idx,order_type')->find((int) $sources[0]['sales_order_line_idx'])?->order?->isRepair();
        // 부적합품 재작업 ( 12-21 ) : 불량품을 불량 공정부터 다시 — 자재를 복사하지 않는다 ( 필요하면 자재출고의 BOM 외 자재 )
        $isRework = ($rework['type'] ?? null) === 'REWORK';
        if ($isRework) $bom = null;
        $bom?->load('lines.substitutes');
        if ($issued) {
            if ($bom?->bom_idx !== $wo->bom_idx) {
                $warnings[] = '출고된 자재가 있어 바뀐 BOM 을 다시 복사하지 않았습니다.';
            }
            $bom = null;
        } elseif (!$bom && !$isRework) {
            $warnings[] = '사용 중 BOM 이 없습니다. 자재 없는 지시로 저장합니다.';   // W_WO_NO_BOM
        }
        // 원자재출고 공정 없음 : 자재가 있는 지시면 알린다 ( 막지 않음 — 11-11 )
        //   출고는 자재출고 화면에서 따로 · 출고 전에도 첫 공정 진행 · 완료 때 덜 나간 자재 확인이 없다
        $hasMaterials = $issued || ($bom && $bom->lines->isNotEmpty());
        if ($hasMaterials && !$fromRepair && !$processes->contains(fn (Process $p) => $p->isRmOut())) {   // 현물수정은 원자재출고 없이 자재출고로
            $warnings[] = '공정에 원자재출고가 없습니다. 자재는 자재출고 화면에서 따로 출고하세요.';   // W_WO_NO_RM_OUT
        }
        if ($data['due_date'] < $data['start_date']) {
            $warnings[] = '생산 기한이 착수 예정일보다 앞입니다.';   // W_WO_DUE
        } elseif ($data['due_date'] < now()->toDateString()) {
            $warnings[] = '생산 기한이 이미 지났습니다.';
        }

        if (!$wo->exists && !$sheet) {
            throw new \LogicException('새 품목은 지시서가 있어야 합니다.');
        }

        // 이력 비교 기준 : 고치기 전 공정 ( 처음이면 불러온 라우팅 )
        $beforeOps = $wo->exists ? WorkOrderOp::where('work_order_idx', $wo->work_order_idx)->orderBy('seq')->get() : null;

        $saved = DB::transaction(function () use ($wo, $sheet, $data, $item, $rule, $ops, $routingLines, $sources, $source, $bom, $issued, $beforeOps, $nc, $rework) {
            // 고치는 지시는 행을 잠근 뒤 다시 확인 ( 자재출고도 같은 행을 잠근다 — 위 검사와 저장 사이에 출고 · 상태 변경이 끼면 막는다 )
            //   끼었는데 그대로 저장하면 자재 줄을 다시 만들면서 출고 기록이 지워진 줄을 가리켰다
            if ($wo->exists) {
                $locked = WorkOrder::whereKey($wo->work_order_idx)->lockForUpdate()->first();
                if (!$locked || $locked->status !== $wo->status || $this->hasIssue($wo->work_order_idx) !== $issued) {
                    throw ValidationException::withMessages(['status' => ['그 사이 다른 사람이 이 작업지시를 바꿨거나 자재를 출고했습니다. 다시 열어 저장하세요.']]);
                }
            }
            $isNew    = !$wo->exists;
            // 실적 기본 수량 ( 12-08 ) : 보낸 값 — 없으면 새 지시는 시스템 설정 · 고치는 지시는 그대로
            $wo->run_qty_mode = ($data['run_qty_mode'] ?? null)
                ?: ($isNew ? app(\MesCore\Basic\Services\PolicyService::class)->get('production.run_qty_default') : $wo->run_qty_mode);
            $newLot   = $isNew || (int) $wo->item_idx !== (int) $item->item_idx || ($rule && (int) $wo->lot_rule_idx !== (int) $rule->lot_rule_idx);

            $wo->fill([
                'source'      => $source,
                'item_idx'    => $item->item_idx,
                'routing_idx' => $data['routing_idx'] ?? null,
                'bom_idx'     => $issued ? $wo->bom_idx : $bom?->bom_idx,
                'target_qty'  => (string) $data['target_qty'],
                'scan_qty'    => (string) ($data['scan_qty'] ?? ($wo->exists ? $wo->scan_qty : 1)),
                'start_date'  => $data['start_date'],
                'due_date'    => $data['due_date'],
                'remark'      => $data['remark'] ?? null,
            ]);
            // 출처 생산계획 : 보낸 값 ( 없으면 그대로 — 수주에서 바로 만든 지시는 비어 있음 )
            if (array_key_exists('production_plan_idx', $data)) {
                $wo->production_plan_idx = $data['production_plan_idx'] ?: null;
            }
            if ($isNew) {
                $lineNo = (int) WorkOrder::where('sheet_idx', $sheet->sheet_idx)->lockForUpdate()->max('line_no') + 1;
                $wo->sheet_idx = $sheet->sheet_idx;
                $wo->line_no   = $lineNo;
                $wo->wo_no     = $sheet->sheet_no . '-' . str_pad((string) $lineNo, 2, '0', STR_PAD_LEFT);
            }
            // LOT 방식 : 새 지시를 만들 때 한 번 정한다 ( 공정 LOT 추적 + LOT 사용이면 RUN — 이미 만든 지시는 그대로 · 실적LOT-설계 §9-5 )
            if ($isNew) {
                $wo->lot_mode = ($this->lots->enabled() && app(\MesCore\Basic\Services\PolicyService::class)->get('production.op_lot_tracking'))
                    ? WorkOrder::LOT_MODE_RUN : WorkOrder::LOT_MODE_WO;
            }
            if ($newLot && $rule) {
                if ($wo->isRunLot()) {
                    // RUN : 지시 LOT 는 발급하지 않는다 — 실적마다 ( 제품 LOT 는 이 규칙으로 · §9-1 · §9-2 )
                    $wo->lot_idx = null;
                } else {
                    $date = $rule->rule_type === 'PRODUCE_END' ? $data['due_date'] : $data['start_date'];
                    $lot  = $this->lots->issueProductionLot($item, $rule, $date);
                    $wo->lot_idx = $lot?->lot_idx;
                }
                $wo->lot_rule_idx = $rule->lot_rule_idx;
            }
            $wo->save();

            $opMap = $this->syncOps($wo, $ops, $routingLines);
            $issued ? $this->remapMaterials($wo, $opMap) : $this->copyMaterials($wo, $bom, $opMap);
            $this->syncSources($wo, $sources);
            $this->logOps($wo, $beforeOps, $data['routing_idx'] ?? null);
            if ($rework) {
                $nc->attach($rework, $wo, (float) $data['target_qty'], 'target_qty');
            }

            return $wo;
        });

        return [$saved->fresh(self::FORM_RELATIONS), array_values(array_unique($warnings))];
    }

    // 대기 지시만 취소 — LOT 는 남는다( 미사용 ). 진행 중이면 3단계의 미달 종료로
    public function cancel(WorkOrder $wo): void {
        // 지시 행을 잠근 뒤 다시 읽어 판단 ( 자재출고도 같은 행을 잠근다 — 취소하는 순간 출고가 끼어들어 보유 자재가 남은 채 취소되지 않게 )
        DB::transaction(function () use ($wo) {
            $locked = WorkOrder::whereKey($wo->work_order_idx)->lockForUpdate()->first();
            if (!$locked || $locked->status !== 'WAIT') {
                $label = $locked ? WorkOrder::STATUSES[$locked->status] : '없는';
                throw ValidationException::withMessages(['status' => ["{$wo->wo_no} 는 {$label} 상태라 취소할 수 없습니다. ( 대기만 )"]]);
            }
            // 아직 지시가 들고 있는 자재( 출고 − 반납 > 0 )가 있을 때만 막는다 — 11-12 : 전에는 다 반납해도 출고한 적이 있으면 막았다
            if ($this->holdsMaterial($locked->work_order_idx)) {
                throw ValidationException::withMessages(['status' => ["{$wo->wo_no} 는 출고된 자재가 남아 있습니다. 자재출고에서 반납하거나 출고를 취소한 뒤 취소하세요."]]);
            }
            $locked->status = 'CANCELED';
            $locked->save();
            $wo->setRawAttributes($locked->getAttributes(), true);
        });
    }

    // 수주 줄의 남은 지시 수량 = 줄 수량 − 그 줄을 담은 지시들( 취소 제외 · 지금 고치는 지시 · 부적합품 재생산 제외 )의 담은 수량
    public function remainingQty(SalesOrderLine $line, ?int $exceptWo = null): float {
        $directed = (float) WorkOrderSource::where('sales_order_line_idx', $line->sales_order_line_idx)
            ->when($exceptWo, fn ($q) => $q->where('work_order_idx', '!=', $exceptWo))
            ->whereHas('workOrder', fn ($q) => $q->where('status', '!=', 'CANCELED')->whereNull('rework_action_idx'))
            ->sum('qty');
        return (float) $line->qty - $directed;
    }

    // ---- 내부 ----

    /**
     * 진행 중 : 날짜 · 비고 · 실적 기본 수량( 12-08 ) · 공정 ( 품목 · 수량은 잠금 — E_WO_LOCKED )
     *   공정 ( 12-09 ) : 손댄 공정까지( lockedOpIdxs )는 빼거나 순서를 바꿀 수 없고 기간 · 작업자만 / 그 뒤 공정은 더하기 · 빼기 · 순서 · 설비 모두
     *   마지막 공정이 바뀌면 ( 뒤 공정을 빼서 시작된 공정에서 마무리 ) — OpResultService::afterOpsEdit 가 입고 · LOT · 완료를 맞춘다
     * @return array{0: WorkOrder, 1: string[]}
     */
    private function saveRunning(WorkOrder $wo, array $data): array {
        if ((float) $data['target_qty'] != (float) $wo->target_qty || (int) $data['item_idx'] !== (int) $wo->item_idx) {
            throw ValidationException::withMessages(['target_qty' => ['진행 중인 작업지시는 품목 · 수량을 바꿀 수 없습니다.']]);
        }
        $warnings = DB::transaction(function () use ($wo, $data) {
            // 공정실적과 같은 행을 잠근 뒤 다시 읽어 판단 ( 그 사이 실적이 끼면 잠긴 공정이 달라진다 )
            $locked = WorkOrder::whereKey($wo->work_order_idx)->lockForUpdate()->first();
            if (!$locked || $locked->status !== 'RUN') {
                throw ValidationException::withMessages(['status' => ['그 사이 다른 사람이 이 작업지시를 바꿨습니다. 다시 열어 저장하세요.']]);
            }
            $before  = WorkOrderOp::with('process')->where('work_order_idx', $wo->work_order_idx)->orderBy('seq')->lockForUpdate()->get();
            $lockIds = self::lockedOpIdxs($before);
            $rows    = array_values($data['ops']);

            // 잠긴 공정 : 앞에서부터 그대로 ( 빼기 · 순서 바꾸기 · 사이에 끼우기 X )
            foreach ($lockIds as $i => $id) {
                if ((int) ($rows[$i]['work_order_op_idx'] ?? 0) !== $id) {
                    $op = $before->firstWhere('work_order_op_idx', $id);
                    throw ValidationException::withMessages(['ops' => [
                        "시작된 공정( " . \MesCore\Support\OpSeq::name($op->seq, $op->isRmOut(), $op->process?->process_name) . " )까지는 빼거나 순서를 바꾸거나 사이에 공정을 넣을 수 없습니다. 그 뒤 공정만 고치세요.",
                    ]]);
                }
            }
            foreach (array_slice($rows, count($lockIds), null, true) as $i => $row) {
                if (in_array((int) ($row['work_order_op_idx'] ?? 0), $lockIds, true)) {
                    throw ValidationException::withMessages(["ops.{$i}.process_idx" => ['시작된 공정이 두 번 있습니다. 다시 열어 저장하세요.']]);
                }
            }
            if ($errors = $this->checkOps($rows, count($lockIds))) {
                throw ValidationException::withMessages($errors);
            }

            $wo->fill(['start_date' => $data['start_date'], 'due_date' => $data['due_date'], 'remark' => $data['remark'] ?? null, 'run_qty_mode' => ($data['run_qty_mode'] ?? null) ?: $wo->run_qty_mode])->save();

            $routingLines = RoutingLine::whereIn('routing_line_idx', array_filter(array_column($rows, 'routing_line_idx')))->get()->keyBy('routing_line_idx');
            $opsBefore    = $this->materialOps($wo);
            $opMap        = $this->syncOps($wo, $rows, $routingLines, $lockIds);
            $this->remapMaterials($wo, $opMap);   // 진행 중 : 자재 줄은 그대로 ( 출고 · 사용 기록 ) — 투입 지점만
            $warnings = $this->consumeMoved($wo, $opsBefore);
            $this->logOps($wo, $before, $wo->routing_idx);

            return array_merge($warnings, app(OpResultService::class)->afterOpsEdit($wo, $before, ($data['finish_warehouse_idx'] ?? null) ?: null));
        });
        return [$wo->fresh(self::FORM_RELATIONS), $warnings];
    }

    // 자재 줄 → 투입 공정 ( 비어 있으면 첫 수량 공정 — MaterialIssueService::consumeForOp 와 같은 규칙 )
    private function materialOps(WorkOrder $wo): array {
        $ops   = WorkOrderOp::with('process')->where('work_order_idx', $wo->work_order_idx)->orderBy('seq')->get();
        $first = $ops->first(fn (WorkOrderOp $o) => $o->isQtyOp())?->work_order_op_idx;
        return WorkOrderMaterial::where('work_order_idx', $wo->work_order_idx)->where('is_extra', 'N')->get()
            ->mapWithKeys(fn (WorkOrderMaterial $m) => [$m->work_order_material_idx => (int) ($m->work_order_op_idx ?: $first)])->all();
    }

    // 투입 공정이 「이미 시작된 공정」으로 옮겨진 자재 : 보유분을 바로 사용처리 ( 시작할 때 했어야 할 일 — 지운 공정의 자재가 첫 수량 공정으로 가는 경우 )
    private function consumeMoved(WorkOrder $wo, array $before): array {
        $after    = $this->materialOps($wo);
        $targets  = array_unique(array_filter(array_map(fn ($k) => ($before[$k] ?? null) !== $after[$k] ? $after[$k] : null, array_keys($after))));
        $warnings = [];
        foreach (WorkOrderOp::whereIn('work_order_op_idx', $targets ?: [0])->where('status', '!=', 'WAIT')->get() as $op) {
            $warnings = array_merge($warnings, app(MaterialIssueService::class)->consumeForOp($wo, $op));
        }
        return $warnings;
    }

    // ---- 공정 「설비 - 작업자」 묶음 ( 11-25 · MES_1125 #5 ) ----
    //   요청 줄 : crews = [{ equipment_idx | null, worker_idxs: [] }] — 설비마다 그 설비의 작업자들 ( 설비 없는 공정은 설비 null 묶음 하나 )
    //   crews 가 없으면 예전 모양( equipment_idxs / worker_idxs · equipment_idx / worker_idx )을 묶음으로 바꾼다 ( 작업자는 첫 설비에 )
    //   대표 = 첫 묶음의 설비 · 첫 작업자 ( work_order_op.equipment_idx / worker_idx )
    public static function opCrews(array $row): array {
        $ints = fn ($l) => array_values(array_unique(array_filter(array_map('intval', (array) $l))));
        if (isset($row['crews']) && is_array($row['crews'])) {
            $crews = array_map(fn ($c) => ['equipment_idx' => ((int) ($c['equipment_idx'] ?? 0)) ?: null, 'worker_idxs' => $ints($c['worker_idxs'] ?? [])], $row['crews']);
        } else {
            $eqs = $ints($row['equipment_idxs'] ?? (!empty($row['equipment_idx']) ? [$row['equipment_idx']] : []));
            $wks = $ints($row['worker_idxs'] ?? (!empty($row['worker_idx']) ? [$row['worker_idx']] : []));
            $crews = $eqs ? array_map(fn ($e, $k) => ['equipment_idx' => $e, 'worker_idxs' => $k === 0 ? $wks : []], $eqs, array_keys($eqs))
                          : [['equipment_idx' => null, 'worker_idxs' => $wks]];
        }
        // 빈 묶음 빼기 · 설비 없는 묶음은 하나로 모은다
        $out = [];
        $none = [];
        foreach ($crews as $c) {
            if ($c['equipment_idx']) {
                $out[] = $c;
            } else {
                $none = array_values(array_unique(array_merge($none, $c['worker_idxs'])));
            }
        }
        if ($none) {
            $out[] = ['equipment_idx' => null, 'worker_idxs' => $none];
        }
        return $out;
    }

    public static function opEquipments(array $row): array {
        return array_values(array_filter(array_column(self::opCrews($row), 'equipment_idx')));
    }

    public static function opWorkers(array $row): array {
        return array_values(array_unique(array_merge([], ...array_column(self::opCrews($row), 'worker_idxs') ?: [[]])));
    }

    /**
     * 묶음 맞추기 — $workersOnly( 진행 중 ) : 설비 줄은 그대로 두고 그 설비의 작업자만 ( 없는 설비의 묶음은 무시 )
     */
    private function syncCrews(int $opIdx, array $crews, bool $workersOnly = false): void {
        $W = DB::table('work_order_op_worker');
        $E = DB::table('work_order_op_equipment');
        if ($workersOnly) {
            $rows = $E->where('work_order_op_idx', $opIdx)->pluck('op_equipment_idx', 'equipment_idx');
            DB::table('work_order_op_worker')->where('work_order_op_idx', $opIdx)->delete();
            foreach ($crews as $c) {
                $eqRow = $c['equipment_idx'] ? ($rows[$c['equipment_idx']] ?? false) : null;
                if ($eqRow === false) continue;
                $this->insertWorkers($opIdx, $eqRow, $c['worker_idxs']);
            }
            return;
        }
        DB::table('work_order_op_worker')->where('work_order_op_idx', $opIdx)->delete();
        DB::table('work_order_op_equipment')->where('work_order_op_idx', $opIdx)->delete();
        $k = 0;
        foreach ($crews as $c) {
            $eqRow = null;
            if ($c['equipment_idx']) {
                $eqRow = DB::table('work_order_op_equipment')->insertGetId(['work_order_op_idx' => $opIdx, 'equipment_idx' => $c['equipment_idx'], 'sort_order' => $k++], 'op_equipment_idx');
            }
            $this->insertWorkers($opIdx, $eqRow, $c['worker_idxs']);
        }
    }

    private function insertWorkers(int $opIdx, ?int $eqRow, array $workers): void {
        if (!$workers) return;
        DB::table('work_order_op_worker')->insert(array_map(fn ($w, $k) => [
            'work_order_op_idx' => $opIdx, 'op_equipment_idx' => $eqRow, 'worker_idx' => $w, 'sort_order' => $k,
        ], $workers, array_keys($workers)));
    }

    /**
     * 공정들의 묶음 ( 화면 · 생산계획표 ) — [ op_idx => [ 'crews' => [{ equipment_idx, worker_idxs }] ] ]
     *   표가 비었으면 대표 칸으로 ( 옮기기 전 데이터 )
     */
    public static function opAssignments(iterable $ops): array {
        $ops = collect($ops);
        $ids = $ops->pluck('work_order_op_idx')->filter()->all();
        $eqs = $ids ? DB::table('work_order_op_equipment')->whereIn('work_order_op_idx', $ids)->orderBy('sort_order')->get()->groupBy('work_order_op_idx') : collect();
        $wks = $ids ? DB::table('work_order_op_worker')->whereIn('work_order_op_idx', $ids)->orderBy('sort_order')->get()->groupBy('work_order_op_idx') : collect();
        $out = [];
        foreach ($ops as $o) {
            $id    = $o->work_order_op_idx;
            $ws    = $wks[$id] ?? collect();
            $crews = ($eqs[$id] ?? collect())->map(fn ($e) => [
                'equipment_idx' => (int) $e->equipment_idx,
                'worker_idxs'   => $ws->where('op_equipment_idx', $e->op_equipment_idx)->pluck('worker_idx')->map(fn ($v) => (int) $v)->values()->all(),
            ])->values()->all();
            $none = $ws->whereNull('op_equipment_idx')->pluck('worker_idx')->map(fn ($v) => (int) $v)->values()->all();
            if ($none) {
                $crews[] = ['equipment_idx' => null, 'worker_idxs' => $none];
            }
            if (!$crews && ($o->equipment_idx || $o->worker_idx)) {
                $crews = [['equipment_idx' => $o->equipment_idx ? (int) $o->equipment_idx : null, 'worker_idxs' => $o->worker_idx ? [(int) $o->worker_idx] : []]];
            }
            $out[$id] = ['crews' => $crews];
        }
        return $out;
    }

    /**
     * @param int[] $locked 진행 중 지시의 잠긴 공정 ( 앞쪽 — 기간 · 작업자만 고치고 순번 · 공정 · 설비는 그대로 · 12-09 )
     * @return array<int,int> routing_line_idx → work_order_op_idx
     */
    private function syncOps(WorkOrder $wo, array $ops, $routingLines, array $locked = []): array {
        $existing = WorkOrderOp::where('work_order_idx', $wo->work_order_idx)->get()->keyBy('work_order_op_idx');
        $procs    = Process::whereIn('process_idx', array_column($ops, 'process_idx'))->get()->keyBy('process_idx');   // 한 번에 ( 전에는 공정마다 )
        $keep     = [];
        $map      = [];
        // 순번 : 원자재출고를 뺀 공정 10 · 20 … / 원자재출고는 그 사이 ( 11-26 · OpSeq )
        $seqs     = \MesCore\Support\OpSeq::assign(array_map(fn ($r) => (bool) $procs->get($r['process_idx'])?->isRmOut(), array_values($ops)));
        // 잠긴 공정은 순번을 그대로 두므로 ( 예전 규칙으로 매긴 지시 ) 뒤 공정이 그보다 커지게 민다
        if ($locked) {
            $lastSeq = (int) $existing->get(end($locked))->seq;
            $shift   = max(0, $lastSeq - $seqs[count($locked) - 1]);
            $seqs    = array_map(fn ($s) => $s + $shift, $seqs);
        }

        foreach (array_values($ops) as $n => $row) {
            $op = (!empty($row['work_order_op_idx']) && $existing->has($row['work_order_op_idx']))
                ? $existing->get($row['work_order_op_idx'])
                : new WorkOrderOp(['work_order_idx' => $wo->work_order_idx]);
            if ($op->exists && in_array((int) $op->work_order_op_idx, $locked, true)) {
                $op->fill(['start_date' => ($row['start_date'] ?? null) ?: null, 'due_date' => ($row['due_date'] ?? null) ?: null, 'worker_idx' => self::opWorkers($row)[0] ?? null])->save();
                $this->syncCrews($op->work_order_op_idx, self::opCrews($row), true);   // 설비 줄은 그대로 · 작업자만
                $keep[] = $op->work_order_op_idx;
                if ($op->routing_line_idx && $rl = RoutingLine::find($op->routing_line_idx)) {
                    $map[$rl->routing_line_idx] = $op->work_order_op_idx;
                    if ($rl->source_routing_line_idx) $map[$rl->source_routing_line_idx] ??= $op->work_order_op_idx;
                }
                continue;
            }
            $rl   = !empty($row['routing_line_idx']) ? $routingLines->get($row['routing_line_idx']) : null;
            $proc = $procs->get($row['process_idx']);
            $ifl  = $this->isIfl($proc);

            $op->fill([
                'seq'                    => $seqs[$n],
                'process_idx'            => $row['process_idx'],
                'routing_line_idx'       => $rl?->routing_line_idx,
                // 대표 = 목록의 첫 값 ( 11-25 — 실적 등록 기본 설비 · 물림 손실 등 기존 읽기용 )
                'equipment_idx'          => self::opEquipments($row)[0] ?? null,
                'worker_idx'             => self::opWorkers($row)[0] ?? null,
                'cycle_time_sec'         => (string) ($rl?->cycle_time_sec ?? 0),
                'start_date'             => ($row['start_date'] ?? null) ?: null,   // 공정 시작 기한 ( 11-27 )
                'due_date'               => ($row['due_date'] ?? null) ?: null,
                'insp_first'             => $ifl && $this->yes($row['insp_first'] ?? 'N') ? 'Y' : 'N',
                'insp_middle'            => $ifl && $this->yes($row['insp_middle'] ?? 'N') ? 'Y' : 'N',
                'insp_last'              => $ifl && $this->yes($row['insp_last'] ?? 'N') ? 'Y' : 'N',
                // 선행 진행은 쓰지 않는다 ( 11-18 — 초중종이 생산을 막지 않는다 )
                'pre_approve_min'        => 0,
                'pre_approved_by_design' => 'N',
                'remark'                 => $row['remark'] ?? null,
            ])->save();

            $this->syncCrews($op->work_order_op_idx, self::opCrews($row));
            $keep[] = $op->work_order_op_idx;
            if ($rl) {
                // BOM 투입 지점은 품목 라우팅( ② ) 줄 — 수주 라우팅( ③ ) 줄이면 그 원본 줄로도 찾게
                $map[$rl->routing_line_idx] = $op->work_order_op_idx;
                if ($rl->source_routing_line_idx) {
                    $map[$rl->source_routing_line_idx] ??= $op->work_order_op_idx;
                }
            }
        }

        WorkOrderOp::where('work_order_idx', $wo->work_order_idx)->whereNotIn('work_order_op_idx', $keep ?: [0])->delete();
        return $map;
    }

    // 공정 변경 이력 ( 대기 지시 저장 ) — 처음 : CREATE + 불러온 라우팅과 다른 점 / 수정 : 바뀐 줄
    private function logOps(WorkOrder $wo, $beforeOps, ?int $routingIdx): void {
        $tracked = RoutingService::WO_TRACKED;
        $after   = WorkOrderOp::where('work_order_idx', $wo->work_order_idx)->orderBy('seq')->get()->values();
        $scope   = RoutingChangeLog::SCOPE_WORK_ORDER;

        if ($beforeOps === null) {
            $base = $routingIdx ? RoutingLine::where('routing_idx', $routingIdx)->orderBy('seq')->get() : collect();
            $this->routings->logWhole('CREATE', $scope, $wo->work_order_idx, null, null, null, $after->toArray(), $routingIdx);
            $this->routings->logDiff($scope, $wo->work_order_idx, null,
                $base->map(fn ($l) => $this->routings->snapshot($l, $l->routing_line_idx, $tracked))->all(),
                $after->map(fn ($o, $i) => $this->routings->snapshot($o, $o->routing_line_idx, $tracked, $i + 1))->all(),
                $tracked);
            return;
        }
        $this->routings->logDiff($scope, $wo->work_order_idx, null,
            $beforeOps->values()->map(fn ($o, $i) => $this->routings->snapshot($o, $o->work_order_op_idx, $tracked, $i + 1))->all(),
            $after->map(fn ($o, $i) => $this->routings->snapshot($o, $o->work_order_op_idx, $tracked, $i + 1))->all(),
            $tracked);
    }

    // 자재 사본 — 사용 중 BOM 을 지시 수량으로 다시 펼친다. 투입 지점은 같은 라우팅 줄을 가진 지시 공정 ( 없으면 첫 수량 공정 = NULL )
    private function copyMaterials(WorkOrder $wo, ?Bom $bom, array $opMap): void {
        // 대체 자재 행 먼저 ( 주 자재 행을 가리키는 FK )
        WorkOrderMaterial::where('work_order_idx', $wo->work_order_idx)->whereNotNull('substitute_of_idx')->delete();
        // BOM 외 자재 줄( 출고 창에서 추가 · 11-13 )은 BOM 에서 온 것이 아니므로 남긴다 — 순서만 맨 뒤로
        WorkOrderMaterial::where('work_order_idx', $wo->work_order_idx)->where('is_extra', 'N')->delete();
        $extras = WorkOrderMaterial::where('work_order_idx', $wo->work_order_idx)->where('is_extra', 'Y')->orderBy('seq')->get();
        if (!$bom) {
            return;
        }
        $extras->each(fn (WorkOrderMaterial $x, $k) => $x->fill(['seq' => 10000 + $k])->save());
        $seq = 0;
        foreach ($bom->lines as $l) {
            $opIdx = $l->routing_line_idx ? ($opMap[$l->routing_line_idx] ?? null) : null;
            $main  = WorkOrderMaterial::create([
                'work_order_idx'    => $wo->work_order_idx,
                'seq'               => ++$seq,
                'child_item_idx'    => $l->child_item_idx,
                'bom_line_idx'      => $l->bom_line_idx,
                'work_order_op_idx' => $opIdx,
                'qty_per'           => (string) $l->qty,
                'yield_qty'         => $l->yield_qty !== null ? (string) $l->yield_qty : null,   // 생산 가능 수량 ( 11-12 — 소요 = 올림( 수량 ÷ N ) )
                'calc_code'         => $l->calc_code,
                'ext_n01'           => $l->ext_n01 !== null ? (string) $l->ext_n01 : null,
                'required_qty'      => $this->str(\MesCore\Support\MaterialNeed::of((float) $wo->target_qty, (float) $l->qty, $l->yield_qty)),
            ]);
            // 대체 자재 행 : 같은 BOM 줄 · 같은 투입 공정 · 자기 소요 ( 투입 지점을 다시 맞출 때도 주 자재와 같이 움직인다 )
            foreach ($l->substitutes as $sub) {
                WorkOrderMaterial::create([
                    'work_order_idx'          => $wo->work_order_idx,
                    'seq'                     => ++$seq,
                    'child_item_idx'          => $sub->child_item_idx,
                    'bom_line_idx'            => $l->bom_line_idx,
                    'substitute_of_idx'       => $main->work_order_material_idx,
                    'bom_line_substitute_idx' => $sub->bom_line_substitute_idx,
                    'work_order_op_idx'       => $opIdx,
                    'qty_per'                 => (string) $sub->qty,
                    'yield_qty'               => $sub->yield_qty !== null ? (string) $sub->yield_qty : null,
                    'calc_code'               => $sub->calc_code,
                    'ext_n01'                 => $sub->ext_n01 !== null ? (string) $sub->ext_n01 : null,
                    'required_qty'            => $this->str(\MesCore\Support\MaterialNeed::of((float) $wo->target_qty, (float) $sub->qty, $sub->yield_qty)),
                ]);
            }
        }
    }

    // 출고된 지시 : 자재 줄은 그대로 두고 투입 지점( 공정이 바뀌었을 수 있다 ) · 단순 소요( 수량이 바뀌었을 수 있다 )만
    //   대체 자재 행은 주 자재와 같은 BOM 줄을 가리키므로 같이 맞춰진다
    private function remapMaterials(WorkOrder $wo, array $opMap): void {
        $materials = WorkOrderMaterial::where('work_order_idx', $wo->work_order_idx)->get();
        $rlOf      = DB::table('bom_line')->whereIn('bom_line_idx', $materials->pluck('bom_line_idx')->filter())->pluck('routing_line_idx', 'bom_line_idx');
        foreach ($materials as $m) {
            if ($m->isExtra()) {
                continue;   // BOM 외 자재 : 투입 지점 · 소요가 없다
            }
            $rl = $rlOf[$m->bom_line_idx] ?? null;
            $m->fill([
                'work_order_op_idx' => $rl ? ($opMap[$rl] ?? null) : null,
                'required_qty'      => $this->str(\MesCore\Support\MaterialNeed::of((float) $wo->target_qty, (float) $m->qty_per, $m->yield_qty)),
            ])->save();
        }
    }

    // 출고( 취소 제외 )가 한 번이라도 있는지
    // 출고한 적이 있는가 ( 반납했어도 — 출고 이력이 자재 줄에 붙어 있어 품목 변경 · 자재 다시 복사를 막는 기준 )
    private function hasIssue(int $woIdx): bool {
        return DB::table('wo_stock')->where('work_order_idx', $woIdx)->where('issued_qty', '>', 0)->exists();
    }

    // 지금 지시가 들고 있는 자재가 있는가 ( 출고 − 반납 > 0 ) — 지시 취소를 막는 기준
    private function holdsMaterial(int $woIdx): bool {
        return DB::table('wo_stock')->where('work_order_idx', $woIdx)->whereRaw('issued_qty - returned_qty > 0.000001')->exists();
    }

    // 병합 이력 유지 : 있던 연결은 담은 수량만 고치고( 수정자 · 수정일 ), 새 연결만 추가, 뺀 연결만 지운다
    private function syncSources(WorkOrder $wo, array $sources): void {
        $existing = WorkOrderSource::where('work_order_idx', $wo->work_order_idx)->get()->keyBy('sales_order_line_idx');
        $keep     = [];
        foreach ($sources as $s) {
            $row = $existing->get($s['sales_order_line_idx'])
                ?? new WorkOrderSource(['work_order_idx' => $wo->work_order_idx, 'sales_order_line_idx' => $s['sales_order_line_idx']]);
            $row->qty = (string) $s['qty'];
            if (!$row->exists || $row->isDirty('qty')) {
                $row->save();
            }
            $keep[] = (int) $s['sales_order_line_idx'];
        }
        WorkOrderSource::where('work_order_idx', $wo->work_order_idx)->whereNotIn('sales_order_line_idx', $keep ?: [0])->delete();
    }

    // 공정 줄 검사 — 공정 · 기간 · 설비 후보 ( $from : 이 순번부터만 — 진행 중 지시는 시작 안 된 뒤 공정만 )
    private function checkOps(array $ops, int $from = 0): array {
        $errors     = [];
        $processes  = Process::whereIn('process_idx', array_column($ops, 'process_idx'))->get()->keyBy('process_idx');
        $candidates = ProcessEquipment::whereIn('process_idx', $processes->keys())->get()->groupBy('process_idx');
        foreach ($ops as $i => $op) {
            if ($i < $from) continue;
            $proc = $processes->get($op['process_idx']);
            if (!$proc) {
                $errors["ops.{$i}.process_idx"] = ['공정을 찾을 수 없습니다.'];
                continue;
            }
            // 공정 기간 ( 시작 ~ 기한 · 11-27 )
            if (!empty($op['start_date']) && !empty($op['due_date']) && $op['start_date'] > $op['due_date']) {
                $errors["ops.{$i}.due_date"] = ['공정 시작이 기한보다 늦습니다.'];
            }
            // 설비 여러 개 ( 11-25 ) — 모두 그 공정의 설비 후보여야 한다 · 같은 설비 두 번 X
            $eqList = self::opEquipments($op);
            if (count($eqList) !== count(array_unique($eqList))) {
                $errors["ops.{$i}.equipment_idx"] = ['같은 설비가 두 번 있습니다.'];
            }
            foreach ($eqList as $eq) {
                if (!($candidates->get($proc->process_idx) ?? collect())->contains('equipment_idx', $eq)) {
                    $errors["ops.{$i}.equipment_idx"] = ['그 공정의 설비 후보가 아닙니다.'];   // E_WO_EQUIP
                    break;
                }
            }
            // 초 · 중 · 종 ( 11-18 ) : 생산 공정의 옵션 — 안 켜도 된다
        }
        return $errors;
    }

    /**
     * 진행 중 지시의 잠긴 공정 ( 12-09 ) — 처음부터 「손댄 공정」 중 마지막 것까지 ( 그 사이의 시작 안 된 공정도 잠근다 — 사이에 끼우기 X )
     *   손댄 공정 = 대기가 아님 · 실적( 취소 포함 ) · 작업 세션 · 불량 · 외주 발주 · 출고 · 재공 이력 · 공정검사 기록이 있음
     * @return int[] work_order_op_idx ( 순서대로 )
     */
    public static function lockedOpIdxs($ops): array {
        $ops = collect($ops)->sortBy('seq')->values();
        $ids = $ops->pluck('work_order_op_idx')->all();
        if (!$ids) return [];
        $used = collect();
        foreach (['work_order_op_run', 'work_order_op_session', 'defect', 'subcon_order_line', 'subcon_issue', 'wip_txn'] as $t) {
            $used = $used->merge(DB::table($t)->whereIn('work_order_op_idx', $ids)->distinct()->pluck('work_order_op_idx'));
        }
        $used = $used->merge(DB::table('inspection')->where('ref_type', 'work_order_op')->whereIn('ref_idx', $ids)->distinct()->pluck('ref_idx'))
            ->map(fn ($v) => (int) $v)->flip();
        $last = -1;
        foreach ($ops as $i => $o) {
            if ($o->status !== 'WAIT' || (float) $o->qty > 0 || $used->has((int) $o->work_order_op_idx)) $last = $i;
        }
        return $ops->take($last + 1)->pluck('work_order_op_idx')->map(fn ($v) => (int) $v)->all();
    }

    // 초 · 중 · 종 검사를 붙일 수 있는 공정 ( 생산 · 설비생산 — Process::isIfl )
    private function isIfl(?Process $p): bool {
        return $p && $p->isIfl();
    }

    private function yes($v): bool {
        return $v === 'Y' || $v === true || $v === 1 || $v === '1';
    }
}
