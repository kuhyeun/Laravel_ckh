<?php

namespace MesCore\Database\Seeders\Config;

use Illuminate\Database\Seeder;
use MesCore\Basic\Models\SystemCode;
use MesCore\Basic\Models\SystemCodeGroup;

// 공통코드 초기 데이터 ( 없는 것만 생성 → 재실행해도 업체가 고친 이름·순서를 덮어쓰지 않음 )
class SystemCodeSeeder extends Seeder {

    // 그룹키 => [ 그룹명, 설명, [ 코드키 => 코드명 ] ]  ( 코드키는 영문, 배열 순서 = 정렬 순서 )
    private array $groups = [
        'UNIT' => [
            'name'  => '단위',
            'desc'  => '품목 단위 ( 품목관리 드롭다운 · 계산식 단위 판단 )',
            'codes' => [
                'EA'  => '개',
                'BOX' => '박스',
                'SET' => '세트',
                'kg'  => '킬로그램',
                'g'   => '그램',
                'm'   => '미터',
                'mm'  => '밀리미터',
                'L'   => '리터',
            ],
        ],
        // 재질
        'MATERIAL' => [
            'name'  => '재질',
            'desc'  => '품목 재질 ( 품목관리 재질 )',
            'codes' => [],
        ],
        // 규격 : 코드는 품목 저장 때 자동으로 쌓인다 ( 코드키 = 규격 비교 값 — SpecCodeService )
        'SPEC' => [
            'name'  => '규격',
            'desc'  => '품목 규격 ( 품목관리 규격 고르기 — 없는 규격은 품목 저장 때 자동 추가 · 코드키는 규격 비교 값 )',
            'codes' => [],
        ],
        // 설비 라인 ( 11-25 ) — 설비관리의 라인 고르기 · 코드는 업체가 코드관리에서 넣는다
        'EQUIPMENT_LINE' => [
            'name'  => '설비 라인',
            'desc'  => '설비의 라인 구분 ( 설비관리 — 나중에 라인별로 묶어 보기 위한 값 )',
            'codes' => [],
        ],
        // 공구 분류 ( 11-30 ) — 공구 관리의 분류 고르기
        'TOOL_GROUP' => [
            'name'  => '공구 분류',
            'desc'  => '공구 관리의 분류 ( 절삭공구 · 지그 · 측정구 … )',
            'codes' => [
                'CUTTING' => '절삭공구',
                'JIG'     => '지그',
                'GAUGE'   => '측정구',
                'MOLD'    => '금형',
                'HAND'    => '수공구',
                'ETC'     => '기타',
            ],
        ],
        // 유휴 사유 ( 12-01 ) — 공정 실적의 유휴 시간 ( 소요 시간에서 뺀다 )
        'IDLE_REASON' => [
            'name'  => '유휴 사유',
            'desc'  => '공정 실적의 유휴 시간 사유 ( 소요 시간에서 뺀다 )',
            'codes' => [
                'MATERIAL'   => '자재 대기',
                'BREAKDOWN'  => '설비 고장',
                'CHANGEOVER' => '금형 · 공구 교체',
                'QUALITY'    => '품질 확인',
                'BREAK'      => '휴식',
                'ETC'        => '기타',
            ],
        ],
        'PARTNER_CONTACT_TYPE' => [
            'name'  => '거래처 담당자 구분',
            'desc'  => '거래처 담당자의 역할 ( 소속 출고지와는 별도 축 )',
            'codes' => [
                'HQ'    => '본사',
                'SITE'  => '출고지',
                'SALES' => '영업담당',
                'ACCT'  => '회계담당',
            ],
        ],
        'DEPT' => [
            'name'  => '부서',
            'desc'  => '사용자 부서 ( 사용자관리 )',
            'codes' => [
                'SALES'   => '영업팀',
                'PROD'    => '생산팀',
                'ACCT'    => '회계팀',
                'QUALITY' => '품질팀',
            ],
        ],
        'POSITION' => [
            'name'  => '직급',
            'desc'  => '사용자 직급 ( 사용자관리 — 배열 순서 = 높은 직급부터 )',
            'codes' => [
                'CEO'   => '사장',
                'VP'    => '부사장',
                'GM'    => '부장',
                'MGR'   => '과장',
                'AM'    => '대리',
                'SUP'   => '주임',
                'STAFF' => '사원',
            ],
        ],
        'ATTACH_TYPE' => [
            'name'  => '첨부 구분',
            'desc'  => '첨부파일 구분 ( attachment.category_code )',
            'codes' => [
                'DRAWING' => '도면',
                'CERT'    => '성적서',   // 밀시트( MILL )는 뺌 ( 12-01 · 현장에서만 씀 )
                'ETC'     => '기타',
                'CAD'     => 'CAD DATA',   // 12-01 · CAD DATA 관리
                'NC'      => 'NC DATA',    // 12-01 · NC DATA 관리
            ],
        ],
        'SHORT_REASON' => [
            'name'  => '공정 미달 사유',
            'desc'  => '공정실적( PRD-06 ) 미달 종료 사유 — 지시 수량보다 적게 끝낼 때 필수',
            'codes' => [
                'MATERIAL' => '자재 부족',
                'EQUIP'    => '설비 고장',
                'DUE'      => '납기 우선',
                'ETC'      => '기타',
            ],
        ],
        'DEFECT_TYPE' => [
            'name'  => '불량 유형',
            'desc'  => '검사 불합격 유형 ( 입고 · 공정 · 출하검사 · 불량이력 집계 ) — 기타( ETC )면 상세 필수',
            'codes' => [
                'DIMENSION'  => '치수',
                'APPEARANCE' => '외관',
                'FUNCTION'   => '기능',
                'MATERIAL'   => '재질',
                'ETC'        => '기타',
            ],
        ],
        'ADJUST_REASON' => [
            'name'  => '재고조정 사유',
            'desc'  => '재고조정( INV-05 ) 사유 — 기타( ETC )면 상세 필수',
            'codes' => [
                'COUNT'  => '실사 차이',
                'DAMAGE' => '파손',
                'LOSS'   => '분실',
                'SCRAP'  => '폐기',
                'ETC'    => '기타',
            ],
        ],
    ];

    public function run(): void {
        foreach( $this->groups as $groupKey => $group ) {
            SystemCodeGroup::firstOrCreate(
                ['system_code_group_key' => $groupKey],
                [
                    'system_code_group_name' => $group['name'],
                    'system_code_group_desc' => $group['desc'],
                    'create_account_idx'     => 1,
                ]
            );

            $sort = 1;
            foreach( $group['codes'] as $codeKey => $codeName ) {
                SystemCode::firstOrCreate(
                    ['system_code_group_key' => $groupKey, 'system_code_key' => $codeKey],
                    [
                        'system_code_name'   => $codeName,
                        'is_use'             => 'Y',
                        'sort_order'         => $sort++,
                        'create_account_idx' => 1,
                    ]
                );
            }
        }
    }
}
