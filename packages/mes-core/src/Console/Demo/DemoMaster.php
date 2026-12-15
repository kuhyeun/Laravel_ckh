<?php

namespace MesCore\Console\Demo;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 시연 DB 기준정보 ( 12-15 · mes:demo-build ) — 정밀가공 부품 업체 느낌의 샘플
 *   거래처( 고객 8 · 구매 4 · 외주 2 ) · 창고 3 · 설비 12 ( F1 ~ F8 선반 · H1 ~ H4 MCT ) + 배치도 · 계측기 5
 *   품목 — 완제품 25 · 원자재 12 · 현물수정 4 · 공구 5 · 품목별 거래처( 원자재 주 구매처 )
 *   라우팅 — 공용 틀 3 ( 기본 / 초중종 · 포장 / 외주 ) · 완제품마다 품목 라우팅 ( 가공 공정에 설비 우선순위 )
 *   BOM — 완제품마다 원자재 1 줄
 *   공정 · LOT 규칙 · 검사 기준 · 리드타임은 가져온 DB 것 그대로 ( DemoBuildCommand::COPY ) — 외주 공정의 기본 외주처만 새 외주처로
 *
 *   build() 결과 = 업무 데이터( DemoFlows )가 쓰는 번호 묶음
 */
class DemoMaster {

    private int $by;
    private Carbon $at;
    private array $out = [];

    public function __construct(private Command $cmd) {
        $this->by = (int) (DB::table('account_member')->min('account_idx') ?? 1);
        $this->at = Carbon::today()->subDays(120)->setTime(9, 0);
    }

    public function build(): array {
        $this->partners();
        $this->warehouses();
        $this->equipments();
        $this->gauges();
        $this->items();
        $this->routings();
        $this->boms();
        $this->cmd->line(sprintf('  기준정보 : 거래처 %d · 설비 %d · 완제품 %d · 원자재 %d · 현물수정 %d · 공구 %d',
            count($this->out['customers']) + count($this->out['suppliers']) + count($this->out['subcons']),
            count($this->out['equipments']), count($this->out['products']), count($this->out['raws']),
            count($this->out['repairs']), count($this->out['tools'])));
        return $this->out;
    }

    private function stamp(array $row, int $days = 0): array {
        return $row + ['create_account_idx' => $this->by, 'create_datetime' => $this->at->copy()->addDays($days), 'update_datetime' => $this->at->copy()->addDays($days)];
    }

