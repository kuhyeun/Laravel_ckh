<?php

/**
 * 시스템 설정 · 정책 카탈로그 ( 시더가 이 파일을 읽어 DB(system_config) 의 "정의"를 동기화 )
 *   docs/정책-설정-설계.md §6 카탈로그를 옮긴 것. 정책 추가 = 여기 한 항목 + 시더 재실행
 *
 * 구조 : [ GROUP_KEY => [ KEY => 항목 ] ]   — 코드에서 부르는 키는 "GROUP_KEY.KEY" ( 예: lot.shipment_lot )
 *   name        : 화면 라벨
 *   value       : 기본값 ( 제품이 정함. BOOL 은 'Y' / 'N', 없음은 null )
 *   remark      : 설명 ( 선택 )
 *   category    : APP 앱 설정 / FEATURE 기능 스위치 / RULE 업무 규칙 ( 기본 APP )
 *   type        : BOOL / INT / ENUM / STRING ( 기본 STRING )
 *   options     : ENUM 후보 [ 값 => 라벨 ] ( 화면 표시 순서 )
 *   scopes      : 허용 스코프 ( 기본 'TENANT'. 예: 'TENANT,ITEM,PARTNER' )
 *   merge       : 충돌 규칙 [ 'strategy' => EXEMPT_THEN_PRIORITY, 'exempt_value', 'exempt_scope', 'priority_scope' ] ( 기본 OVERRIDE )
 *   depends_on  : [ 선행 키, 값 ] — 선행 정책이 그 값이 아니면 무의미 ( 화면에서 숨기고 기본값으로 해석 )
 *   editable_by : SYSTEM_ADMIN( 시스템 계정만 ) / TENANT( 업체 ) ( 기본 TENANT. FEATURE 는 항상 SYSTEM_ADMIN )
 *   visible     : 화면 노출 ( 기본 true ). false = 내부 튜닝값 또는 아직 읽는 모듈이 없는 정책
 *                 → 해당 모듈을 개발할 때 true 로 바꾼다 ( 효과 없는 설정을 화면에 두지 않기 위해 )
 *   etc         : 화면 필드 메타를 직접 줄 때만 ( 없으면 type 으로 만든다 )
 *
 * 시더는 정의만 갱신하고 설정값( system_config_value )은 건드리지 않는다 ( 새 항목은 NULL = 기본값 )
 * 그룹 제목은 SystemConfig.vue 의 GROUP_TITLES
 */
