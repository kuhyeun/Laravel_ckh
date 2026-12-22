<?php

namespace MesCore\Console\Demo;

use Illuminate\Console\Command;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 시연 DB 업무 데이터 ( 12-15 · mes:demo-build ) — 화면이 부르는 컨트롤러를 그대로 불러 만든다 ( 검사 · 재고 · LOT · 알림이 실제와 같게 )
 *
 *   시계 : 수주마다 흐름( generator — 단계 앞에서 그 시각을 yield )을 만들고, 모든 흐름의 다음 시각 중 가장 이른 것부터 실행한다
 *          그 시각으로 Carbon 시계를 돌려 둔다( setTestNow ) · 실제 지금을 넘는 단계는 실행하지 않는다 → 최근 수주는 자연스럽게 「진행 중」
 *   경우의 수 : scenarios() — 정상 · 분할 출하 · 납기 지연 · 수입검사 불량( 추가 발주 ) · 공정 불량 · 공정검사 불합격 · 외주( 라우팅 ) · 클레임 · 미확정
 *               · 다중 LOT ( 자재 LOT 를 많이 나눠 받고 여러 번 출하 — 추적 시연용 )
 *               + 현물수정 4 ( repairFlow ) · 공구 요청 → 발주 → 입고 → 지급 6 ( toolFlow ) · 설비 / 계측기 점검 ( checkFlow )
 *   자재 LOT ( 12-16 ) : 발주 한 줄을 여러 LOT 로 두 번에 나눠 입고 · 같이 쓰는 자재는 재고로 넉넉히 사서 여러 수주가 나눠 쓴다( 선입선출 )
 *   출하일이 아직이면 출하 대기로 등록 · 사흘 지난 알림은 읽음으로
 *   흐름 하나가 실패하면 그 흐름만 멈추고 알린다 ( 나머지는 계속 )
 */
class DemoFlows {

    private const DAYS      = 84;           // 12주
    private const ADMIN     = 2;            // 등록하는 사람 ( 관리자 )
    private const OPERATORS = [4, 5, 6];    // 작업자
    private const INSPECTOR = 7;            // 품질

    private Carbon $now;
    private array $fails = [];
    private array $count = [];
    private array $free = [];   // 재고로 사는 자재의 남은 여유 ( 산 양 − 수주가 쓸 양 )
    private array $procType;    // process_idx → [ type, system_key, code ]

    public function __construct(private Command $cmd, private array $m) {}

    public function build(): void {
        $this->now = Carbon::now();
        Auth::loginUsingId(self::ADMIN);
        // 전자결재는 만드는 동안 끈다 ( 12-22 ) — 가져온 설정이 결재 켜짐이면 수주 · 출하가 확정되지 않고 임시로 남아 뒤 흐름이 다 멈춘다 · 끝나면 원래대로
        $approval = DB::table('system_module')->where('module_code', 'Approval')->value('is_use');
        DB::table('system_module')->updateOrInsert(['module_code' => 'Approval'], ['is_use' => 'N']);
        \MesCore\Menu\Services\ModuleService::forget();
        $this->procType = DB::table('process')->get()->mapWithKeys(fn ($p) => [$p->process_idx => [$p->process_type, $p->system_key, $p->process_code]])->all();

        $flows = [];
        foreach ($this->scenarios() as $i => $s) {
            $flows[] = ['name' => $s['name'] ?? "수주 #{$i}", 'g' => $this->orderFlow($s)];
        }
        // 현물수정 4건 ( 현물수정 품목이 있는 완제품 )
        $start = Carbon::today()->subDays(self::DAYS);
        $repairable = array_values(array_filter($this->m['products'], fn ($p) => isset($this->m['repairs'][$p['idx']])));
        foreach ([10, 32, 54, 75] as $k => $day) {
            $prod = $repairable[$k % count($repairable)];
            $flows[] = ['name' => "현물수정 {$day}일", 'g' => $this->repairFlow([
                'kind' => 'repair', 'customer' => $this->m['customers'][($k * 3) % count($this->m['customers'])], 'date' => $start->copy()->addDays($day),
                'lines' => [[$prod, [20, 15, 30, 20][$k]]], 'due' => 12,
            ])];
        }
        // 공구 6번 · 설비 / 계측기 점검
        foreach ([5, 19, 33, 47, 61, 74] as $day) {
            $flows[] = ['name' => "공구 {$day}일", 'g' => $this->toolFlow($start->copy()->addDays($day))];
        }
        $flows[] = ['name' => '점검', 'g' => $this->checkFlow($start->copy())];
        try {
            $this->run($flows);
        } finally {
            Carbon::setTestNow();
            if ($approval === null) {
                DB::table('system_module')->where('module_code', 'Approval')->delete();
            } else {
                DB::table('system_module')->where('module_code', 'Approval')->update(['is_use' => $approval]);
            }
            \MesCore\Menu\Services\ModuleService::forget();
        }
        // 알림 : 사흘 지난 것은 읽음으로 ( 종에 수백 개가 쌓여 보이지 않게 )
        DB::table('notification')->whereNull('read_at')->where('created_at', '<', $this->now->copy()->subDays(3))->update(['read_at' => DB::raw('created_at')]);
        $this->cmd->line('  업무 데이터 : ' . collect($this->count)->map(fn ($n, $k) => "{$k} {$n}")->implode(' · '));
        foreach ($this->fails as $f) {
            $this->cmd->warn("  ! {$f}");
        }
    }

    // ---- 시계 ----------------------------------------------------------------

    private function run(array $flows): void {
        $live = [];
        foreach ($flows as $k => $f) {
            if ($f['g']->valid()) {
                $live[$k] = $f;
            }
        }
        while ($live) {
            // 다음 시각이 가장 이른 흐름
            $pick = null;
            foreach ($live as $k => $f) {
                if ($pick === null || $f['g']->current()->lt($live[$pick]['g']->current())) {
                    $pick = $k;
                }
            }
            $f = $live[$pick];
            $at = $f['g']->current();
            if ($at->gt($this->now)) {   // 지금을 넘는다 → 여기서 멈춤 ( 진행 중 )
                unset($live[$pick]);
                continue;
            }
            Carbon::setTestNow($at);
            try {
                $f['g']->next();
            } catch (\Throwable $e) {
                $this->fails[] = "{$f['name']} ( {$at->format('m-d H:i')} ) : " . $this->errText($e);
                unset($live[$pick]);
                continue;
            }
            if (!$f['g']->valid()) {
                unset($live[$pick]);
            }
        }
    }