    // 거래처 ---------------------------------------------------------------
    private function partners(): void {
        $customers = [
            ['(주) 한빛정밀', '경상북도 구미시 산호대로 211', '054-472-1180'],
            ['(주) 대영테크', '대구광역시 달서구 성서공단로 117', '053-583-2201'],
            ['(주) 새솔전자', '경기도 화성시 동탄산단 8길 15', '031-8015-3320'],
            ['(주) 우림오토', '울산광역시 북구 효자로 62', '052-288-4410'],
            ['동진산업(주)', '경상남도 창원시 성산구 공단로 98', '055-262-5507'],
            ['(주) 가람모빌리티', '충청남도 아산시 둔포면 아산밸리로 41', '041-544-6630'],
            ['(주) 청운기계', '대구광역시 북구 노원로 77', '053-381-7712'],
            ['소망정공(주)', '경상북도 경산시 진량읍 공단 3로 24', '053-856-8840'],
        ];
        $suppliers = [
            ['(주) 한결금속', '대구광역시 서구 염색공단로 33', '053-559-1011', '알루미늄 · 스틸 소재'],
            ['(주) 대한소재', '부산광역시 강서구 녹산산업중로 155', '051-831-2022', '알루미늄 소재'],
            ['신일스틸(주)', '경상북도 영천시 금호읍 공단로 7', '054-335-3033', 'SUS · S45C 소재'],
            ['(주) 공구나라', '대구광역시 북구 유통단지로 45', '053-604-4044', '절삭 공구'],
        ];
        $subcons = [
            ['(주) 하나표면처리', '대구광역시 서구 염색공단로 81', '053-557-5055', '아노다이징 · 도금'],
            ['대일열처리(주)', '경상북도 경산시 진량읍 공단 1로 12', '053-853-6066', '열처리'],
        ];
        $ceo = ['김정호', '이상민', '박영수', '최윤희', '정대현', '강민석', '조은영', '윤성준', '장혜진', '임동욱', '한지훈', '오세영', '서준호', '신미경'];
        $n = 0;
        $add = function (array $p, string $code, string $role) use (&$n, $ceo) {
            $idx = DB::table('partner')->insertGetId($this->stamp([
                'partner_code' => $code, 'partner_name' => $p[0], 'address' => $p[1], 'tel' => $p[2],
                'is_customer' => $role === 'C' ? 'Y' : 'N', 'is_supplier' => $role === 'S' ? 'Y' : 'N', 'is_subcon' => $role === 'O' ? 'Y' : 'N',
                'biz_no' => sprintf('%03d-%02d-%05d', 300 + $n * 37 % 600, 10 + $n * 7 % 80, 10000 + $n * 7919 % 89999),
                'ceo_name' => $ceo[$n % count($ceo)], 'is_use' => 'Y', 'remark' => $p[3] ?? null,
            ]));
            DB::table('partner_contact')->insert($this->stamp([
                'partner_idx' => $idx, 'contact_type' => $role === 'C' ? '구매' : '영업', 'contact_name' => $ceo[($n + 5) % count($ceo)],
                'phone' => sprintf('010-%04d-%04d', 2000 + $n * 311 % 7000, 1000 + $n * 523 % 8000), 'sort_order' => 0,
            ]));
            $n++;
            return $idx;
        };
        foreach ($customers as $i => $p) {
            $idx = $add($p, sprintf('CU-%04d', $i + 1), 'C');
            $this->out['customers'][] = $idx;
            if ($i < 3) {   // 큰 고객사는 납품처 ( 공장 ) 하나 더
                DB::table('partner_site')->insert($this->stamp(['partner_idx' => $idx, 'site_name' => '제2공장', 'address' => $p[1] . ' 제2공장', 'sort_order' => 0]));
            }
        }
        foreach ($suppliers as $i => $p) {
            $this->out['suppliers'][] = $add($p, sprintf('SU-%04d', $i + 1), 'S');
        }
        foreach ($subcons as $i => $p) {
            $this->out['subcons'][] = $add($p, sprintf('SC-%04d', $i + 1), 'O');
        }
        // 외주 공정의 기본 외주처 = 표면처리 업체
        DB::table('process')->where('process_type', 'SUBCON')->update(['default_partner_idx' => $this->out['subcons'][0]]);
    }

    // 창고 · 설비 · 계측기 ----------------------------------------------------
    private function warehouses(): void {
        foreach ([['WH-01', '자재 창고'], ['WH-02', '제품 창고'], ['WH-03', '공구 창고']] as $i => [$code, $name]) {
            $this->out['warehouses'][$code] = DB::table('warehouse')->insertGetId($this->stamp(['warehouse_code' => $code, 'warehouse_name' => $name, 'sort_order' => $i, 'is_use' => 'Y']));
        }
    }

