<?php

namespace MesCore\Console\Demo;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 시연 DB 기준정보 ( 12-15 · mes:demo-build ) — 정밀가공 부품 업체 느낌의 샘플
 *   품번 · 품명 · 거래처 · 사용자 이름은 모두 가상 ( 12-16 · 실제 품번 · 실명을 넣지 않는다 ) — 거래처는 「( 예시 )」 · 전화 · 사업자번호는 없는 번호
 *   거래처( 고객 8 · 구매 5 · 외주 2 ) · 창고 3 · 설비 12 ( F1 ~ F8 선반 · H1 ~ H4 MCT ) + 배치도 · 계측기 5
 *   품목 — 완제품 25 · 원자재 12 · 부자재 4 · 현물수정 4 · 공구 5 · 품목별 거래처( 원자재 주 구매처 )
 *   라우팅 — 공용 틀 3 ( 기본 / 초중종 · 포장 / 외주 ) · 완제품마다 품목 라우팅 ( 가공 공정에 설비 우선순위 )
 *   BOM — 완제품마다 원자재 1 + 부자재 0 ~ 2 ( 자재 LOT 가 여러 갈래로 이어지게 )
 *   재고로 사 두는 자재 = out['stock'] ( 품목 → 한 번에 사는 양 ) — LOT 하나가 여러 수주로 퍼진다
 *   공정 · LOT 규칙 · 검사 기준 · 리드타임은 가져온 DB 것 그대로 ( DemoBuildCommand::COPY ) — 외주 공정의 기본 외주처만 새 외주처로
 *
 *   build() 결과 = 업무 데이터( DemoFlows )가 쓰는 번호 묶음
 */
class DemoMaster {

    // 시연 DB 에서만 쓰는 사용자 이름 ( 로그인 아이디 · 비밀번호는 가져온 그대로 )
    public const USERS = ['user1' => '윤보람', 'user2' => '김하늘', 'user3' => '이바다', 'user4' => '박가람', 'user5' => '정나래'];

    private int $by;
    private Carbon $at;
    private array $out = [];

    public function __construct(private Command $cmd) {
        $this->by = (int) (DB::table('account_member')->min('account_idx') ?? 1);
        $this->at = Carbon::today()->subDays(120)->setTime(9, 0);
    }

    public function build(): array {
        $this->people();
        $this->partners();
        $this->warehouses();
        $this->equipments();
        $this->gauges();
        $this->items();
        $this->routings();
        $this->boms();
        $this->cmd->line(sprintf('  기준정보 : 거래처 %d · 설비 %d · 완제품 %d · 원자재 %d · 현물수정 %d · 공구 %d',
            count($this->out['customers']) + count($this->out['suppliers']) + count($this->out['subcons']),
            count($this->out['equipments']), count($this->out['products']), count($this->out['raws']) + count($this->out['subs']),
            count($this->out['repairs']), count($this->out['tools'])));
        return $this->out;
    }

    private function stamp(array $row, int $days = 0): array {
        return $row + ['create_account_idx' => $this->by, 'create_datetime' => $this->at->copy()->addDays($days), 'update_datetime' => $this->at->copy()->addDays($days)];
    }

    // 사용자 · 공지 ( 가져온 실명 · 시험 글을 가상으로 ) -------------------------------
    private function people(): void {
        $gone = DB::table('account_member')->where('user_id', 'like', '%#del%')->pluck('account_idx')->all();
        foreach (['account_menu_permission', 'user_grid_setting', 'notification_pref', 'account_member'] as $t) {
            DB::table($t)->whereIn('account_idx', $gone)->delete();
        }
        foreach (self::USERS as $id => $name) {
            DB::table('account_member')->where('user_id', $id)->update(['user_name' => $name]);
        }
        DB::table('account_member')->whereNotIn('user_id', array_merge(['system', 'admin'], array_keys(self::USERS)))
            ->update(['user_name' => DB::raw("CONCAT('사용자 ', account_idx)")]);
        DB::table('notice')->delete();
        foreach (['안전제일! 작업 전 보호구 착용 필수입니다.', '정기 안전교육은 매주 금요일 14시에 진행됩니다.', '품질 이상 발생 시 즉시 반장에게 보고 바랍니다.'] as $i => $text) {
            DB::table('notice')->insert(['content' => $text, 'sort_order' => $i, 'is_use' => 'Y', 'is_urgent' => 'N', 'create_account_idx' => $this->by, 'create_datetime' => $this->at]);
        }
    }