    private function errText(\Throwable $e): string {
        if ($e instanceof ValidationException) {
            return collect($e->errors())->flatten()->take(3)->implode(' / ');
        }
        return $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine();
    }

    // 화면이 부르는 컨트롤러 그대로 ( 검증 · 권한 · 트랜잭션 ) — 실패 응답은 예외로
    private function api(string $ctrl, string $method, array $payload = [], array $named = []): array {
        $req = Request::create('/', 'POST', $payload);
        $req->setUserResolver(fn () => Auth::user());
        app()->instance('request', $req);
        $res = app()->call([app($ctrl), $method], ['request' => $req] + $named);
        if ($res instanceof JsonResponse) {
            if ($res->getStatusCode() >= 400) {
                throw new \RuntimeException("{$method} {$res->getStatusCode()} " . mb_substr($res->getContent(), 0, 200) . $this->lastLog());
            }
            return $res->getData(true);
        }
        return [];
    }

    private function lastLog(): string {
        $f = storage_path('logs/laravel.log');
        if (!is_file($f)) return '';
        $tail = (string) shell_exec('tail -c 3000 ' . escapeshellarg($f));
        return preg_match_all('/\] \w+\.ERROR: ([^\n]{0,300})/', $tail, $m) ? ' — ' . end($m[1]) : '';
    }

    private function bump(string $k, int $n = 1): void {
        $this->count[$k] = ($this->count[$k] ?? 0) + $n;
    }

    private static function at(Carbon $day, int $hour, int $min = 0): Carbon {
        return $day->copy()->setTime($hour, $min);
    }

    // 주말이면 월요일로
    private static function workday(Carbon $d): Carbon {
        $d = $d->copy();
        while ($d->isWeekend()) $d->addDay();
        return $d;
    }

    private function pick(array $a) {
        return $a[mt_rand(0, count($a) - 1)];
    }

    // ---- 경우의 수 ------------------------------------------------------------

    /**
     * 수주 약 70건 ( 최근 12주 · 하루 0 ~ 2건 ) — 종류를 골고루 섞는다
     *   normal 정상 · split 분할 출하 · late 납기 지연 · incoming 수입검사 불량 → 추가 발주 · run_defect 공정 불량( 미달 완료 · 잔량 미출하 )
     *   multi 다중 LOT ( 자재 LOT 4 ~ 6 · 잘게 나눈 실적 · 세 번 출하 ) — 추적 시연용 4건 · 날짜를 고르게
     *   insp_fail 공정검사 불합격 · claim 출하 뒤 클레임 · draft 미확정 ( 최근 )
     *   지금에 가까운 수주는 시계가 멈춰 계획 · 지시 · 생산 중 · 출하 대기로 남는다
     */
    private function scenarios(): array {
        $p = $this->m['products'];
        $c = $this->m['customers'];
        $start = Carbon::today()->subDays(self::DAYS);
        $kinds = array_merge(array_fill(0, 32, 'normal'), array_fill(0, 8, 'split'), array_fill(0, 5, 'late'), array_fill(0, 5, 'incoming'),
            array_fill(0, 5, 'run_defect'), array_fill(0, 3, 'insp_fail'), array_fill(0, 6, 'claim'));
        // 섞기 ( seed 고정 )
        for ($i = count($kinds) - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            [$kinds[$i], $kinds[$j]] = [$kinds[$j], $kinds[$i]];
        }
        foreach ([8, 24, 40, 52] as $at) array_splice($kinds, $at, 0, ['multi']);
        $kinds = array_merge($kinds, ['draft', 'normal', 'draft']);   // 맨 끝 ( 오늘 무렵 ) 미확정 2
        $n = count($kinds);
        $names = ['normal' => '정상', 'split' => '분할 출하', 'late' => '납기 지연', 'incoming' => '수입검사 불량', 'run_defect' => '공정 불량',
                  'insp_fail' => '공정검사 불합격', 'claim' => '클레임', 'multi' => '다중 LOT', 'draft' => '미확정'];
        $out = [];
        foreach ($kinds as $i => $k) {
            $date = $start->copy()->addDays((int) floor($i * (self::DAYS - 1) / ($n - 1)));
            $due  = mt_rand(14, 24);
            $cnt  = mt_rand(1, 10) <= 6 ? 1 : (mt_rand(1, 10) <= 7 ? 2 : 3);
            $lines = [];
            $used = [];
            while (count($lines) < $cnt) {
                $prod = $p[mt_rand(0, count($p) - 1)];
                if (isset($used[$prod['idx']])) continue;
                $used[$prod['idx']] = true;
                // 기한 안에 만들 수 있는 만큼 ( 하루 8시간 · 줄이 많으면 나눠서 )
                $max = (int) floor(($due - 8) * 8 * 3600 / max(60, $prod['ct']) / $cnt);
                $qty = max(10, min(300, (int) (round(mt_rand(20, max(20, $max)) / 10) * 10)));
                $lines[] = [$prod, $qty];
            }
            if ($k === 'multi') {   // 자재가 세 갈래( 원자재 + 부자재 2 )인 품목 하나 · 많이
                $cand  = array_values(array_filter($p, fn ($x) => count($x['subs']) >= 2 && $x['ct'] <= 660));
                $due   = 24;
                $lines = [[$this->pick($cand), mt_rand(20, 26) * 10]];
            }
            $s = ['name' => sprintf('%02d %s', $i + 1, $names[$k]), 'kind' => $k, 'customer' => $c[mt_rand(0, count($c) - 1)], 'date' => $date, 'lines' => $lines, 'due' => $due];
            match ($k) {
                'late'       => $s['late'] = mt_rand(3, 6),
                'incoming'   => $s['incoming_fail'] = mt_rand(1, 3),
                'run_defect' => $s['run_defect'] = mt_rand(2, 4),
                'insp_fail'  => $s['insp_fail'] = mt_rand(1, 2),
                default      => null,
            };
            $out[] = $s;
        }
        return $out;
    }

    // ---- 수주 하나의 흐름 ------------------------------------------------------