    private function equipments(): void {
        $list = [];
        for ($i = 1; $i <= 8; $i++) {
            $list[] = ["F{$i}", 'CNC 선반', $i <= 4 ? 'WEEKLY' : 'MONTHLY'];
        }
        for ($i = 1; $i <= 4; $i++) {
            $list[] = ["H{$i}", 'MCT', 'WEEKLY'];
        }
        foreach ($list as $k => [$name, $kind, $cycle]) {
            $idx = DB::table('equipment')->insertGetId($this->stamp([
                'equipment_code' => sprintf('EQ-%03d', $k + 1), 'equipment_name' => $name, 'line_code' => $kind,
                'purchase_date' => Carbon::today()->subYears(2 + $k % 5)->subDays($k * 23)->toDateString(), 'purchase_cost' => $kind === 'MCT' ? 185000000 : 92000000,
                'check_cycle' => $cycle, 'check_base' => $cycle === 'WEEKLY' ? (string) (1 + $k % 5) : '1', 'is_use' => 'Y', 'remark' => $kind,
            ]));
            $this->out['equipments'][$name] = $idx;
        }
        // 가공 공정 ↔ 설비 ( 공정 설비 — 첫 설비가 기본 )
        $mps = $this->processIdx('MPS');
        $k = 0;
        foreach ($this->out['equipments'] as $idx) {
            DB::table('process_equipment')->insert($this->stamp(['process_idx' => $mps, 'equipment_idx' => $idx, 'is_default' => $k === 0 ? 'Y' : 'N', 'setup_loss' => 0, 'sort_order' => $k++]));
        }
        // 배치도 ( 1600 × 900 ) — 위 줄 F1 ~ F4 · H1 H2 / 통로 / 아래 줄 F5 ~ F8 · H3 H4
        $rows = [['F1', 'F2', 'F3', 'F4', 'H1', 'H2'], ['F5', 'F6', 'F7', 'F8', 'H3', 'H4']];
        $sort = 0;
        DB::table('equipment_layout')->insert(['kind' => 'ZONE', 'label' => '통로', 'x' => 0, 'y' => 430, 'w' => 1600, 'h' => 40, 'sort_order' => $sort++, 'create_account_idx' => $this->by, 'create_datetime' => $this->at]);
        DB::table('equipment_layout')->insert(['kind' => 'ZONE', 'label' => '자재 대기', 'x' => 1420, 'y' => 20, 'w' => 160, 'h' => 390, 'sort_order' => $sort++, 'create_account_idx' => $this->by, 'create_datetime' => $this->at]);
        DB::table('equipment_layout')->insert(['kind' => 'ZONE', 'label' => '검사실', 'x' => 1420, 'y' => 490, 'w' => 160, 'h' => 390, 'sort_order' => $sort++, 'create_account_idx' => $this->by, 'create_datetime' => $this->at]);
        foreach ($rows as $r => $names) {
            foreach ($names as $c => $name) {
                $wide = str_starts_with($name, 'H');
                DB::table('equipment_layout')->insert([
                    'kind' => 'EQUIP', 'equipment_idx' => $this->out['equipments'][$name],
                    'x' => 20 + $c * 230, 'y' => $r === 0 ? 40 : 500, 'w' => 210, 'h' => $wide ? 360 : 330,
                    'sort_order' => $sort++, 'create_account_idx' => $this->by, 'create_datetime' => $this->at,
                ]);
            }
        }
    }

    private function gauges(): void {
        $list = [['디지털 버니어캘리퍼스', '0 ~ 150mm', '0.01mm', 'Mitutoyo'], ['외측 마이크로미터', '0 ~ 25mm', '0.001mm', 'Mitutoyo'],
                 ['하이트 게이지', '0 ~ 300mm', '0.01mm', 'Mitutoyo'], ['핀 게이지 세트', 'Ø1 ~ Ø10', '0.001mm', 'Eisen'], ['3차원 측정기', '700 × 1000 × 600', '0.002mm', 'Zeiss']];
        foreach ($list as $i => [$name, $range, $acc, $maker]) {
            DB::table('gauge')->insert($this->stamp([
                'gauge_no' => sprintf('GA-%04d', $i + 1), 'gauge_name' => $name, 'maker' => $maker, 'measure_range' => $range, 'accuracy' => $acc,
                'location' => $i === 4 ? '검사실' : '현장', 'purchase_date' => Carbon::today()->subYears(1 + $i)->toDateString(),
                'check_cycle' => $i === 4 ? 'YEARLY' : 'MONTHLY', 'check_base' => '1', 'is_use' => 'Y',
            ]));
        }
    }