return [

    'Common' => [
        'landing_page' => [
            'name'   => '시작 메뉴',
            'value'  => '/user/dashboard',
            'remark' => 'MES 로그인 후 · 사이트 주소( / )로 들어왔을 때 열리는 첫 메뉴 링크 ( 그 메뉴 권한이 없는 사용자는 대시보드 )',
            'etc'    => [ 'type' => 'text' ],
        ],
        // 품목을 한 글자로 보이는 모든 곳 ( 서버 Support/ItemLabel · 화면 Utils/format.js itemLabel ) — 12-16
        'item_label_format' => [
            'name'    => '품목 표시형식',
            'value'   => 'NAME_CODE',
            'type'    => 'ENUM',
            'options' => [ 'NAME_CODE' => '품목명 [품목코드]', 'CODE_NAME' => '품목코드 [품목명]', 'NAME' => '품목명', 'CODE' => '품목코드' ],
            'remark'  => '품목 검색 · 목록 · 등록 창에서 품목을 보이는 형식입니다. 품번과 품명이 따로 열로 나뉜 표, 출력물, 라벨은 바뀌지 않습니다',
        ],
        // 화면 파일 이름표 ( DevSourceTag — 페이지 · 모달의 vue 경로 · 누르면 복사 ) · 시스템 계정에게만 보이고 그 계정만 켜고 끈다 ( 11-25 )
        'dev_source_tag' => [
            'name'        => '화면 파일 이름표 표시 ( 시스템 계정 )',
            'value'       => 'Y',
            'type'        => 'BOOL',
            'editable_by' => 'SYSTEM_ADMIN',
            'remark'      => '켜면 시스템 계정 화면 오른쪽 아래 · 창 모서리에 vue 파일 경로가 보입니다 ( 누르면 복사 ). 일반 사용자에게는 설정과 상관없이 보이지 않습니다',
        ],
    ],

    // ---- A. 기능 스위치 ( 시스템관리자 전용, 메뉴 노출과 연동 — system_menu.feature_key ) ----
    'feature' => [
        'warehouse'       => [ 'name' => '창고관리 사용',            'value' => 'Y', 'category' => 'FEATURE', 'type' => 'BOOL' ],
        'lot'             => [ 'name' => 'LOT관리 사용',             'value' => 'Y', 'category' => 'FEATURE', 'type' => 'BOOL' ],
        'bom'             => [ 'name' => 'BOM 메뉴 사용',            'value' => 'Y', 'category' => 'FEATURE', 'type' => 'BOOL',
                               'remark' => '실 가공만 하는 업체는 끕니다 — 품목의 주 자재로만 관리' ],
        'barcode'         => [ 'name' => '바코드관리 사용',          'value' => 'Y', 'category' => 'FEATURE', 'type' => 'BOOL' ],
        // 전자결재 전체 켜고 끄기는 시스템 설정 > 모듈 「전자결재( Approval )」 ( 12-21 — 전에는 feature.approval ) · 문서별은 approval.*
        'subcontract'     => [ 'name' => '외주관리 사용',            'value' => 'N', 'category' => 'FEATURE', 'type' => 'BOOL', 'visible' => false ],
        // 설비 보전 · 가동 ( Phase 3 ). 설비관리( 등록 )와 공정의 설비 선택은 이 스위치와 무관
        'equipment'       => [ 'name' => '설비 보전 · 가동 관리 사용', 'value' => 'N', 'category' => 'FEATURE', 'type' => 'BOOL', 'visible' => false ],
        'claim'           => [ 'name' => '클레임관리 사용',          'value' => 'N', 'category' => 'FEATURE', 'type' => 'BOOL', 'visible' => false ],
        'closing'         => [ 'name' => '재고 마감 사용',           'value' => 'N', 'category' => 'FEATURE', 'type' => 'BOOL', 'visible' => false ],
        'custom_column'   => [ 'name' => '커스텀 컬럼 사용',         'value' => 'N', 'category' => 'FEATURE', 'type' => 'BOOL', 'visible' => false ],
        'production_plan' => [ 'name' => '생산계획 시뮬레이션 사용', 'value' => 'N', 'category' => 'FEATURE', 'type' => 'BOOL', 'visible' => false ],
        'serial'          => [ 'name' => '시리얼 번호 사용',         'value' => 'N', 'category' => 'FEATURE', 'type' => 'BOOL',
                               'remark' => '켜야 품목에서 시리얼을 고를 수 있습니다' ],
        // 절단관리 ( 12-02 ) — 자재 LOT 를 잘라 다른 품목 · 잔재 LOT 로 ( 자재관리 > 절단관리 메뉴 3013 · 업체마다 켠다 )
        'cutting'         => [ 'name' => '절단 관리 사용',           'value' => 'N', 'category' => 'FEATURE', 'type' => 'BOOL',
                               'remark' => '켜면 자재관리에 절단관리 메뉴가 보입니다 — 자재 LOT 를 잘라 결과 품목별 새 LOT 로 남기고 절단 이력을 봅니다' ],
        // 현물수정 ( 12-09 · 일부 업체만 ) — 만든 · 만들던 · 출하한 품목을 현물품( 품번-RP )으로 입고해 바뀐 방식으로 다시 생산 ( 수주관리 > 현물수정관리 2005 )
        'repair'          => [ 'name' => '현물수정 사용',            'value' => 'N', 'category' => 'FEATURE', 'type' => 'BOOL',
                               'remark' => '켜면 수주관리에 현물수정관리 메뉴가 보입니다 — 품목을 현물품( 품번-RP )으로 입고하고 현물수정 수주 · 작업지시로 다시 생산합니다' ],
    ],

    // ---- B-0. 수주 ( 12-21 ) ----
    'order' => [
        // 새 수주 등록 창의 처음 상태 — 미확정은 확정으로 바꿔야 작업지시 · 수주별 생산 현황 · 지난 납기 경고 ( SalesOrderForm · formData )
        'default_status' => [ 'name' => '수주 기본 상태', 'value' => 'CONFIRMED', 'category' => 'RULE', 'type' => 'ENUM',
                              'options' => [ 'CONFIRMED' => '확정', 'DRAFT' => '미확정' ],
                              'remark' => '수주를 새로 등록할 때 처음 골라져 있는 상태입니다. 미확정 수주는 확정으로 바꿔야 작업지시를 만들 수 있고 수주별 생산 현황에 나옵니다' ],
    ],

    // ---- B-1. 재고 · 수불 ----
    'stock' => [
        'allow_negative'     => [ 'name' => '음수 재고 허용', 'value' => 'Y', 'category' => 'RULE', 'type' => 'BOOL', 'visible' => true ],
        'backdate_warn_days' => [ 'name' => '소급 입력 경고 일수', 'value' => '30', 'category' => 'RULE', 'type' => 'INT', 'visible' => true ],
        'backdate_block_days' => [ 'name' => '소급 입력 차단 일수', 'value' => null, 'category' => 'RULE', 'type' => 'INT', 'visible' => true,
                                   'remark' => '비우면 차단하지 않습니다' ],
        'backdate_role'      => [ 'name' => '차단 일수 초과 시 필요 권한', 'value' => null, 'category' => 'RULE', 'type' => 'STRING', 'visible' => false ],
        'fifo_reassign'      => [ 'name' => '선입선출 재배정', 'value' => 'N', 'category' => 'RULE', 'type' => 'BOOL', 'editable_by' => 'SYSTEM_ADMIN', 'visible' => false,
                                  'remark' => '켜면 이미 발행된 바코드 · LOT 추적 링크가 깨집니다' ],
        'snapshot_cycle'     => [ 'name' => '재고 스냅샷 주기', 'value' => 'MONTH', 'category' => 'RULE', 'type' => 'ENUM', 'editable_by' => 'SYSTEM_ADMIN', 'visible' => false,
                                  'options' => [ 'MONTH' => '월', 'WEEK' => '주' ] ],   // 내부 튜닝값
        'remnant_consume'    => [ 'name' => '잔재 차감 방식', 'value' => 'FIFO_MANUAL', 'category' => 'RULE', 'type' => 'ENUM', 'editable_by' => 'SYSTEM_ADMIN', 'visible' => false,
                                  'options' => [ 'REMNANT_FIRST' => '잔재부터 자동 차감', 'FIFO_MANUAL' => '선입선출 + 잔재 수동 선택' ] ],
    ],

    'plan' => [
        'shortage_bucket' => [ 'name' => '부족 시점 조회 단위', 'value' => 'WEEK', 'category' => 'RULE', 'type' => 'ENUM', 'visible' => false,
                               'options' => [ 'DAY' => '일', 'WEEK' => '주', 'MONTH' => '월' ] ],
        'shortage_basis'  => [ 'name' => '부족 판정 기준', 'value' => 'MIN', 'category' => 'RULE', 'type' => 'ENUM', 'visible' => false,
                               'options' => [ 'MIN' => '구간 내 최저 잔고', 'END' => '구간 말 잔고' ] ],
    ],

    // ---- BOM관리 ( BAS-03 ) ----
    'bom' => [
        // 승인 사용 ( 11-25 · 기본 끔 ) — 끄면 저장한 버전이 바로 활성( 사용 )이 되고 승인 표시 · 버튼 · 승인 해제가 없다
        'approval' => [ 'name' => 'BOM 승인 사용', 'value' => 'N', 'category' => 'RULE', 'type' => 'BOOL',
                        'remark' => '켜면 BOM 버전을 승인으로 관리합니다 ( 승인 후 자재를 고치면 승인 해제 · 승인 없이 활성 전환은 경고 ). 끄면 BOM 을 저장할 때 그 버전이 바로 활성( 사용 )이 됩니다',
                        'depends_on' => [ 'feature.bom', 'Y' ] ],
        // 끄면 승인은 기록만 ( 미리 승인해 두고 쓸 때 [활성으로] ) — 승인 없이 활성 전환은 켜든 끄든 된다 ( 경고만 )
        'activate_on_approve' => [ 'name' => '승인하면 바로 활성', 'value' => 'Y', 'category' => 'RULE', 'type' => 'BOOL',
                                   'remark' => '켜면 BOM 버전을 승인할 때 그 버전이 활성이 됩니다 ( 같은 품목의 이전 활성 버전은 비활성 )',
                                   'depends_on' => [ 'bom.approval', 'Y' ] ],
    ],

    // ---- B-1 ( 자재 · LOT · 마감 ) · B-2. 자재 · 출하 차감 ----
    'material' => [
        'issue_calc'     => [ 'name' => '자재소요 계산식 기본값', 'value' => 'BOM_BASIC', 'category' => 'RULE', 'type' => 'STRING', 'editable_by' => 'SYSTEM_ADMIN', 'visible' => false ],
        'consume_source' => [ 'name' => '자재 차감 위치', 'value' => 'FIFO', 'category' => 'RULE', 'type' => 'ENUM', 'scopes' => 'TENANT,ITEM',
                              'options' => [ 'ORDER_LINKED' => '수주연동 입고자재만', 'FIFO' => '재고 선입선출' ] ],
        'consume_timing' => [ 'name' => '자재 차감 시점', 'value' => 'PROCESS_START', 'category' => 'RULE', 'type' => 'ENUM', 'scopes' => 'TENANT,ITEM',
                              // MANUAL( 수동 사용처리 화면 )은 미룸 — 3단계 최소판은 공정 시작 · 출고 둘만
                              'options' => [ 'PROCESS_START' => '생산 공정 시작 시', 'ISSUE' => '출고 시' ] ],
        'consume_mode'   => [ 'name' => '자재 차감 방식', 'value' => 'AUTO', 'category' => 'RULE', 'type' => 'ENUM', 'scopes' => 'TENANT,ITEM',
                              'options' => [ 'AUTO' => '자동', 'MANUAL' => '수동' ] ],
        // 자재출고 창의 [+ 자재 추가] ( 11-13 ) — 그 작업지시의 BOM 에 없는 자재를 내고 'BOM 외' 로 남긴다 · 끄면 BOM 자재만
        'issue_extra'    => [ 'name' => 'BOM 외 자재 출고 허용', 'value' => 'Y', 'category' => 'RULE', 'type' => 'BOOL',
                              'remark' => '켜면 자재출고에서 작업지시 BOM 에 없는 자재를 추가해 출고할 수 있습니다 ( 출고 이력에 BOM 외로 표시 ). 끄면 BOM 에 등록된 자재만 출고합니다' ],
        // 자재출고 창의 입력 방식 [ BOM 입력 | 바코드 스캔 ] ( 11-18 ) — 켜면 바코드 스캔 방식을 고를 수 있다 · 끄면 BOM 입력만
        'issue_scan'     => [ 'name' => '자재 출고 시 바코드 사용', 'value' => 'Y', 'category' => 'RULE', 'type' => 'BOOL',
                              'remark' => '켜면 자재출고 창에서 입력 방식을 [ BOM 입력 ] · [ 바코드 스캔 ] 중에 고릅니다. 바코드 스캔은 자재 라벨을 찍을 때마다 그 LOT 의 출고 수량이 1 씩 오릅니다. 끄면 BOM 입력만 씁니다' ],
    ],

    // 전자결재 문서별 사용 ( 12-21 · docs/전자결재-설계.md §5 ) — 모듈 「전자결재」가 켜져 있을 때만 보이고 · 판단은 ApprovalService::required()
    //   처리할 때의 설정으로 판단 : 끄면 결재 중인 문서도 막지 않는다 ( 상태 · 이력은 남김 ) · 다시 켜면 대기 문서는 이어서 결재
    'approval' => [
        'sales_order'    => [ 'name' => '수주 결재 사용', 'value' => 'N', 'category' => 'RULE', 'type' => 'BOOL',
                              'remark' => '켜면 수주는 미확정으로 저장되고 [결재 요청] → 결재선대로 승인되면 확정됩니다. 확정 전에는 생산계획 · 작업지시를 할 수 없습니다. 수주 기본 상태 설정보다 우선합니다' ],
        'purchase_order' => [ 'name' => '발주 결재 사용', 'value' => 'N', 'category' => 'RULE', 'type' => 'BOOL',
                              'remark' => '켜면 발주는 미확정으로 저장되고 [결재 요청] → 결재선대로 승인되면 확정됩니다. 확정 전에는 입고할 수 없습니다' ],
        'shipment' => [ 'name' => '출하 결재 사용', 'value' => 'N', 'category' => 'RULE', 'type' => 'BOOL',
                        'remark' => '켜면 출하대기 건은 결재선대로 승인을 받아야 출하검사 · 출하처리를 할 수 있습니다. 결재선은 전자결재 > 결재선 관리에서 정합니다' ],
    ],

    'shipment' => [
        // 출하대기 → ( 결재 ) → ( 출하검사 ) → 출하처리 — docs/screens/60-출하.md §0-1
        // 바로 출하 ( 12-03 ) : 켜면 출하 창에서 [저장] 대신 [출하처리] — 저장과 출하처리를 한 번에( 출하대기를 거치지 않음 )
        //   결재를 쓰면 쓸 수 없다( 승인을 받아야 하므로 ) · 출하검사 대상 품목이 있으면 그 출하는 출하대기로 저장하고 알린다
        'direct'         => [ 'name' => '출하대기 없이 바로 출하', 'value' => 'N', 'category' => 'RULE', 'type' => 'BOOL',
                              'remark' => '켜면 출하 등록 때 출하대기를 거치지 않고 바로 출하처리합니다 ( 재고가 바로 빠집니다 ). 출하 결재를 쓰면 적용되지 않고, 출하검사 대상 품목이 있는 출하는 출하대기로 저장됩니다' ],
        'consume_source' => [ 'name' => '제품 차감 위치', 'value' => 'FIFO', 'category' => 'RULE', 'type' => 'ENUM', 'scopes' => 'TENANT,ITEM',
                              'options' => [ 'ORDER_LINKED' => '수주연동 생산품만', 'FIFO' => '재고 선입선출' ] ],
    ],

    'lot' => [
        'material_source' => [ 'name' => '자재 LOT 번호', 'value' => 'INTERNAL', 'category' => 'RULE', 'type' => 'ENUM', 'editable_by' => 'SYSTEM_ADMIN', 'visible' => true,
                               'options' => [ 'EXTERNAL' => '공급처 LOT 그대로', 'INTERNAL' => '자체 발급 ( 공급처 LOT 는 표시만 )' ],
                               'depends_on' => [ 'feature.lot', 'Y' ] ],
        // LOT규칙관리가 읽는다 ( W_LOT_NO_SHIP_RULE )
        'shipment_lot'    => [ 'name' => '출하 LOT', 'value' => 'NONE', 'category' => 'RULE', 'type' => 'ENUM',
                               'remark' => '출하 LOT 를 따로 둘지. 자동 채번이면 LOT규칙관리에 출하일 기준 규칙이 있어야 합니다',
                               'options' => [ 'NONE' => '제품 LOT 그대로 출고', 'AUTO' => 'LOT 규칙으로 자동 채번', 'EXTERNAL' => '고객사가 준 번호 입력' ],
                               'depends_on' => [ 'feature.lot', 'Y' ] ],
    ],

    'closing' => [
        'cycle'      => [ 'name' => '마감 주기', 'value' => 'MONTH', 'category' => 'RULE', 'type' => 'ENUM', 'visible' => false,
                          'options' => [ 'MONTH' => '월', 'QUARTER' => '분기', 'HALF' => '반기', 'YEAR' => '년', 'MANUAL' => '수동' ],
                          'depends_on' => [ 'feature.closing', 'Y' ] ],
        'grace_days' => [ 'name' => '마감 유예 일수', 'value' => '5', 'category' => 'RULE', 'type' => 'INT', 'visible' => false,
                          'depends_on' => [ 'feature.closing', 'Y' ] ],
    ],

    // ---- B-3. 품질 ----
    'quality' => [
        // 켜면 입고는 검사대기로 ( 거래처 · 품목에서 '검사 안 함' 으로 뺄 수 있다 ) / 끄면 입고검사 정책( 품목 · 거래처 )을 모두 무시하고 무검사 — 입고하면 바로 재고 ( 품목 · 거래처 화면의 입고검사 칸도 숨김 · 덮어쓴 값은 남겨 둠 )
        'incoming_use'   => [ 'name' => '입고검사 사용', 'value' => 'Y', 'category' => 'RULE', 'type' => 'BOOL',
                              'remark' => '켜면 입고한 자재는 입고검사를 거쳐야 재고에 잡힙니다 ( 거래처 · 품목 화면에서 검사 안 함으로 뺄 수 있습니다 ). 끄면 모든 입고가 검사 없이 바로 재고에 잡힙니다' ],
        // 성적서 관리 ( 11-23 · docs/검사성적서-설계.md — 전의 숨은 mode.* ) : 켜면 그 검사 창에 [성적서] 탭 — 기준서 항목에 측정값을 넣어야 검사를 저장 · 인쇄 = 검사성적서
        //   끄면 판정 · 수량만 ( 기준서 탭 · 공정검사관리 [검사기준서] 버튼 없음 ) · 성적서 파일 첨부는 설정과 관계없이
        'report.incoming' => [ 'name' => '입고검사 성적서 관리', 'value' => 'N', 'category' => 'RULE', 'type' => 'BOOL',
                               'remark' => '켜면 입고검사 때 검사기준서 항목마다 측정값을 넣고( 필수 ) 검사성적서로 인쇄합니다. 끄면 합격 · 불합격 수량만 넣습니다' ],
        'report.process'  => [ 'name' => '공정검사 성적서 관리', 'value' => 'N', 'category' => 'RULE', 'type' => 'BOOL',
                               'remark' => '켜면 공정검사( 검사 완료 · 초 · 중 · 종 판정 ) 때 검사기준서 항목마다 측정값을 넣고( 필수 ) 검사성적서로 인쇄합니다. 끄면 판정 · 수량만 넣습니다' ],
        'subcon_inspection' => [ 'name' => '외주 검사 사용', 'value' => 'N', 'category' => 'RULE', 'type' => 'BOOL',
                                 'remark' => '켜면 외주 입고 후 품질검사( 외주관리 > 품질검사 )를 해야 입고가 완료됩니다. 불합격 수량은 실적에 들어가지 않습니다' ],
        'shipping_inspection' => [ 'name' => '출하검사 사용', 'value' => 'N', 'category' => 'RULE', 'type' => 'BOOL', 'scopes' => 'TENANT,ITEM' ],
        'report.shipping' => [ 'name' => '출하검사 성적서 관리', 'value' => 'N', 'category' => 'RULE', 'type' => 'BOOL',
                               'remark' => '켜면 출하검사 때 검사기준서 항목마다 측정값을 넣고( 필수 ) 검사성적서로 인쇄합니다. 끄면 합격 · 불합격 판정만 넣습니다' ],
        // 입고검사를 하는가 ( 11-13 — 무검사 · 샘플링 · 전수를 한다 / 안 한다 로 · 샘플링과 전수는 동작이 같았다 )
        //   우선순위 : 거래처에 값이 있으면 거래처( 그 거래처에서 사는 자재는 모두 그렇게 ) → 없으면 품목 → 없으면 시스템 설정
        //   시스템 설정 = '입고검사 사용'( incoming_use ) 하나 — 켜면 기본이 검사함( 이 값의 기본값 FULL ) · 이 칸은 설정 화면에 없다 ( visible false )
        //   품목 · 거래처별 값은 각 마스터 화면( 품목 추가정보 탭 · 거래처 기본 탭 )
        'incoming_inspection' => [ 'name' => '입고검사', 'value' => 'FULL', 'category' => 'RULE', 'type' => 'ENUM', 'scopes' => 'TENANT,ITEM,PARTNER', 'visible' => false,
                                   'options' => [ 'FULL' => '검사함', 'NONE' => '검사 안 함' ],
                                   'remark' => '품목 · 거래처 화면에서 정합니다 ( 거래처 → 품목 → 시스템 설정 순서 )',
                                   'merge' => [ 'strategy' => 'EXEMPT_THEN_PRIORITY', 'priority_scope' => 'PARTNER' ],
                                   'depends_on' => [ 'quality.incoming_use', 'Y' ] ],
        'incoming_confirm_required' => [ 'name' => '입고 확인 필수', 'value' => 'N', 'category' => 'RULE', 'type' => 'BOOL', 'visible' => false ],
        // 켜면 외주 입고는 검사대기 → 외주관리 > 품질검사에서 합격 · 불합격 → 합격분만 외주 공정 실적 / 끄면 입고 등록 = 바로 실적 ( 11-05 )
    ],

    // ---- B-4. 생산 ----
    'production' => [
        'process_order_block'  => [ 'name' => '공정 순서 차단', 'value' => 'N', 'category' => 'RULE', 'type' => 'BOOL', 'visible' => false,
                                    'remark' => '끄면 경고 후 허용' ],
        'op_after_prev_done'   => [ 'name' => '앞 공정 완료 후 다음 공정', 'value' => 'N', 'category' => 'RULE', 'type' => 'BOOL',
                                    'remark' => '켜면 앞 생산 공정을 [공정 완료] 한 뒤에만 다음 공정 실적을 넣는다 ( 묶음 이동 ). 끄면 흐름 생산 — 뒤 공정은 앞 공정 실적까지만' ],
        // 작업지시 자동 완료 ( 12-22 · 실적 기준 ) — OpResultService::autoComplete
        'wo_auto_complete'     => [ 'name' => '실적이 다 차면 작업지시 자동 완료', 'value' => 'Y', 'category' => 'RULE', 'type' => 'BOOL',
                                    'remark' => '켜면 마지막 수량 공정의 양품 실적이 만들 수량( 지시 수량 − 현물 전환 )에 닿을 때 그 공정과 앞 공정을 완료하고, 그 공정이 마지막이면 작업지시도 완료합니다 ( [모든 공정 완료] 와 같은 규칙 ). 뒤에 [완료] 만 누르는 공정이 남아 있으면 거기서 멈춥니다. 끄면 사람이 [완료] 를 누릅니다' ],
        // 공정 순번 ( 11-26 · MesCore\Support\OpSeq ) — 원자재출고는 이 문자 · 나머지 공정은 010 부터
        'rm_out_seq_label'      => [ 'name' => '원자재출고 순번 표시', 'value' => 'M', 'category' => 'RULE', 'type' => 'STRING', 'editable_by' => 'SYSTEM_ADMIN',
                                    'remark' => '작업지시 · 공정실적 · 공정흐름표 등에서 원자재출고 공정의 순번 자리에 보이는 문자 ( 나머지 공정은 원자재출고를 빼고 010 · 020 … ). 실적 LOT 번호에는 원자재출고가 쓰이지 않는다' ],
        // docs/실적LOT-설계.md §3 ( 11-11 )
        'op_before_rm_out_done' => [ 'name' => '원자재출고 완료 전 다음 공정 진행', 'value' => 'Y', 'category' => 'RULE', 'type' => 'BOOL',
                                    'remark' => '켜면 그 품목 줄에 자재 출고가 1건이라도 있으면 원자재출고 공정을 완료하지 않아도 다음 공정 실적을 넣는다 ( 원자재출고 공정만 · 수량 상한 없음 ). 끄면 원자재출고를 [완료] 해야 다음 공정' ],
        'op_lot_tracking'       => [ 'name' => '공정 LOT 추적', 'value' => 'Y', 'category' => 'RULE', 'type' => 'BOOL',
                                    'remark' => '켜면 새로 만드는 작업지시는 실적마다 LOT 를 발급한다 ( 마지막 수량 공정 = 제품 LOT · 그 밖 = 공정 LOT ). 끄면 지시 1개에 LOT 1개 ( 지금 방식 ) · 이미 만든 지시는 만들 때의 방식 그대로',
                                    'depends_on' => [ 'feature.lot', 'Y' ] ],
        // 공정 LOT 추적을 켰을 때만 보인다 ( 11-12 ) — 실적을 넣을 때 투입 LOT 를 사람이 고를지 · 선입선출로 자동 연결할지
        'op_lot_input_mode'     => [ 'name' => 'LOT 투입 방식', 'value' => 'MANUAL', 'category' => 'RULE', 'type' => 'ENUM',
                                    'options' => [ 'MANUAL' => '수동 ( 실적 입력 때 고름 )', 'AUTO' => '자동 ( 입고일 선입선출 )' ],
                                    'remark' => '수동 : 공정 실적을 넣을 때 투입 LOT( 자재 LOT · 앞 공정 실적 LOT )를 고른다. 자동 : 고르지 않아도 먼저 들어온 LOT 부터( 자재 = 입고일 · 앞 공정 = 작업 일시 ) 자동으로 연결한다',
                                    'depends_on' => [ 'production.op_lot_tracking', 'Y' ] ],
        // 생산계획표 ( 11-19 ) — 작업지시관리의 [생산계획표] 단추 ( 설비별 · 날짜별 계획을 A4 가로로 보고 인쇄 )
        'plan_sheet'           => [ 'name' => '생산계획표 사용', 'value' => 'N', 'category' => 'RULE', 'type' => 'BOOL',
                                    'remark' => '켜면 작업지시관리에 [생산계획표] 단추가 생깁니다. 설비별 · 날짜별 작업 계획( 도번 · 수량 · 작업자 )을 A4 가로로 보고 인쇄합니다' ],
        // 실적 등록 단순 화면 ( 11-30 ) — 켜면 공정 실적 창의 [실적 등록] 이 큰 글씨 · 숫자 패드 화면( OpRunSimpleModal ) · 끄면 지금 화면( OpRunFormModal )
        'op_run_simple'        => [ 'name' => '실적 등록 단순 화면', 'value' => 'N', 'category' => 'RULE', 'type' => 'BOOL',
                                    'remark' => '켜면 실적 등록 창이 현장용 단순 화면이 됩니다 ( 큰 글씨 · 숫자 패드 · 큰 단추 ). 비고와 투입 LOT 선택은 숨기고, 투입 LOT 는 저장할 때 먼저 들어온 LOT 부터 자동으로 연결합니다' ],
        // 실적 기본 수량 ( 12-08 ) — 새 작업지시 품목의 처음 값 · 품목마다 작업지시 등록 창 [기본] 탭에서 바꾼다 ( work_order.run_qty_mode )
        'run_qty_default'      => [ 'name' => '실적 기본 수량', 'value' => 'ALL', 'category' => 'RULE', 'type' => 'ENUM',
                                    'options' => [ 'ALL' => '지시 수량 전체', 'ONE' => '1개' ],
                                    'remark' => '공정 실적을 등록할 때 양품 수량에 미리 들어갈 값. 새로 만드는 작업지시의 처음 값이고 품목마다 작업지시 등록 창에서 바꿀 수 있습니다. 지시 수량 전체 = 아직 실적을 넣지 않은 남은 수량 ( 뒤 공정은 앞 공정 실적까지 )' ],
        // 실적 작업 시작 / 종료 ( 12-01 ) — 켜면 공정 실적 창의 [실적 등록] 대신 [작업 시작] · 진행 중 작업마다 [종료]( = 실적 등록 창 · 시작 시각이 채워짐 )
        'op_run_start_stop'    => [ 'name' => '실적 작업 시작 / 종료', 'value' => 'N', 'category' => 'RULE', 'type' => 'BOOL',
                                    'remark' => '켜면 공정 실적을 [작업 시작] → [작업 종료] 로 넣습니다. 시작을 눌러 두면 진행 중으로 남고, 종료를 누르면 시작 시각이 채워진 실적 등록 창이 열립니다 ( 생산 시간 측정 ). 설비 · 작업자가 다르면 여러 개를 동시에 시작할 수 있습니다. 켜면 [실적 등록] 단추는 숨깁니다. 공정흐름표의 생산 공정에는 시작 · 종료 코드가 따로 찍힙니다' ],
        // 시작 코드 바로 시작 ( 12-01 ) — 공정흐름표 시작 코드( OP-{idx}-S )를 찍었을 때 : 끄면 작업 시작 창( 확인 한 번 ) · 켜면 기본값으로 바로 시작
        'op_scan_start_instant' => [ 'name' => '시작 코드 찍으면 바로 시작', 'value' => 'N', 'category' => 'RULE', 'type' => 'BOOL',
                                    'remark' => '「실적 작업 시작 / 종료」 가 켜져 있을 때 공정흐름표의 시작 코드를 찍으면 : 끄면 작업 시작 창이 떠서 설비 · 작업자를 확인하고 시작합니다. 켜면 창 없이 바로 시작합니다 ( 설비 = 그 공정 설비 · 작업자 = 로그인 계정 · 시각 = 지금 )' ],
        'scan_qty_presets'     => [ 'name' => '수량 바코드 값', 'value' => '5,10,50,100,150,200', 'category' => 'RULE', 'type' => 'STRING', 'visible' => false ],
        'equipment_manual_qty' => [ 'name' => '설비 실적 수동 입력 허용', 'value' => 'Y', 'category' => 'RULE', 'type' => 'BOOL', 'editable_by' => 'SYSTEM_ADMIN', 'visible' => false ],
    ],

    // ---- B-5. 바코드 · 라벨 ----
    'barcode' => [
        // 라벨에 그리는 코드 ( 11-18 ) — 담는 값은 같다( LOT 번호 등 ). 격자로 만든 양식은 칸마다 따로 정하고, 이 값은 그 기본값 · 처음 들어 있는 고정 양식이 그리는 코드
        'code_type'           => [ 'name' => '라벨 코드 종류', 'value' => 'BARCODE', 'category' => 'RULE', 'type' => 'ENUM',
                                   'options' => [ 'BARCODE' => '바코드 ( 1D )', 'QR' => 'QR 코드' ],
                                   'remark' => '라벨에 바코드와 QR 중 무엇을 그릴지 정합니다. 기본 양식이 이 값을 따르고, 라벨 양식 화면에서 새 코드 칸을 만들 때의 기본값입니다 ( 직접 만든 양식은 칸마다 따로 고를 수 있습니다 )',
                                   'depends_on' => [ 'feature.barcode', 'Y' ] ],
        'allow_duplicate_no'  => [ 'name' => '같은 바코드 번호 발행 허용', 'value' => 'Y', 'category' => 'RULE', 'type' => 'BOOL', 'editable_by' => 'SYSTEM_ADMIN', 'visible' => false,
                                   'depends_on' => [ 'feature.barcode', 'Y' ] ],
        'allow_pre_issue'     => [ 'name' => '선발행 허용', 'value' => 'N', 'category' => 'RULE', 'type' => 'BOOL', 'editable_by' => 'SYSTEM_ADMIN',
                                   'remark' => '켜면 입고 · 공정 전에 라벨을 미리 뽑아 두고 나중에 연결 ( 준비 중 — 아직 동작하지 않음 )',
                                   'depends_on' => [ 'feature.barcode', 'Y' ] ],
        'print_count_default' => [ 'name' => '기본 인쇄 매수', 'value' => '1', 'category' => 'RULE', 'type' => 'INT',
                                   'remark' => '라벨 발행 창의 장수 기본값 ( 품목에 입수가 있으면 수량 ÷ 입수 )',
                                   'depends_on' => [ 'feature.barcode', 'Y' ] ],
    ],

    // ---- B-6. 화면 기본값 ---- ( QR 로그인 auth.* 는 두지 않음 · 11-02 )
    'ui' => [
        'search_range_from_days' => [ 'name' => '기본 검색 시작일 ( 오늘 + N일 )', 'value' => '-14', 'category' => 'RULE', 'type' => 'INT', 'visible' => true ],
        'search_range_to_days'   => [ 'name' => '기본 검색 종료일 ( 오늘 + N일 )', 'value' => '15', 'category' => 'RULE', 'type' => 'INT', 'visible' => true ],
    ],

    // ---- 인증 ( 12-22 · ApplySessionLifetime ) — 로그인 유지 시간 ----
    'auth' => [
        'session_minutes' => [ 'name' => '로그인 유지 시간 ( 분 )', 'value' => null, 'category' => 'RULE', 'type' => 'INT', 'editable_by' => 'SYSTEM_ADMIN',
                               'remark' => '아무 조작이 없을 때 로그인이 유지되는 시간. 지나면 만료 안내 후 로그인 화면으로 갑니다 ( 만료 몇 분 전 [연장] 안내 ). 10 ~ 10080분( 7일 ) · 비우면 서버 기본값( .env SESSION_LIFETIME ) · 저장하면 다음 요청부터 적용. 하루 종일 켜 두는 현장 PC 는 길게 ( 예 : 720 = 12시간 )' ],
    ],

    // ---- 활동 로그 보관 ( 12-22 · ActivityArchiveService · 매일 03:30 mes:prune ) — 지난 줄은 달별 압축 파일로 옮기고 DB 에서 지운다 ----
    'log' => [
        'view_keep_days' => [ 'name' => '화면 열기 기록 보관 ( 일 )', 'value' => '90', 'category' => 'RULE', 'type' => 'INT', 'editable_by' => 'SYSTEM_ADMIN',
                              'remark' => '활동 로그 중 화면 열기 기록을 DB 에 두는 일수. 지나면 매일 새벽 정리 때 백업 파일로 옮기고 지웁니다. 0 이면 지우지 않습니다' ],
        'keep_days'      => [ 'name' => '그 밖의 기록 보관 ( 일 )', 'value' => '365', 'category' => 'RULE', 'type' => 'INT', 'editable_by' => 'SYSTEM_ADMIN',
                              'remark' => '저장 · 삭제 · 로그인 등 화면 열기를 뺀 활동 로그를 DB 에 두는 일수. 0 이면 지우지 않습니다' ],
        'archive'        => [ 'name' => '지우기 전에 백업', 'value' => 'Y', 'category' => 'RULE', 'type' => 'BOOL', 'editable_by' => 'SYSTEM_ADMIN',
                              'remark' => '켜면 지울 기록을 달별 압축 파일( storage/app/activity-archive )에 먼저 남깁니다. 활동 로그 화면 [백업 파일] 에서 내려받습니다. 끄면 그냥 지웁니다' ],
    ],

    // ---- B-6-1. 모니터링 화면 ( 11-26 ) — 모니터링 화면 머리 왼쪽 [⚙] 에서 시스템 계정이 바꾼다 ----
    'monitor' => [
        'slide_sec' => [ 'name' => '모니터링 장 넘김 시간 ( 초 )', 'value' => '10', 'category' => 'RULE', 'type' => 'INT', 'editable_by' => 'SYSTEM_ADMIN',
                         'remark' => '모니터링 화면에서 설비가 한 화면을 넘을 때 다음 장으로 넘어가는 시간 ( 3 ~ 600초 )' ],
        // 공지 흐름 시간 ( 11-27 ) — 기준정보관리 > 공지사항 에서 바꾼다 ( 메뉴 쓰기 권한 )
        'notice_sec' => [ 'name' => '모니터링 공지 흐름 시간 ( 초 )', 'value' => null, 'category' => 'RULE', 'type' => 'INT', 'visible' => false,
                          'remark' => '모니터링 화면 아래 공지가 한 바퀴 흐르는 시간 ( 10 ~ 600초 · 비우면 기본 45초 )' ],
    ],

    // ---- B-7. 회사 정보 · 거래명세서 ( 10-29 — docs/screens/60-출하.md §9 ) ----
    // 거래명세서의 공급자 칸. 업체마다 다르다 — 관리자 설정에서 넣는다
    'company' => [
        'name'     => [ 'name' => '상호 ( 법인명 )', 'value' => null, 'category' => 'RULE', 'type' => 'STRING' ],
        'biz_no'   => [ 'name' => '사업자 등록번호', 'value' => null, 'category' => 'RULE', 'type' => 'STRING', 'remark' => '예 : 123-45-67890' ],
        'ceo_name' => [ 'name' => '대표자 성명',     'value' => null, 'category' => 'RULE', 'type' => 'STRING' ],
        'biz_type' => [ 'name' => '업태',            'value' => null, 'category' => 'RULE', 'type' => 'STRING' ],
        'biz_item' => [ 'name' => '종목',            'value' => null, 'category' => 'RULE', 'type' => 'STRING' ],
        'tel'      => [ 'name' => '전화',            'value' => null, 'category' => 'RULE', 'type' => 'STRING' ],
        'fax'      => [ 'name' => 'FAX',            'value' => null, 'category' => 'RULE', 'type' => 'STRING' ],
        'email'    => [ 'name' => '이메일',          'value' => null, 'category' => 'RULE', 'type' => 'STRING' ],
        'address'  => [ 'name' => '사업장 주소',     'value' => null, 'category' => 'RULE', 'type' => 'STRING' ],
        // 이미지 파일 경로 — 사이트설정 화면의 이미지 칸이 올리고 지운다 ( 값 칸으로는 보이지 않음 )
        'seal_image' => [ 'name' => '직인 이미지', 'value' => null, 'category' => 'RULE', 'type' => 'STRING', 'visible' => false ],
        'logo_image' => [ 'name' => '로고 이미지', 'value' => null, 'category' => 'RULE', 'type' => 'STRING', 'visible' => false ],
        'favicon_image' => [ 'name' => '파비콘 이미지', 'value' => null, 'category' => 'RULE', 'type' => 'STRING', 'visible' => false ],   // 브라우저 탭 아이콘 ( 12-15 · 64×64 PNG 로 줄여 저장 )
    ],

    'invoice' => [
        'vat'      => [ 'name' => '부가세', 'value' => 'EXCLUDED', 'category' => 'RULE', 'type' => 'ENUM',
                        'options' => [ 'EXCLUDED' => '별도 10% ( 단가에 부가세 없음 )', 'INCLUDED' => '포함 ( 단가에 부가세 들어 있음 )', 'EXEMPT' => '면세' ] ],
        'rounding' => [ 'name' => '원 미만', 'value' => 'FLOOR', 'category' => 'RULE', 'type' => 'ENUM',
                        'options' => [ 'FLOOR' => '버림', 'ROUND' => '반올림' ] ],
    ],

];