    private function orderFlow(array $s): \Generator {
        $d0 = self::workday($s['date']);

        // 1. 수주 ( 확정 · 미확정 )
        yield self::at($d0, 9, mt_rand(0, 50));
        $lines = [];
        foreach ($s['lines'] as [$prod, $qty]) {
            $lines[] = ['item_idx' => $prod['idx'], 'qty' => $qty, 'unit_price' => $prod['price'], 'due_date' => $d0->copy()->addDays($s['due'])->toDateString()];
        }
        $r = $this->api(\MesCore\Order\Controllers\SalesOrderController::class, 'save', [
            'order_date' => $d0->toDateString(), 'partner_idx' => $s['customer'], 'status' => $s['kind'] === 'draft' ? 'DRAFT' : 'CONFIRMED',
            'customer_po_no' => 'PO-' . $d0->format('ymd') . '-' . mt_rand(10, 99), 'manager_name' => $this->pick(['김영업', '박수주', '이담당']), 'lines' => $lines,
        ]);
        $soIdx  = (int) $r['order']['sales_order_idx'];
        $soLines = DB::table('sales_order_line')->where('sales_order_idx', $soIdx)->orderBy('line_no')->get()->values();
        $this->bump('수주');
        if ($s['kind'] === 'draft') return;
        $order = ['idx' => $soIdx, 'lines' => $soLines, 'spec' => $s];

        // 2. 자재 발주 ( 수주 자재 — 구매처별 )
        yield self::at(self::workday($d0->copy()->addDay()), 10, mt_rand(0, 40));
        $poLines = $this->purchase($order, $d0);

        // 3. 생산계획 ( 지시 예정 기간 )
        $in1 = self::workday($d0->copy()->addDays(2));      // 입고 두 번 → 그다음 근무일에 작업지시
        $in2 = self::workday($in1->copy()->addDay());
        $wd  = self::workday($in2->copy()->addDay());
        yield self::at($in1, 11, mt_rand(0, 30));
        $plans = $this->plan($order, $wd);

        // 4. 입고( 두 번에 나눠 ) + 수입검사 — 불합격이면 모자란 만큼 추가 발주 · 입고
        $failed = [];
        foreach ($this->deliveries($poLines, $s['kind'] === 'multi') as $k => $rows) {
            if (!$rows) continue;
            yield self::at($k === 0 ? $in1 : $in2, 14, mt_rand(0, 30));
            $waits = $this->receive($rows);
            if (!$waits) continue;
            yield Carbon::now()->addMinutes(90);
            $failed += $this->inspectIncoming($waits, $k === 0 ? ($s['incoming_fail'] ?? 0) : 0);
        }
        if ($failed) {
            yield self::at(self::workday(Carbon::now()->addDay()), 9, 40);
            $more = $this->purchase($order, Carbon::now(), $failed);
            yield self::at(self::workday(Carbon::now()->addDays(2)), 13, 20);
            $w2 = $this->receive($more);
            yield Carbon::now()->addMinutes(60);
            $this->inspectIncoming($w2, 0);
            $wd = self::workday(Carbon::now()->addDay());
        }

        // 5. 작업지시 ( 계획에서 · 수주 줄마다 한 줄 · 지시서 하나 )
        yield self::at($wd, 8, 30);
        $wos = $this->workOrder($order, $wd, $plans);

        // 5. 자재 출고
        yield self::at($wd, 9, 10);
        foreach ($wos as $wo) {
            $this->issueMaterial($wo);
        }

        // 6. 공정 실적 ( 지시마다 공정 순서대로 )
        $cursor = self::at($wd, 9, 30);
        foreach ($wos as $wo) {
            foreach ($this->opsFlow($wo, $cursor, $s) as $t) {
                $cursor = $t;
                yield $t;
            }
        }

        // 7. 출하 ( 납기 하루 앞 · 지연이면 납기 뒤 ) — 분할이면 생산 끝나고 먼저 일부 · 나머지는 납기에
        $ship = self::workday($d0->copy()->addDays($s['due'] - 1 + ($s['late'] ?? 0)));
        if ($ship->lt($cursor)) $ship = self::workday($cursor->copy()->addDay());
        $first = $cursor;
        foreach (['split' => [0.5], 'multi' => [0.35, 0.5]][$s['kind']] ?? [] as $ratio) {
            $first = self::workday($first->copy()->addDay());
            if ($first->lt($ship)) {
                yield self::at($first, 15, mt_rand(0, 40));
                $this->shipOrder($order, $ratio);
            }
        }
        $shipAt = self::at($ship, 10, mt_rand(0, 50));
        if ($shipAt->gt($this->now)) {   // 출하일이 아직 — 생산은 끝났으니 출하 대기로 미리 등록
            yield Carbon::now()->addMinutes(30);
            $this->shipOrder($order, 1.0, $shipAt);
            return;
        }
        yield $shipAt;
        $shipIdx = $this->shipOrder($order);

        // 8. 클레임 ( 출하 며칠 뒤 )
        if ($s['kind'] === 'claim' && $shipIdx) {
            yield self::at(self::workday(Carbon::now()->addDays(mt_rand(3, 6))), 11, mt_rand(0, 50));
            $this->claim($shipIdx);
        }
    }

    // 현물수정 — 고객이 보낸 출하품을 다시 가공 ( 수주 → 현물 입고 · 연결 → 작업지시 → 실적( 현물 자동 출고 ) → 검사 → 출하 )
    private function repairFlow(array $s): \Generator {
        $d0 = self::workday($s['date']);
        yield self::at($d0, 10, mt_rand(0, 40));
        [$prod, $qty] = $s['lines'][0];
        // 공정 = 품목 라우팅에서 원자재출고를 뺀 것 ( 화면이 불러 채우는 그대로 )
        $routing = $this->api(\MesCore\Order\Controllers\RepairOrderController::class, 'itemRouting', [], ['itemIdx' => $prod['idx']])['lines'];
        $r = $this->api(\MesCore\Order\Controllers\RepairOrderController::class, 'save', [
            'order_date' => $d0->toDateString(), 'partner_idx' => $s['customer'], 'order_name' => "{$prod['name']} 재가공",
            'lines' => [['item_idx' => $prod['idx'], 'qty' => $qty, 'unit_price' => round($prod['price'] * 0.3, -2), 'due_date' => $d0->copy()->addDays($s['due'])->toDateString(), 'remark' => '치수 재가공', 'routing_lines' => $routing]],
        ]);
        $soIdx = (int) $r['order']['sales_order_idx'];
        $soLines = DB::table('sales_order_line')->where('sales_order_idx', $soIdx)->get()->values();
        $this->bump('현물수정');
        $order = ['idx' => $soIdx, 'lines' => $soLines, 'spec' => $s];

        // 현물 입고 ( 출하품 입고 ) + 바로 연결
        yield self::at(self::workday($d0->copy()->addDay()), 14, mt_rand(0, 40));
        $this->api(\MesCore\Order\Controllers\RepairStockController::class, 'save', [
            'mode' => 'SHIPPED', 'item_idx' => $prod['idx'], 'partner_idx' => $s['customer'], 'qty' => $qty, 'warehouse_idx' => $this->m['warehouses']['WH-02'],
            'occurred_at' => Carbon::now()->format('Y-m-d H:i:s'), 'sales_order_line_idx' => $soLines[0]->sales_order_line_idx, 'remark' => '고객 반송품',
        ]);
        $this->bump('현물입고');

        $wd = self::workday($d0->copy()->addDays(2));
        yield self::at($wd, 8, 40);
        $wos = $this->workOrder($order, $wd, []);
        $cursor = self::at($wd, 9, 30);
        foreach ($wos as $wo) {
            foreach ($this->opsFlow($wo, $cursor, $s) as $t) {
                $cursor = $t;
                yield $t;
            }
        }
        $ship = self::workday($d0->copy()->addDays($s['due'] - 1));
        if ($ship->lt($cursor)) $ship = self::workday($cursor->copy()->addDay());
        yield self::at($ship, 11, mt_rand(0, 40));
        $this->shipOrder($order);
    }