    // 품목 -----------------------------------------------------------------
    private function items(): void {
        $base = ['is_use' => 'Y', 'serial_use' => 'N', 'spec_unit' => 'EA', 'spec_key' => '', 'spec_dim' => 1,
                 'safety_stock' => 0, 'order_cycle_days' => 0, 'moq' => 0, 'unit_round' => 0, 'cycle_time_sec' => 0,
                 'std_sale_price' => 0, 'std_buy_price' => 0, 'std_subcon_price' => 0];
        $mk = fn (array $r) => $r + $base;   // 앞 값이 이긴다

        // 원자재 12 — 블록 소재 ( 규격 · 재질 · 단가 )
        $raws = [
            ['원소재', '100x70x20', 'AL6061', 5200], ['원소재', '100x70x30', 'AL6061', 6900], ['원소재', '100x60x30', 'AL6061', 6100],
            ['원소재', '120x80x25', 'AL7075', 11800], ['원소재', '150x100x40', 'AL6061', 14300], ['원소재', 'Ø40x120', 'SUS304', 9800],
            ['원소재', 'Ø30x80', 'S45C', 4300], ['원소재', 'Ø50x150', 'S45C', 8700], ['열처리 소재', '100x70x30', 'SCM440', 13900],
            ['열처리 소재', 'Ø40x100', 'SKD11', 17600], ['원소재', '200x150x20', 'AL6061', 18200], ['원소재', '80x80x50', 'SUS304', 15400],
        ];
        foreach ($raws as $i => [$name, $spec, $mat, $price]) {
            $idx = DB::table('item')->insertGetId($this->stamp($mk([
                'item_code' => sprintf('R92-7529L99%05d-%02d', 1 + intdiv($i, 4), $i % 4 + 1), 'item_name' => $name,
                'item_type' => 'MATERIAL', 'item_kind' => 'RAW', 'procure_type' => 'BUY', 'is_sale' => 'N',
                'spec' => $spec, 'spec_key' => strtoupper($spec), 'material' => $mat, 'std_buy_price' => $price,
                'safety_stock' => $i < 4 ? 20 : 0, 'moq' => $i < 6 ? 10 : 0,
            ]), 1));
            $this->out['raws'][] = $idx;
            // 주 구매처 ( 알루미늄 = 한결 / 대한 번갈아 · 스틸 = 신일 )
            $sup = str_starts_with($mat, 'AL') ? $this->out['suppliers'][$i % 2] : $this->out['suppliers'][2];
            DB::table('item_partner')->insert($this->stamp(['item_idx' => $idx, 'partner_idx' => $sup, 'is_main' => 'Y', 'unit_price' => $price, 'sort_order' => 0]));
        }

        // 완제품 25 — 이름 · 코드 · 단가 · 사이클타임 · 원자재 번호 · 라우팅 종류( B 기본 / P 초중종 + 포장 / S 외주 )
        $products = [
            ['BASE HOUSING', 'AAM0897A-KAA-R1', 38500, 780, 1, 'B'], ['LATCH 전면', 'AAT0909A-KAA-R1', 21800, 540, 0, 'P'],
            ['LATCH 후면', 'AAT0910A-KAA-R1', 21800, 540, 0, 'P'], ['ADAPTER', '961S210210-8C-JA', 17400, 420, 6, 'B'],
            ['LEVER', 'VENCE-RDMS-05-R1', 26300, 660, 3, 'S'], ['BRACKET LH', 'ABK1120A-KAA-R2', 15900, 480, 2, 'B'],
            ['BRACKET RH', 'ABK1121A-KAA-R2', 15900, 480, 2, 'B'], ['COVER', 'ACV0451B-KAA-R1', 33200, 900, 4, 'S'],
            ['SHAFT', 'ASH0233A-KAB-R3', 12700, 360, 7, 'P'], ['BUSHING', 'ABU0118A-KAB-R1', 6800, 240, 6, 'B'],
            ['FLANGE', 'AFL0640A-KAA-R1', 29400, 720, 11, 'S'], ['HOLDER', 'AHD0372A-KAC-R1', 18800, 510, 0, 'B'],
            ['GUIDE PLATE', 'AGP0815A-KAA-R2', 24100, 600, 10, 'P'], ['BLOCK', 'ABL0507A-KAA-R1', 19700, 480, 1, 'B'],
            ['PIN', 'APN0099A-KAB-R1', 3900, 150, 6, 'B'], ['KNOB', '663FBGA-KNOB', 8600, 300, 7, 'P'],
            ['CLAMP', 'ACL0726A-KAA-R1', 27600, 690, 8, 'S'], ['HINGE', 'AHG0311A-KAA-R1', 14200, 420, 2, 'B'],
            ['SPACER', 'ASP0045A-KAB-R2', 4800, 180, 5, 'B'], ['MOUNT', 'AMT0988A-KAA-R1', 31500, 840, 4, 'S'],
            ['CAP', '663FBGA-CAP', 7300, 270, 6, 'P'], ['HUB', 'AHB0560A-KAC-R1', 35900, 960, 9, 'S'],
            ['ARM', 'AAR0477A-KAA-R1', 22600, 570, 3, 'B'], ['STOPPER', 'AST0134A-KAB-R1', 5600, 210, 7, 'B'],
            ['상하부 지그 전면', 'PD-0001', 128000, 1800, 11, 'P'],
        ];
        foreach ($products as $i => [$name, $code, $price, $ct, $raw, $route]) {
            $idx = DB::table('item')->insertGetId($this->stamp($mk([
                'item_code' => $code, 'item_name' => $name, 'item_type' => 'PRODUCT', 'item_kind' => 'FINISHED',
                'procure_type' => 'NONE', 'is_sale' => 'Y', 'std_sale_price' => $price, 'cycle_time_sec' => $ct,
                'std_subcon_price' => $route === 'S' ? round($price * 0.12, -2) : 0,
                'pack_qty' => $price < 10000 ? 100 : ($price < 30000 ? 50 : 20),
            ]), 2));
            $this->out['products'][] = ['idx' => $idx, 'name' => $name, 'code' => $code, 'price' => $price, 'ct' => $ct, 'raw' => $this->out['raws'][$raw], 'route' => $route,
                                        'bom_qty' => in_array($name, ['PIN', 'SPACER', 'BUSHING'], true) ? 0.25 : 1];
        }

        // 현물수정 품목 4 ( 고객이 보낸 현물을 다시 가공 — 기본 품목 + -RP )
        foreach ([0, 3, 7, 16] as $k) {
            $p = $this->out['products'][$k];
            $this->out['repairs'][$p['idx']] = DB::table('item')->insertGetId($this->stamp($mk([
                'item_code' => $p['code'] . '-RP', 'item_name' => $p['name'], 'item_type' => 'PRODUCT', 'item_kind' => 'REPAIR',
                'base_item_idx' => $p['idx'], 'procure_type' => 'NONE', 'is_sale' => 'N', 'remark' => "현물품 ( {$p['code']} · 자동 생성 )",
            ]), 3));
        }

        // 공구 5 ( 공구 창고 · 설비 )
        $tools = [['엔드밀 Ø6 4날', 'CUTTING', 'H1', 28000], ['엔드밀 Ø10 4날', 'CUTTING', 'H2', 41000], ['드릴 Ø3.2', 'CUTTING', 'F1', 9500],
                  ['탭 M4', 'CUTTING', 'F2', 12500], ['선삭 인서트 CNMG120408', 'CUTTING', 'F3', 7800]];
        foreach ($tools as $i => [$name, $group, $eq, $price]) {
            $idx = DB::table('item')->insertGetId($this->stamp($mk([
                'item_code' => sprintf('TL-%04d', $i + 1), 'item_name' => $name, 'item_type' => 'TOOL', 'item_kind' => 'TOOL',
                'procure_type' => 'BUY', 'is_sale' => 'N', 'std_buy_price' => $price, 'safety_stock' => 5,
            ]), 3));
            DB::table('tool_info')->insert($this->stamp(['item_idx' => $idx, 'tool_group' => $group, 'equipment_idx' => $this->out['equipments'][$eq], 'location' => '공구 창고']));
            DB::table('item_partner')->insert($this->stamp(['item_idx' => $idx, 'partner_idx' => $this->out['suppliers'][3], 'is_main' => 'Y', 'unit_price' => $price, 'sort_order' => 0]));
            $this->out['tools'][] = $idx;
        }
    }

