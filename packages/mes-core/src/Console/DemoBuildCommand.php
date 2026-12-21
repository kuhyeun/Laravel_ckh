<?php

namespace MesCore\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use MesCore\Console\Demo\DemoFlows;
use MesCore\Console\Demo\DemoMaster;

/**
 * 화면 시연용 DB 만들기 ( 12-15 ) — 기준정보 · 업무 데이터를 샘플로 채운 별도 DB
 *
 *   php artisan mes:demo-build                          laravel_demo 를 처음부터 다시 만든다 ( 있으면 지우고 )
 *   php artisan mes:demo-build --db=abc_demo            이름을 바꿔서 ( 반드시 _demo 로 끝나야 한다 )
 *   php artisan mes:demo-build --from=laravel           계정 · 메뉴 · 설정을 가져올 DB ( 기본 = 지금 .env 의 DB )
 *   php artisan mes:demo-build --master-only            기준정보까지만 ( 업무 데이터 없이 )
 *
 *   하는 일
 *     1. 대상 DB 를 지우고 다시 만든다 → 가져올 DB 의 표 구조를 그대로 ( SHOW CREATE TABLE )
 *     2. 시스템 표( 계정 · 권한 · 메뉴 · 코드 · 정책 · 그리드 설정 · 라벨 / 문서 양식 )는 가져올 DB 에서 복사 — 같은 아이디로 로그인
 *     3. 기준정보는 샘플로 새로 만든다 ( DemoMaster — 정밀가공 부품 느낌 · 공정 / LOT 규칙 / 검사 기준은 가져올 DB 것 그대로 )
 *     4. 업무 데이터 ( DemoFlows — 최근 약 8주 · 수주 → 출하 여러 경우 · 화면이 쓰는 서비스를 그대로 불러 만든다 )
 *   같은 seed 면 늘 같은 데이터 · 날짜는 실행한 날 기준
 *   가져올 DB 는 읽기만 한다 · 대상 이름이 _demo 로 끝나지 않거나 가져올 DB 와 같으면 거부
 */
class DemoBuildCommand extends Command {

    protected $signature = 'mes:demo-build
        {--db=laravel_demo : 만들 DB 이름 ( _demo 로 끝나야 함 )}
        {--from= : 계정 · 메뉴 · 설정을 가져올 DB ( 기본 = 지금 연결된 DB )}
        {--seed=1 : 무작위 값 고정 번호}
        {--master-only : 기준정보까지만 만든다}';

    protected $description = '화면 시연용 DB 를 샘플 기준정보 · 업무 데이터로 새로 만든다';

    // 가져올 DB 에서 그대로 복사하는 표 ( 시스템 · 양식 — 기준정보 · 업무 전표는 복사하지 않는다 )
    public const COPY = [
        'account_member', 'account_menu_permission', 'permission_template', 'permission_template_menu',
        'system_menu', 'system_menu_option', 'system_code_group', 'system_code',
        'system_config', 'system_config_override', 'system_module', 'calc_def', 'user_grid_setting', 'notification_pref', 'notice',
        'label_template', 'doc_folder', 'doc_template', 'migrations',
        // 기준정보 중 업체 설정에 가까운 것 — 공정( 시스템 공정 포함 ) · LOT 규칙 · 검사 항목 / 기준 · 리드타임
        'process', 'lot_rule', 'inspection_item', 'inspection_spec', 'inspection_spec_item', 'lead_time',
    ];

    public function handle(): int {
        if (app()->environment('production')) {
            $this->error('운영 환경에서는 실행할 수 없습니다.');
            return self::FAILURE;
        }
        $target = (string) $this->option('db');
        $source = (string) ($this->option('from') ?: config('database.connections.mysql.database'));
        if (!preg_match('/^[A-Za-z0-9_]+_demo$/', $target)) {
            $this->error("만들 DB 이름은 영문 · 숫자 · _ 로 _demo 로 끝나야 합니다. ( {$target} )");
            return self::FAILURE;
        }
        if (!preg_match('/^[A-Za-z0-9_]+$/', $source) || $source === $target) {
            $this->error("가져올 DB 가 올바르지 않습니다. ( {$source} ) — --from=laravel 처럼 지정하세요.");
            return self::FAILURE;
        }
        $exists = DB::select('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$source]);
        if (!$exists) {
            $this->error("가져올 DB {$source} 가 없습니다.");
            return self::FAILURE;
        }

        $started = microtime(true);
        $this->info("시연 DB {$target} 를 만듭니다 ( 가져올 DB : {$source} )");

        // 가져올 DB 연결 ( 읽기 ) · 기본 연결은 대상 DB 로 바꾼다
        config(['database.connections.demo_src' => array_merge(config('database.connections.mysql'), ['database' => $source])]);
        DB::statement("DROP DATABASE IF EXISTS `{$target}`");
        DB::statement("CREATE DATABASE `{$target}` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci");
        config(['database.connections.mysql.database' => $target]);
        DB::purge('mysql');
        DB::reconnect('mysql');

        // 1. 표 구조
        $tables = collect(DB::connection('demo_src')->select('SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ?', [$source, 'BASE TABLE']))->pluck('t');
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables as $t) {
            $row = (array) DB::connection('demo_src')->selectOne("SHOW CREATE TABLE `{$t}`");
            $sql = preg_replace('/ AUTO_INCREMENT=\d+/', '', $row['Create Table']);
            DB::statement($sql);
        }
        $this->line("  표 {$tables->count()}개 구조를 만들었습니다.");

        // 2. 시스템 표 복사
        foreach (self::COPY as $t) {
            if ($tables->contains($t)) {
                DB::statement("INSERT INTO `{$target}`.`{$t}` SELECT * FROM `{$source}`.`{$t}`");
            }
        }
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        $this->line('  계정 · 메뉴 · 설정 · 공정 · LOT 규칙 · 검사 기준을 복사했습니다.');

        // 3. 기준정보
        mt_srand((int) $this->option('seed'));
        $master = (new DemoMaster($this))->build();

        // 4. 업무 데이터
        if (!$this->option('master-only')) {
            (new DemoFlows($this, $master))->build();
        }

        Artisan::call('cache:clear');
        $sec = round(microtime(true) - $started, 1);
        $this->info("끝 ( {$sec}초 ) — 시연 화면은 .env 에 DB_DATABASE={$target} 로 띄우세요.");
        return self::SUCCESS;
    }
}