    // 공구 — 요청 → 발주 → 입고 → 설비에 지급 ( 몇 번 )
    private function toolFlow(Carbon $day): \Generator {
        $d = self::workday($day);
        yield self::at($d, 9, 20);
        $tools = $this->m['tools'];
        $pickT = [$tools[mt_rand(0, count($tools) - 1)], $tools[mt_rand(0, count($tools) - 1)]];
        $pickT = array_values(array_unique($pickT));
        Auth::loginUsingId($this->pick(self::OPERATORS));
        try {
            $this->api(\MesCore\Equip\Controllers\ToolController::class, 'requestSave', [
                'need_date' => $d->copy()->addDays(5)->toDateString(), 'reason' => '마모 교체',
                'lines' => array_map(fn ($t) => ['item_idx' => $t, 'qty' => mt_rand(2, 6) * 5], $pickT),
            ]);
        } finally {
            Auth::loginUsingId(self::ADMIN);
        }
        $this->bump('공구요청');
        $req = DB::table('purchase_request')->orderByDesc('purchase_request_idx')->value('purchase_request_idx');
        $rLines = DB::table('purchase_request_line')->where('purchase_request_idx', $req)->get();

        yield self::at(self::workday($d->copy()->addDay()), 10, 10);
        $sup = $this->m['suppliers'][3];
        $r = $this->api(\MesCore\Purchase\Controllers\PurchaseOrderController::class, 'save', [
            'order_date' => Carbon::now()->toDateString(), 'partner_idx' => $sup, 'status' => 'CONFIRMED', 'order_name' => '공구 구매',
            'lines' => $rLines->map(fn ($l) => ['item_idx' => $l->item_idx, 'qty' => (float) $l->qty, 'unit_price' => (float) DB::table('item')->where('item_idx', $l->item_idx)->value('std_buy_price'),
                'due_date' => $d->copy()->addDays(4)->toDateString(), 'requests' => [['purchase_request_line_idx' => $l->purchase_request_line_idx, 'qty' => (float) $l->qty]]])->values()->all(),
        ]);
        $this->bump('발주');
        $po = (int) ($r['order']['purchase_order_idx'] ?? 0);

        yield self::at(self::workday($d->copy()->addDays(3)), 11, 0);
        $pl = DB::table('purchase_order_line')->where('purchase_order_idx', $po)->get();
        $this->api(\MesCore\Purchase\Controllers\ReceiptController::class, 'save', [
            'partner_idx' => $sup, 'occurred_at' => Carbon::now()->format('Y-m-d\TH:i'),
            'lines' => $pl->map(fn ($l) => ['item_idx' => $l->item_idx, 'qty' => (float) $l->qty, 'warehouse_idx' => $this->m['warehouses']['WH-03'], 'purchase_order_line_idx' => $l->purchase_order_line_idx])->values()->all(),
        ]);
        $this->bump('입고');

        // 설비에 지급 ( 며칠에 걸쳐 )
        $t = self::at(self::workday($d->copy()->addDays(4)), 8, 40);
        foreach ($pl as $l) {
            for ($k = 0; $k < 3; $k++) {
                yield $t;
                $eq = (int) (DB::table('tool_info')->where('item_idx', $l->item_idx)->value('equipment_idx') ?: $this->pick(array_values($this->m['equipments'])));
                $this->api(\MesCore\Equip\Controllers\ToolController::class, 'stockOut', [
                    'item_idx' => $l->item_idx, 'warehouse_idx' => $this->m['warehouses']['WH-03'], 'qty' => max(1, (int) floor($l->qty / 4)),
                    'reason' => 'ISSUE', 'occurred_at' => Carbon::now()->format('Y-m-d H:i:s'), 'equipment_idx' => $eq, 'worker_idx' => $this->pick(self::OPERATORS),
                ]);
                $this->bump('공구지급');
                $t = self::at(self::workday($t->copy()->addDays(mt_rand(2, 4))), 8, mt_rand(30, 59));
            }
        }
    }