    // 라우팅 ----------------------------------------------------------------
    private function processIdx(string $code): int {
        return (int) DB::table('process')->where('process_code', $code)->value('process_idx');
    }

    private function routings(): void {
        $rm   = (int) DB::table('process')->where('system_key', 'RM_OUT')->value('process_idx');
        $insp = (int) DB::table('process')->where('system_key', 'INSPECT')->value('process_idx');
        $mps  = $this->processIdx('MPS');
        $ifl  = $this->processIdx('ISNP-1');
        $pak  = $this->processIdx('PAK');
        $ops  = $this->processIdx('OPS');
        $kinds = [
            'B' => ['RT-01', '기본 공정', [$rm, $mps, $insp]],
            'P' => ['RT-02', '초중종 검사 · 포장', [$rm, $mps, $insp, $pak]],   // 가공 공정에 초 · 중 · 종 검사
            'S' => ['RT-03', '외주 표면처리', [$rm, $mps, $ops, $insp]],
        ];
        // 설비 묶음 ( 우선순위 순 ) — 선반 품목 / MCT 품목
        $lathe = array_values(array_filter($this->out['equipments'], fn ($k) => str_starts_with($k, 'F'), ARRAY_FILTER_USE_KEY));
        $mct   = array_values(array_filter($this->out['equipments'], fn ($k) => str_starts_with($k, 'H'), ARRAY_FILTER_USE_KEY));

        $templateLines = [];
        foreach ($kinds as $key => [$code, $name, $procs]) {
            $tIdx = DB::table('routing')->insertGetId($this->stamp(['owner_type' => 'TEMPLATE', 'routing_code' => $code, 'routing_name' => $name, 'is_default' => 'N', 'is_use' => 'Y'], 2));
            foreach ($procs as $s => $p) {
                $templateLines[$key][$s] = DB::table('routing_line')->insertGetId($this->stamp($this->lineRow($tIdx, $s + 1, $p, $p === $mps ? 600 : 0), 2));
            }
            $this->out['templates'][$key] = $tIdx;
        }

        foreach ($this->out['products'] as $i => &$p) {
            [, , $procs] = $kinds[$p['route']];
            $rIdx = DB::table('routing')->insertGetId($this->stamp([
                'owner_type' => 'ITEM', 'item_idx' => $p['idx'], 'base_routing_idx' => $this->out['templates'][$p['route']],
                'routing_code' => 'IT-' . $p['idx'], 'routing_name' => $p['name'], 'is_default' => 'N', 'is_use' => 'Y',
            ], 2));
            // 설비 : 큰 품목( 사이클 600 초 이상 )은 MCT · 나머지는 선반 — 3대씩 돌려 가며 우선순위
            $pool = $p['ct'] >= 600 ? $mct : $lathe;
            $eqs = [];
            for ($k = 0; $k < 3; $k++) {
                $eqs[] = $pool[($i + $k) % count($pool)];
            }
            foreach ($procs as $s => $proc) {
                $ifl3 = $proc === $mps && $p['route'] === 'P';
                $lineIdx = DB::table('routing_line')->insertGetId($this->stamp(array_merge($this->lineRow($rIdx, $s + 1, $proc, $proc === $mps ? $p['ct'] : 0), [
                    'source_routing_line_idx' => $templateLines[$p['route']][$s],
                    'insp_first' => $ifl3 ? 'Y' : 'N', 'insp_middle' => $ifl3 ? 'Y' : 'N', 'insp_last' => $ifl3 ? 'Y' : 'N',
                ]), 2));
                if ($proc === $mps) {
                    foreach ($eqs as $pr => $eq) {
                        DB::table('routing_line_equipment')->insert(['routing_line_idx' => $lineIdx, 'equipment_idx' => $eq, 'priority' => $pr + 1]);
                    }
                }
            }
            DB::table('item')->where('item_idx', $p['idx'])->update(['routing_idx' => $rIdx]);
            $p['routing'] = $rIdx;
            $p['equipments'] = $eqs;
        }
        unset($p);
    }

    private function lineRow(int $routingIdx, int $seq, int $processIdx, float $ct): array {
        return ['routing_idx' => $routingIdx, 'seq' => $seq, 'process_idx' => $processIdx, 'cycle_time_sec' => $ct,
                'insp_first' => 'N', 'insp_middle' => 'N', 'insp_last' => 'N', 'pre_approve_min' => 0, 'pre_approved_by_design' => 'N'];
    }

    // BOM ------------------------------------------------------------------
    private function boms(): void {
        foreach ($this->out['products'] as $p) {
            $bIdx = DB::table('bom')->insertGetId($this->stamp([
                'owner_type' => 'ITEM', 'item_idx' => $p['idx'], 'version' => 'V1', 'is_active' => 'Y', 'activated_at' => $this->at->copy()->addDays(2),
            ], 2));
            DB::table('bom_line')->insert($this->stamp(['bom_idx' => $bIdx, 'seq' => 1, 'child_item_idx' => $p['raw'], 'qty' => $p['bom_qty']], 2));
        }
    }
}
