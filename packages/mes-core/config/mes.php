<?php

return [
    /*
    |--------------------------------------------------------------------------
    | 활성 모듈 목록
    |--------------------------------------------------------------------------
    | /src/config/mes.php 파일을 수정해야함 / 현 파일은 기본 모듈세팅을 나타냄
    | 새 설치 기본값 — 설치한 뒤에는 시스템 설정 > 모듈 탭( 표 system_module · 12-21 )
    */
    'modules' => [
        'Order',
        'Material',
        'Production',
        'Outsourcing',
        'Product',
        'Quality',
        'Shipment',
        'Label',
    ],

    /*
    |--------------------------------------------------------------------------
    | 계산식 커스텀 변수 ( 임시 연결 )
    |--------------------------------------------------------------------------
    | 기능형 커스텀 컬럼 정의( var_name )는 Phase 2 — 그때까지 변수 이름을 슬롯 칸에 직접 잇는다
    | 자재소요-계산-설계 §4.5 : 앞에서부터 찾고 값이 있는 첫 칸을 쓴다 ( 가까운 것이 이긴다 )
    |   line     : 작업지시 자재 줄 ( BOM 줄 사본 ) — ext_n01 만
    |   material : 자재 품목 ( item.ext_n01 ~ n03 )
    |   product  : 만드는 제품 품목 ( item.ext_n01 ~ n03 )
    | 업체가 다른 칸을 쓰면 여기만 고친다. 시스템 변수( ORDER_QTY · SPEC · SETUP … )는 쓸 수 없다
    */
    /*
    |--------------------------------------------------------------------------
    | 로그 ( 날짜별 폴더 — storage/logs/{YYYY-MM-DD}/ sql.log · error.log · app.log — Support/Logging/MesLogging )
    |--------------------------------------------------------------------------
    | sql            : sql.log 에 남길 쿼리 ( 12-03 · 단계 ) — 실패한 쿼리는 이 값과 상관없이 늘 남긴다
    |                    off   = 실패만
    |                    write = 데이터를 바꾼 쿼리( INSERT · UPDATE · DELETE … ) 전부 + 느린 쿼리( slow_ms 넘는 SELECT ) — 운영 기본
    |                    all   = 전부 ( 개발 기본 · 운영에서 깊게 볼 때 잠깐 )
    |                    예전 값 true = all · false = off
    | slow_ms        : 느린 쿼리 기준( ms ) — 넘으면 단계와 상관없이( off 빼고 ) SLOW 로 남긴다
    | days           : 보관 일수 ( 지난 날짜 폴더는 새 날 폴더를 만들 때 지운다 · 0 = 지우지 않음 )
    | sql_skip_tables: 남기지 않을 테이블 ( 요청마다 도는 캐시 · 세션 — 양만 많고 쓸모가 적다 )
    */
    'log' => [
        // 기본 : 운영( APP_ENV=production ) = write · 그 밖 = all — 업체가 MES_SQL_LOG 로 바꾼다 ( 비밀번호 해시 · 토큰은 *** 로 가린다 )
        'sql'             => (static function () {
            $v = env('MES_SQL_LOG');
            if ($v === true) return 'all';
            if ($v === false) return 'off';
            $v = strtolower(trim((string) $v));
            return in_array($v, ['off', 'write', 'all'], true) ? $v : (env('APP_ENV', 'production') === 'production' ? 'write' : 'all');
        })(),
        'slow_ms'         => (int) env('MES_SQL_SLOW_MS', 500),
        'days'            => (int) env('MES_LOG_DAYS', 30),
        'sql_skip_tables' => ['cache', 'cache_locks', 'sessions', 'jobs', 'job_batches', 'failed_jobs'],
        'sql_max_length'  => 5000,
    ],

    'calc_vars' => [
        'CUT'  => [['line', 'ext_n01']],        // 절단 길이 — BOM 줄
        'KERF' => [['material', 'ext_n02']],    // 톱날 손실 — 자재 품목
        'LOSS' => [['product', 'ext_n02']],     // 로스율 % — 제품 품목
    ],
];