    // 거래처 ---------------------------------------------------------------
    private function partners(): void {
        $customers = ['가온테크', '나래정밀', '다솜전자', '라온오토', '마루산업', '바름모빌리티', '새봄기계', '아라정공'];
        $suppliers = [['온누리금속', '알루미늄 · 스틸 소재'], ['해오름소재', '알루미늄 소재'], ['참빛스틸', 'SUS · S45C 소재'], ['두루공구', '절삭 공구'], ['모아부품', '볼트 · 너트 · 포장재']];
        $subcons   = [['고운표면처리', '아노다이징 · 도금'], ['단단열처리', '열처리']];
        $k = 0;
        $row = function (string $name, ?string $remark = null) use (&$k) {   // 없는 주소 · 전화번호
            $k++;
            return ["{$name}(예시)", "예시시 견본구 샘플로 {$k}", sprintf('000-0000-%04d', $k), $remark];
        };
        $customers = array_map(fn ($n) => $row($n), $customers);
        $suppliers = array_map(fn ($x) => $row(...$x), $suppliers);
        $subcons   = array_map(fn ($x) => $row(...$x), $subcons);
        $ceo = ['김예시', '이견본', '박보기', '최샘플', '정가상', '강시연', '조연습', '윤표본'];
        $n = 0;
        $add = function (array $p, string $code, string $role) use (&$n, $ceo) {
            $idx = DB::table('partner')->insertGetId($this->stamp([
                'partner_code' => $code, 'partner_name' => $p[0], 'address' => $p[1], 'tel' => $p[2],
                'is_customer' => $role === 'C' ? 'Y' : 'N', 'is_supplier' => $role === 'S' ? 'Y' : 'N', 'is_subcon' => $role === 'O' ? 'Y' : 'N',
                'biz_no' => sprintf('000-00-%05d', $n + 1),
                'ceo_name' => $ceo[$n % count($ceo)], 'is_use' => 'Y', 'remark' => $p[3] ?? null,
            ]));
            DB::table('partner_contact')->insert($this->stamp([
                'partner_idx' => $idx, 'contact_type' => $role === 'C' ? '구매' : '영업', 'contact_name' => $ceo[($n + 3) % count($ceo)],
                'phone' => sprintf('010-0000-%04d', $n + 1), 'sort_order' => 0,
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
            ['알루미늄 블록', '100x70x20', 'AL6061', 5200], ['알루미늄 블록', '100x70x30', 'AL6061', 6900], ['알루미늄 블록', '100x60x30', 'AL6061', 6100],
            ['알루미늄 블록', '120x80x25', 'AL7075', 11800], ['알루미늄 블록', '150x100x40', 'AL6061', 14300], ['SUS 환봉', 'Ø40x120', 'SUS304', 9800],
            ['탄소강 환봉', 'Ø30x80', 'S45C', 4300], ['탄소강 환봉', 'Ø50x150', 'S45C', 8700], ['합금강 블록', '100x70x30', 'SCM440', 13900],
            ['공구강 환봉', 'Ø40x100', 'SKD11', 17600], ['알루미늄 판재', '200x150x20', 'AL6061', 18200], ['SUS 블록', '80x80x50', 'SUS304', 15400],
        ];
        foreach ($raws as $i => [$name, $spec, $mat, $price]) {
            $idx = DB::table('item')->insertGetId($this->stamp($mk([
                'item_code' => sprintf('RM-%04d', 1001 + $i), 'item_name' => $name,
                'item_type' => 'MATERIAL', 'item_kind' => 'RAW', 'procure_type' => 'BUY', 'is_sale' => 'N',
                'spec' => $spec, 'spec_key' => strtoupper($spec), 'material' => $mat, 'std_buy_price' => $price,
                'safety_stock' => $i < 4 ? 20 : 0, 'moq' => $i < 6 ? 10 : 0,
            ]), 1));
            $this->out['raws'][] = $idx;
            // 주 구매처 ( 알루미늄 = 한결 / 대한 번갈아 · 스틸 = 신일 )
            $sup = str_starts_with($mat, 'AL') ? $this->out['suppliers'][$i % 2] : $this->out['suppliers'][2];
            DB::table('item_partner')->insert($this->stamp(['item_idx' => $idx, 'partner_idx' => $sup, 'is_main' => 'Y', 'unit_price' => $price, 'sort_order' => 0]));
        }

        // 부자재 4 ( 볼트 · 너트 · 포장재 — 재고로 사 둔다 )
        $subs = [['육각 볼트', 'M4x12', 60], ['육각 볼트', 'M6x20', 90], ['인서트 너트', 'M5', 120], ['완충 패드', '80x80', 150]];
        foreach ($subs as $i => [$name, $spec, $price]) {
            $idx = DB::table('item')->insertGetId($this->stamp($mk([
                'item_code' => sprintf('SM-%04d', 2001 + $i), 'item_name' => $name, 'item_type' => 'MATERIAL', 'item_kind' => 'RAW', 'procure_type' => 'BUY', 'is_sale' => 'N',
                'spec' => $spec, 'spec_key' => strtoupper($spec), 'std_buy_price' => $price, 'safety_stock' => 200, 'moq' => 500,
            ]), 1));
            $this->out['subs'][] = $idx;
            DB::table('item_partner')->insert($this->stamp(['item_idx' => $idx, 'partner_idx' => $this->out['suppliers'][4], 'is_main' => 'Y', 'unit_price' => $price, 'sort_order' => 0]));
        }
        // 재고로 사 두는 자재 — 여러 완제품이 같이 쓰는 원자재 5 + 부자재
        foreach ([0, 1, 2, 6, 7] as $k) $this->out['stock'][$this->out['raws'][$k]] = 240;
        foreach ($this->out['subs'] as $idx) $this->out['stock'][$idx] = 1200;

        // 완제품 25 — 이름 · 코드 · 단가 · 사이클타임 · 원자재 번호 · 라우팅 종류( B 기본 / P 초중종 + 포장 / S 외주 ) · 부자재 [ 번호 → 개당 수량 ]
        $products = [
            ['모터 하우징', 'MH-1001', 38500, 780, 1, 'B', [1 => 2]], ['도어 래치 A', 'DL-1002', 21800, 540, 0, 'P', [3 => 1, 0 => 2]],
            ['도어 래치 B', 'DL-1003', 21800, 540, 0, 'P', [3 => 1, 0 => 2]], ['연결 어댑터', 'CA-1004', 17400, 420, 6, 'B', []],
            ['조작 레버', 'OL-1005', 26300, 660, 3, 'S', [2 => 2, 3 => 1]], ['좌측 브래킷', 'BK-1006', 15900, 480, 2, 'B', []],
            ['우측 브래킷', 'BK-1007', 15900, 480, 2, 'B', [1 => 2]], ['상부 커버', 'UC-1008', 33200, 900, 4, 'S', [2 => 2, 3 => 1]],
            ['구동 샤프트', 'DS-1009', 12700, 360, 7, 'P', [3 => 1, 0 => 2]], ['소형 부싱', 'SB-1010', 6800, 240, 6, 'B', []],
            ['연결 플랜지', 'CF-1011', 29400, 720, 11, 'S', [2 => 2, 3 => 1]], ['센서 홀더', 'SH-1012', 18800, 510, 0, 'B', []],
            ['가이드 플레이트', 'GP-1013', 24100, 600, 10, 'P', [3 => 1, 0 => 2]], ['고정 블록', 'FB-1014', 19700, 480, 1, 'B', []],
            ['위치 핀', 'LP-1015', 3900, 150, 6, 'B', [1 => 2]], ['회전 노브', 'RN-1016', 8600, 300, 7, 'P', [3 => 1, 0 => 2]],
            ['고정 클램프', 'FC-1017', 27600, 690, 8, 'S', [2 => 2, 3 => 1]], ['커버 힌지', 'CH-1018', 14200, 420, 2, 'B', []],
            ['간격 스페이서', 'GS-1019', 4800, 180, 5, 'B', [1 => 2]], ['모터 마운트', 'MM-1020', 31500, 840, 4, 'S', [2 => 2, 3 => 1]],
            ['보호 캡', 'PC-1021', 7300, 270, 6, 'P', [3 => 1, 0 => 2]], ['회전 허브', 'RH-1022', 35900, 960, 9, 'S', [2 => 2, 3 => 1]],
            ['지지 암', 'SA-1023', 22600, 570, 3, 'B', [1 => 2]], ['이송 스토퍼', 'TS-1024', 5600, 210, 7, 'B', []],
            ['조립 지그', 'AJ-1025', 128000, 1800, 11, 'P', [3 => 1, 0 => 2]],
        ];
        foreach ($products as $i => [$name, $code, $price, $ct, $raw, $route, $sub]) {
            $idx = DB::table('item')->insertGetId($this->stamp($mk([
                'item_code' => $code, 'item_name' => $name, 'item_type' => 'PRODUCT', 'item_kind' => 'FINISHED',
                'procure_type' => 'NONE', 'is_sale' => 'Y', 'std_sale_price' => $price, 'cycle_time_sec' => $ct,
                'std_subcon_price' => $route === 'S' ? round($price * 0.12, -2) : 0,
                'pack_qty' => $price < 10000 ? 100 : ($price < 30000 ? 50 : 20),
            ]), 2));
            $this->out['products'][] = ['idx' => $idx, 'name' => $name, 'code' => $code, 'price' => $price, 'ct' => $ct, 'raw' => $this->out['raws'][$raw], 'route' => $route,
                                        'bom_qty' => in_array($code, ['LP-1015', 'GS-1019', 'SB-1010'], true) ? 0.25 : 1,
                                        'subs' => array_map(fn ($k) => [$this->out['subs'][$k], $sub[$k]], array_keys($sub))];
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
            foreach ($p['subs'] as $k => [$sub, $qty]) {
                DB::table('bom_line')->insert($this->stamp(['bom_idx' => $bIdx, 'seq' => $k + 2, 'child_item_idx' => $sub, 'qty' => $qty], 2));
            }
        }
    }
}
