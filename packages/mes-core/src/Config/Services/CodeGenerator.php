<?php

namespace MesCore\Config\Services;

use Illuminate\Support\Facades\DB;

/**
 * 품번 · 거래처코드 자동 생성 ( 11-11 회의 '거래처, 품목 코드 자동생성 / 필수값 제거' · 11-12 )
 *   등록 화면에서 코드를 비우고 저장하면 머리글자 + 일련번호 4자리 ( 예 : MT-0001 · PD-0012 · CU-0003 )
 *   · 품목   : 자재 MT · 반제품 SM · 그 밖의 제품 PD
 *   · 거래처 : 고객사 CU · ( 고객사가 아니면 ) 구매처 SU · 외주처 SC · 모두 아니면 PT
 *   번호 = 같은 머리글자의 "머리글자-숫자" 코드 중 가장 큰 숫자 + 1 ( 손으로 넣은 MT-02 가 있으면 MT-0003 부터 ) · 이미 있는 코드는 건너뛴다
 *   직접 넣은 코드는 그대로 쓴다 · 수정 화면은 지금처럼 코드 필수
 *   엑셀 일괄 등록 ( 11-30 ) : 신규 행의 코드를 비우면 여기서 매긴다 — $reserved = 같은 파일에서 이미 쓴 코드( 손으로 넣은 것 · 앞 행에 매긴 것 )
 *     → 아직 DB 에 없어도 겹치지 않게 그 번호도 세고 건너뛴다
 */
class CodeGenerator {

    private const DIGITS = 4;

    public static function item(?string $type, ?string $kind, array $reserved = []): string {
        $prefix = $type === 'MATERIAL' ? 'MT' : ($type === 'SET' ? 'ST' : ($type === 'TOOL' ? 'TL' : ($kind === 'SEMI' ? 'SM' : 'PD')));   // 세트 ST ( 11-27 ) · 공구 TL ( 11-30 )
        return self::next('item', 'item_code', $prefix, $reserved);
    }

    // 계측기 관리번호 GA-0001 ( 12-01 )
    public static function gauge(): string {
        return self::next('gauge', 'gauge_no', 'GA');
    }

    // 공정코드 PR-01 ( 12-02 · 공정은 수가 적어 2 자리 — 99 를 넘으면 PR-100 ) · PD 는 제품 품번이라 PR
    public static function process(): string {
        return self::next('process', 'process_code', 'PR', [], 2);
    }

    // 설비코드 EQ-001 ( 12-03 · 지금 쓰는 코드와 같이 3 자리 — 999 를 넘으면 EQ-1000 )
    public static function equipment(): string {
        return self::next('equipment', 'equipment_code', 'EQ', [], 3);
    }

    // 창고코드 WH-01 ( 12-03 · 지금 코드 WH-01 과 같이 2 자리 — 99 를 넘으면 WH-100 )
    public static function warehouse(): string {
        return self::next('warehouse', 'warehouse_code', 'WH', [], 2);
    }

    // 라우팅코드 RT-01 ( 12-03 · 공정코드와 같이 2 자리 — 99 를 넘으면 RT-100 )
    public static function routing(): string {
        return self::next('routing', 'routing_code', 'RT', [], 2);
    }

    /** @param array{is_customer?:?string, is_supplier?:?string, is_subcon?:?string} $roles Y / N */
    public static function partner(array $roles, array $reserved = []): string {
        $prefix = ($roles['is_customer'] ?? 'N') === 'Y' ? 'CU'
            : (($roles['is_supplier'] ?? 'N') === 'Y' ? 'SU'
            : (($roles['is_subcon'] ?? 'N') === 'Y' ? 'SC' : 'PT'));
        return self::next('partner', 'partner_code', $prefix, $reserved);
    }

    private static function next(string $table, string $column, string $prefix, array $reserved = [], int $digits = self::DIGITS): string {
        $max   = 0;
        $taken = array_flip(array_map('strval', $reserved));
        foreach (DB::table($table)->where($column, 'like', "{$prefix}-%")->pluck($column)->concat($reserved) as $code) {
            if (preg_match('/^' . preg_quote($prefix, '/') . '-(\d+)$/', (string) $code, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }
        do {
            $code = sprintf('%s-%0' . $digits . 'd', $prefix, ++$max);
        } while (isset($taken[$code]) || DB::table($table)->where($column, $code)->exists());
        return $code;
    }
}