    // 설비 · 계측기 점검 ( 주기마다 · 가끔 이상 → 다음 날 조치 )
    private function checkFlow(Carbon $from): \Generator {
        $events = [];
        foreach (DB::table('equipment')->get() as $e) {
            $step = $e->check_cycle === 'WEEKLY' ? 7 : 30;
            for ($d = $from->copy()->addDays((int) $e->equipment_idx % $step); $d->lte($this->now); $d->addDays($step)) {
                $events[] = [self::workday($d)->setTime(8, 10), 'E', $e->equipment_idx];
            }
        }
        foreach (DB::table('gauge')->get() as $g) {
            for ($d = $from->copy()->addDays(3 + (int) $g->gauge_idx); $d->lte($this->now); $d->addDays($g->check_cycle === 'YEARLY' ? 365 : 30)) {
                $events[] = [self::workday($d)->setTime(16, 0), 'G', $g->gauge_idx];
            }
        }
        usort($events, fn ($a, $b) => $a[0] <=> $b[0]);
        foreach ($events as [$at, $kind, $idx]) {
            yield $at;
            if ($kind === 'E') {
                $bad = mt_rand(1, 12) === 1;
                $this->api(\MesCore\Equip\Controllers\EquipmentCheckController::class, 'checkAdd', [
                    'equipment_idx' => $idx, 'check_date' => $at->toDateString(), 'check_type' => 'REGULAR', 'result' => $bad ? 'ABNORMAL' : 'NORMAL',
                    'checker' => $this->pick([DemoMaster::USERS['user2'], DemoMaster::USERS['user3'], DemoMaster::USERS['user4']]), 'content' => $bad ? '절삭유 누유 · 호스 교체 필요' : '윤활 · 절삭유 · 척 상태 이상 없음',
                ]);
                if ($bad) {
                    $this->api(\MesCore\Equip\Controllers\EquipmentCheckController::class, 'checkAdd', [
                        'equipment_idx' => $idx, 'check_date' => self::workday($at->copy()->addDay())->toDateString(), 'check_type' => 'PART', 'result' => 'FIXED',
                        'checker' => '설비 협력사', 'content' => '절삭유 호스 교체',
                    ]);
                }
            } else {
                $this->api(\MesCore\Equip\Controllers\GaugeController::class, 'checkAdd', [
                    'gauge_idx' => $idx, 'check_date' => $at->toDateString(), 'check_type' => 'REGULAR', 'result' => 'PASS',
                    'checker' => DemoMaster::USERS['user5'], 'content' => '기준편 측정 · 오차 범위 안',
                ]);
            }
            $this->bump('점검');
        }
    }

    // ---- 단계 ---------------------------------------------------------------

    // $only : 추가 발주 ( 수입검사 불합격분 ) [ 수주 줄 => [ 자재 => 수량 ] ]
    //   재고로 사는 자재( m['stock'] )는 여유가 모자랄 때만 수주와 상관없이 넉넉히 산다
    private function purchase(array $order, Carbon $d0, ?array $only = null): array {
        $bySupplier = [];
        $due = $d0->copy()->addDays(3)->toDateString();
        foreach ($order['lines'] as $l) {
            $bom = DB::table('bom as b')->join('bom_line as bl', 'bl.bom_idx', '=', 'b.bom_idx')
                ->where('b.owner_type', 'ORDER_LINE')->where('b.sales_order_line_idx', $l->sales_order_line_idx)->get(['bl.child_item_idx', 'bl.qty']);
            foreach ($bom as $b) {
                $need = (float) $l->qty * (float) $b->qty;
                if ($only !== null) {
                    $need = (float) ($only[$l->sales_order_line_idx][$b->child_item_idx] ?? 0);
                    if ($need <= 0) continue;
                }
                if ($only === null && isset($this->m['stock'][$b->child_item_idx])) {
                    $this->free[$b->child_item_idx] = ($this->free[$b->child_item_idx] ?? 0) - $need;
                    continue;
                }
                $sup  = DB::table('item_partner')->where('item_idx', $b->child_item_idx)->where('is_main', 'Y')->first();
                $bySupplier[$sup->partner_idx][] = ['item_idx' => $b->child_item_idx, 'qty' => ceil($need), 'unit_price' => (float) $sup->unit_price,
                    'due_date' => $due, 'sources' => [['sales_order_line_idx' => $l->sales_order_line_idx, 'qty' => ceil($need)]]];
            }
        }
        $stock = [];
        foreach ($this->free as $item => $left) {
            if ($left >= 0) continue;
            $qty = $this->m['stock'][$item] + (int) ceil(-$left / 10) * 10;
            $this->free[$item] += $qty;
            $sup = DB::table('item_partner')->where('item_idx', $item)->where('is_main', 'Y')->first();
            $stock[$sup->partner_idx][] = ['item_idx' => $item, 'qty' => $qty, 'unit_price' => (float) $sup->unit_price, 'due_date' => $due];
        }
        $out = [];
        foreach ([...array_map(null, array_keys($bySupplier), $bySupplier), ...array_map(null, array_keys($stock), $stock)] as [$partner, $lines]) {
            $r = $this->api(\MesCore\Purchase\Controllers\PurchaseOrderController::class, 'save', [
                'order_date' => Carbon::now()->toDateString(), 'partner_idx' => $partner, 'status' => 'CONFIRMED', 'lines' => $lines,
                'order_name' => isset($lines[0]['sources']) ? null : '재고 자재 구매',
            ]);
            $poIdx = (int) ($r['order']['purchase_order_idx'] ?? 0);
            foreach (DB::table('purchase_order_line')->where('purchase_order_idx', $poIdx)->get() as $pl) {
                $out[] = ['partner' => $partner] + (array) $pl;
            }
            $this->bump('발주');
        }
        return $out;
    }

    // 발주 줄을 LOT 여러 개로 나눠 두 번에 — [ 첫 입고 줄, 둘째 입고 줄 ]
    private function deliveries(array $poLines, bool $multi): array {
        $out = [[], []];
        foreach ($poLines as $l) {
            $qty  = (int) $l['qty'];
            $n    = min($multi ? mt_rand(4, 6) : (isset($this->m['stock'][$l['item_idx']]) ? mt_rand(3, 5) : mt_rand(2, 3)), max(1, intdiv($qty, 10)));
            $left = $qty;
            for ($k = 0; $k < $n; $k++) {
                $q = $k === $n - 1 ? $left : max(1, min($left - ($n - $k - 1), (int) round($qty / $n * mt_rand(75, 125) / 100)));
                $out[$k < ceil($n / 2) ? 0 : 1][] = ['qty' => $q] + $l;
                $left -= $q;
            }
        }
        return $out;
    }

    // 입고 ( 넘긴 줄마다 LOT 하나 ) → 검사 대기 줄
    private function receive(array $poLines): array {
        $waits = [];
        foreach (collect($poLines)->groupBy('partner') as $partner => $lines) {
            $r = $this->api(\MesCore\Purchase\Controllers\ReceiptController::class, 'save', [
                'partner_idx' => $partner, 'occurred_at' => Carbon::now()->format('Y-m-d\TH:i'),
                'lines' => $lines->map(fn ($l) => ['item_idx' => $l['item_idx'], 'qty' => (float) $l['qty'], 'warehouse_idx' => $this->m['warehouses']['WH-01'],
                    'purchase_order_line_idx' => $l['purchase_order_line_idx'], 'heat_no' => 'H' . mt_rand(10000, 99999)])->values()->all(),
            ]);
            $txn = (int) $r['receipt']['stock_txn_idx'];
            foreach (DB::table('stock_txn_line')->where('stock_txn_idx', $txn)->where('line_status', 'WAIT')->pluck('stock_txn_line_idx') as $li) {
                $waits[] = (int) $li;
            }
            $this->bump('입고');
        }
        return $waits;
    }

    // @return 불합격 [ 수주 줄 => [ 자재 => 수량 ] ] ( 추가 발주용 )
    private function inspectIncoming(array $lineIdxs, float $fail): array {
        $failed = [];
        // 불합격은 수주에 묶인 첫 줄에만 ( 재고 자재는 여유에서 뺀다 )
        $src    = DB::table('stock_txn_line as t')->join('purchase_order_line_source as s', 's.purchase_order_line_idx', '=', 't.purchase_order_line_idx')->whereIn('t.stock_txn_line_idx', $lineIdxs)->min('t.stock_txn_line_idx');
        $target = (int) ($src ?? $lineIdxs[0]);
        foreach ($lineIdxs as $li) {
            $row  = DB::table('stock_txn_line')->where('stock_txn_line_idx', $li)->first();
            $qty  = (float) $row->qty;
            $bad  = $li === $target ? min($fail, $qty) : 0;
            if ($bad > 0) {
                $so = DB::table('purchase_order_line_source')->where('purchase_order_line_idx', $row->purchase_order_line_idx)->value('sales_order_line_idx');
                if ($so) $failed[$so][$row->item_idx] = $bad;
                else $this->free[$row->item_idx] = ($this->free[$row->item_idx] ?? 0) - $bad;
            }
            $this->api(\MesCore\Quality\Controllers\IncomingInspectionController::class, 'complete', [
                'pass_qty' => $qty - $bad, 'fail_qty' => $bad,
                'defects' => $bad > 0 ? [['defect_type_code' => 'MATERIAL', 'qty' => $bad, 'reason' => '소재 표면 찍힘']] : [],
                'inspector_idx' => self::INSPECTOR, 'inspected_at' => Carbon::now()->format('Y-m-d\TH:i'), ...self::inspTime(25),
            ], ['lineIdx' => $li]);
            $this->bump('수입검사');
        }
        return $failed;
    }

    // 생산계획 ( 수주 줄마다 · 지시 예정 기간 )
    private function plan(array $order, Carbon $wd): array {
        $out = [];
        foreach ($order['lines'] as $l) {
            $this->api(\MesCore\Production\Controllers\ProductionPlanController::class, 'save', [
                'sources' => [['sales_order_line_idx' => $l->sales_order_line_idx, 'qty' => (float) $l->qty]],
                'start_date' => $wd->toDateString(), 'end_date' => $wd->copy()->addDays(6)->toDateString(),
            ]);
            $out[$l->sales_order_line_idx] = (int) DB::table('production_plan_source')->where('sales_order_line_idx', $l->sales_order_line_idx)->max('production_plan_idx');
            $this->bump('생산계획');
        }
        return $out;
    }

    // 작업지시서 ( 수주 줄마다 지시 한 줄 · 공정 = 수주 라우팅 )
    private function workOrder(array $order, Carbon $wd, array $plans): array {
        $due = $wd->copy()->addDays(6)->toDateString();
        $lines = [];
        foreach ($order['lines'] as $l) {
            $routing = DB::table('routing')->where('owner_type', 'ORDER_LINE')->where('sales_order_line_idx', $l->sales_order_line_idx)->value('routing_idx');
            $ops = [];
            foreach (DB::table('routing_line')->where('routing_idx', $routing)->orderBy('seq')->get() as $rl) {
                $eq = DB::table('routing_line_equipment')->where('routing_line_idx', $rl->routing_line_idx)->orderBy('priority')->value('equipment_idx');
                $ops[] = ['process_idx' => $rl->process_idx, 'routing_line_idx' => $rl->routing_line_idx, 'equipment_idx' => $eq,
                          'worker_idx' => $eq ? $this->pick(self::OPERATORS) : null,
                          'insp_first' => $rl->insp_first, 'insp_middle' => $rl->insp_middle, 'insp_last' => $rl->insp_last];
            }
            $lines[] = ['source' => 'ORDER', 'item_idx' => $l->item_idx, 'target_qty' => (float) $l->qty, 'routing_idx' => $routing, 'ops' => $ops,
                        'sources' => [['sales_order_line_idx' => $l->sales_order_line_idx, 'qty' => (float) $l->qty]],
                        'production_plan_idx' => ($plans[$l->sales_order_line_idx] ?? null) ?: null];
        }
        $r = $this->api(\MesCore\Production\Controllers\WorkOrderController::class, 'save', [
            'start_date' => $wd->toDateString(), 'due_date' => $due, 'manager_idx' => self::ADMIN, 'lines' => $lines,
        ]);
        $this->bump('작업지시', count($lines));
        $sheet = (int) $r['sheet']['sheet_idx'];
        return DB::table('work_order')->where('sheet_idx', $sheet)->orderBy('work_order_idx')->pluck('work_order_idx')->all();
    }

    private function issueMaterial(int $woIdx): void {
        $lines = [];
        foreach (DB::table('work_order_material')->where('work_order_idx', $woIdx)->get() as $mat) {
            $need = (float) $mat->required_qty - (float) $mat->issued_qty;
            foreach (DB::table('stock_balance')->where('item_idx', $mat->child_item_idx)->where('qty', '>', 0)->orderBy('stock_balance_idx')->get() as $b) {
                if ($need <= 1e-9) break;
                $q = min($need, (float) $b->qty);
                $lines[] = ['work_order_material_idx' => $mat->work_order_material_idx, 'stock_balance_idx' => $b->stock_balance_idx, 'qty' => $q];
                $need -= $q;
            }
        }
        if (!$lines) return;
        $this->api(\MesCore\Production\Controllers\MaterialIssueController::class, 'save', [
            'work_order_idx' => $woIdx, 'occurred_at' => Carbon::now()->format('Y-m-d\TH:i'), 'lines' => $lines,
        ]);
        $this->bump('자재출고');
    }

    // 공정 순서대로 실적 — yield 로 시각을 넘긴다
    private function opsFlow(int $woIdx, Carbon $cursor, array $s): \Generator {
        $wo  = DB::table('work_order')->where('work_order_idx', $woIdx)->first();
        $ops = DB::table('work_order_op')->where('work_order_idx', $woIdx)->orderBy('seq')->get();
        $ct  = (float) (DB::table('item')->where('item_idx', $wo->item_idx)->value('cycle_time_sec') ?: 300);
        $good = (float) $wo->target_qty;
        $t = $cursor->copy();
        foreach ($ops as $op) {
            [$type, $sys] = $this->procType[$op->process_idx];
            if ($sys === 'RM_OUT') {   // 자재 출고 뒤 [완료]
                $this->completeOp($op->work_order_op_idx, null);
                continue;
            }
            if ($type === 'INSPECTION') {
                $t = $this->nextSlot($t, 40);
                yield $t;
                // 앞 공정 실적 LOT 마다 검사 ( 불합격은 첫 LOT 에 )
                $woM  = \MesCore\Production\Models\WorkOrder::find($woIdx);
                $opsM = $woM->ops()->orderBy('seq')->get();
                $lots = app(\MesCore\Production\Services\OpResultService::class)->inspectionLotCandidates($woM, $opsM, $opsM->firstWhere('work_order_op_idx', $op->work_order_op_idx));
                $fail = (float) ($s['insp_fail'] ?? 0);
                $rows = [];
                foreach ($lots as $k => $l) {
                    $f = $k === 0 ? min($fail, (float) $l['left']) : 0;
                    $rows[] = ['lot_idx' => $l['lot_idx'], 'qty' => (float) $l['left'], 'fail_qty' => $f];
                }
                $fail = array_sum(array_column($rows, 'fail_qty'));
                $sum  = array_sum(array_column($rows, 'qty'));
                $this->api(\MesCore\Quality\Controllers\ProcessInspectionController::class, 'complete', [
                    'pass_qty' => $sum - $fail, 'fail_qty' => $fail, 'lots' => $rows, 'inspector_idx' => self::INSPECTOR,
                    'defects' => $fail > 0 ? [['defect_type_code' => 'DIMENSION', 'qty' => $fail, 'reason' => '내경 공차 벗어남']] : [],
                    'inspected_at' => Carbon::now()->format('Y-m-d\TH:i'), ...self::inspTime(35), 'warehouse_idx' => $this->m['warehouses']['WH-02'],
                ], ['opIdx' => $op->work_order_op_idx]);
                $good = $sum - $fail;
                $this->bump('공정검사');
                continue;
            }
            if ($type === 'SUBCON') {
                $t = $this->nextSlot($t, 30);
                yield $t;
                $cand = $this->api(\MesCore\Outsourcing\Controllers\SubconController::class, 'inputCandidates', ['work_order_op_idx' => $op->work_order_op_idx]);
                $r = $this->api(\MesCore\Outsourcing\Controllers\SubconController::class, 'issue', [
                    'work_order_op_idx' => $op->work_order_op_idx, 'partner_idx' => $this->m['subcons'][0], 'qty' => $good,
                    'issued_at' => Carbon::now()->format('Y-m-d\TH:i'), 'inputs' => $this->allInputs($cand),
                ]);
                $this->bump('외주출고');
                $t = self::at(self::workday($t->copy()->addDays(2)), 15, 0);
                yield $t;
                $this->api(\MesCore\Outsourcing\Controllers\SubconController::class, 'receive', [
                    'subcon_issue_idx' => $r['subcon_issue_idx'], 'qty' => $good, 'received_at' => Carbon::now()->format('Y-m-d\TH:i'),
                ]);
                $this->bump('외주입고');
                $this->completeOp($op->work_order_op_idx, null);
                continue;
            }
            // 생산 공정 : 반나절쯤씩 나눠 실적( 다중 LOT 는 더 잘게 ) · 초 · 중 · 종 검사 · 공정 불량( 첫 실적 ) · 끝나면 [완료]
            $opCt  = $type === 'EQUIPMENT' ? $ct : 30;
            $ifl   = $op->insp_first === 'Y';
            $left  = $good;
            $bad   = $type === 'EQUIPMENT' ? (float) ($s['run_defect'] ?? 0) : 0.0;
            $first = true;
            while ($left > 1e-9) {
                $t = $this->nextSlot($t, 10);
                $endOfDay = self::at($t, 17, 30);
                $span = min($t->diffInSeconds($endOfDay), ($s['kind'] === 'multi' ? mt_rand(5, 7) : mt_rand(7, 10)) * 1800 * ($opCt >= 600 ? 2 : 1));   // 오래 걸리는 품목은 하루 단위 ( LOT 가 너무 잘게 쪼개지지 않게 )
                $cap = max(1, floor($span / $opCt));
                $q = min($left, $cap);
                $started = $t->copy();
                if ($ifl && $first) {   // 초물 — 첫 실적 전에
                    yield $t->copy()->addMinutes(15);
                    $this->stage($op, 'FIRST');
                }
                $t = $t->copy()->addSeconds((int) ($q * $opCt));
                yield $t;
                $d = $first ? min($bad, $q - 1) : 0;
                $this->api(\MesCore\Production\Controllers\OpResultController::class, 'addRun', [
                    'work_order_op_idx' => $op->work_order_op_idx, 'qty' => $q - $d, 'equipment_idx' => $op->equipment_idx,
                    'operator_idx' => $op->worker_idx ?: $this->pick(self::OPERATORS), 'started_at' => $started->format('Y-m-d H:i:s'),
                    'worked_at' => $t->format('Y-m-d H:i:s'), 'auto_inputs' => true, 'warehouse_idx' => $this->m['warehouses']['WH-02'],
                    'defects' => $d > 0 ? [['defect_type_code' => $this->pick(['DIMENSION', 'APPEARANCE']), 'qty' => $d, 'reason' => '가공 중 치수 이탈']] : [],
                ]);
                $this->bump('공정실적');
                if ($ifl && $first && $left - $q > 1e-9) {   // 중물 — 다음 날로 넘어갈 때
                    $this->stage($op, 'MIDDLE');
                }
                $left -= $q;
                $good -= $d;
                $first = false;
            }
            if ($ifl) {
                $this->stage($op, 'LAST');
            }
            $t = $t->copy()->addMinutes(5);
            yield $t;
            $this->completeOp($op->work_order_op_idx, $good < (float) $wo->target_qty ? 'ETC' : null);
        }
        // 남은 공정( 검사 공정 자동 완료가 안 된 것 등 ) · 줄 완료
        $t = $t->copy()->addMinutes(10);
        yield $t;
        if (DB::table('work_order')->where('work_order_idx', $woIdx)->value('status') !== 'DONE') {
            foreach (DB::table('work_order_op')->where('work_order_idx', $woIdx)->where('status', '<>', 'DONE')->orderBy('seq')->get() as $o) {
                if ($this->procType[$o->process_idx][0] === 'INSPECTION') {
                    $this->api(\MesCore\Quality\Controllers\ProcessInspectionController::class, 'finish', ['warehouse_idx' => $this->m['warehouses']['WH-02']], ['opIdx' => $o->work_order_op_idx]);
                } else {
                    $this->completeOp($o->work_order_op_idx, 'ETC');
                }
            }
        }
    }

    private function completeOp(int $opIdx, ?string $short): void {
        if (DB::table('work_order_op')->where('work_order_op_idx', $opIdx)->value('status') === 'DONE') return;
        $this->api(\MesCore\Production\Controllers\OpResultController::class, 'complete', [
            'work_order_op_idx' => $opIdx, 'short_reason' => $short, 'warehouse_idx' => $this->m['warehouses']['WH-02'], 'force_issue' => true,
        ]);
    }

    // 검사 시작 · 종료 ( 12-17 ) — 지금 끝난 것으로 · 걸린 분
    private static function inspTime(int $minutes): array {
        return ['started_at' => Carbon::now()->subMinutes($minutes)->format('Y-m-d\TH:i'), 'ended_at' => Carbon::now()->format('Y-m-d\TH:i')];
    }

    private function stage(object $op, string $stage): void {
        $this->api(\MesCore\Quality\Controllers\ProcessInspectionController::class, 'stage', [
            'stage' => $stage, 'result' => 'PASS', 'inspector_idx' => self::INSPECTOR, 'inspected_at' => Carbon::now()->format('Y-m-d\TH:i'), ...self::inspTime(10),
        ], ['opIdx' => $op->work_order_op_idx]);
        $this->bump('초중종');
    }

    // 다음 작업 시각 ( 근무 08:30 ~ 17:30 · 주말 건너뜀 )
    private function nextSlot(Carbon $t, int $gapMin): Carbon {
        $t = $t->copy()->addMinutes($gapMin);
        if ($t->format('H:i') >= '17:00') {
            $t = self::at(self::workday($t->copy()->addDay()), 8, 30);
        } elseif ($t->format('H:i') < '08:30') {
            $t = self::at($t, 8, 30);
        }
        return self::workday($t)->setTime($t->hour, $t->minute);
    }

    private function allInputs(array $cand): array {
        $out = [];
        foreach (($cand['runs'] ?? []) as $c) {
            $qty = (float) $c['qty'] - (float) ($c['linked_qty'] ?? 0);
            if ($qty > 1e-9 && empty($c['blocked'])) {
                $out[] = ['input_type' => 'RUN', 'lot_idx' => $c['lot_idx'], 'qty' => $qty];
            }
        }
        return $out;
    }

    // 출하 ( 수주 줄의 남은 수량 × 비율 · 이 수주로 만든 LOT 만 — 다른 수주 몫은 건드리지 않는다 ) → 출하 번호
    private function shipOrder(array $order, float $ratio = 1.0, ?Carbon $planOnly = null): ?int {
        $svc = app(\MesCore\Shipment\Services\ShipmentService::class);
        $lines = [];
        foreach ($order['lines'] as $l) {
            $shipped = (float) DB::table('shipment_line as sl')->join('shipment as s', 's.shipment_idx', '=', 'sl.shipment_idx')
                ->where('sl.sales_order_line_idx', $l->sales_order_line_idx)->where('s.status', '<>', 'CANCELED')->sum('sl.qty');
            $want = (float) $l->qty - $shipped;
            if ($ratio < 1) $want = floor($want * $ratio / 10) * 10 ?: floor($want * $ratio);
            $need = $want;
            $picks = [];
            foreach ($svc->candidates((int) $l->item_idx, null, (int) $l->sales_order_line_idx) as $c) {
                if ($need <= 1e-9) break;
                if (!$c['own']) continue;
                $q = min($need, (float) $c['available']);
                if ($q <= 0) continue;
                $picks[] = ['lot_idx' => $c['lot_idx'], 'warehouse_idx' => $c['warehouse_idx'], 'qty' => $q];
                $need -= $q;
            }
            $qty = $want - max(0, $need);
            if ($qty <= 0) continue;
            $lines[] = ['sales_order_line_idx' => $l->sales_order_line_idx, 'item_idx' => $l->item_idx, 'qty' => $qty, 'unit_price' => (float) $l->unit_price, 'picks' => $picks];
        }
        if (!$lines) return null;
        $payload = ['partner_idx' => $order['spec']['customer'], 'plan_date' => ($planOnly ?? Carbon::now())->toDateString(), 'manager_name' => $this->pick(['최출하', '정물류']), 'lines' => $lines];
        $ctrl = \MesCore\Shipment\Controllers\ShipmentController::class;
        if ($planOnly) {   // 출하 대기
            $r = $this->api(\MesCore\Shipment\Controllers\ShipmentController::class, 'save', $payload);
            $this->bump('출하대기');
            return (int) $r['shipment']['shipment_idx'];
        }
        if ($svc->directAllowed()) {
            $r = $this->api($ctrl, 'saveAndProcess', $payload + ['shipped_at' => Carbon::now()->format('Y-m-d\TH:i')]);
        } else {
            $r = $this->api($ctrl, 'save', $payload);
            $this->api($ctrl, 'process', ['shipment_idx' => $r['shipment']['shipment_idx'], 'shipped_at' => Carbon::now()->format('Y-m-d\TH:i')]);
        }
        $this->bump('출하');
        return (int) $r['shipment']['shipment_idx'];
    }

    // 클레임 ( 출하 첫 줄 · 1 ~ 3개 )
    private function claim(int $shipmentIdx): void {
        $sl = DB::table('shipment_line')->where('shipment_idx', $shipmentIdx)->orderBy('shipment_line_idx')->first();
        if (!$sl) return;
        $this->api(\MesCore\Shipment\Controllers\ClaimController::class, 'save', [
            'shipment_idx' => $shipmentIdx, 'claim_date' => Carbon::now()->toDateString(), 'remark' => '고객 수입검사에서 발견',
            'lines' => [['shipment_line_idx' => $sl->shipment_line_idx, 'qty' => min((float) $sl->qty, mt_rand(1, 3)),
                'claim_type_code' => $this->pick(['DIMENSION', 'APPEARANCE']), 'content' => $this->pick(['체결부 치수 초과', '표면 긁힘', '버 미제거'])]],
        ]);
        $this->bump('클레임');
    }
}
