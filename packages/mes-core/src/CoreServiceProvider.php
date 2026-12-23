<?php

namespace MesCore;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use MesCore\Auth\Models\User;
use MesCore\Auth\Observers\UserObserver;
use MesCore\Menu\Services\MenuPermissionService;
use MesCore\Basic\Services\PolicyService;
use MesCore\Basic\Services\ExcelLayouts;
use MesCore\Basic\Services\Import\ExcelImportService;
use MesCore\Config\Imports\ItemImport;
use MesCore\Config\Imports\PartnerImport;
use MesCore\Basic\Services\AttachmentService;
use MesCore\Config\Models\Item;
use MesCore\Config\Models\Partner;
use MesCore\Order\Models\SalesOrder;
use MesCore\Purchase\Models\PurchaseOrder;
use MesCore\Stock\Models\StockTxnLine;
use MesCore\Production\Models\WorkOrder;

class CoreServiceProvider extends ServiceProvider {

    // 모듈 코드 → Core 라우트 파일
    //   모듈 코드 = config/mes.php modules = 메뉴 module_code = src/app/Modules/{코드} ( 켜고 끄는 단위 · 메뉴 대분류 )
    //   Core 폴더( 네임스페이스 )는 기능 단위라 이름이 다를 수 있다 ( 예: Material = Purchase + Stock )
    //   의존 : Production 은 Material( 자재출고 · 재고 ) · Quality( 입고검사 )는 Material( 입고 )이 함께 켜져야 한다
    //   Outsourcing( 외주 · 12-09 )은 Production( 작업지시 · 공정 실적 · 자재출고 )이 함께 켜져야 한다 — Production 은 없어도 된다
    //   Product · Shipment 는 아직 Core 라우트 없음 ( 메뉴만 )
    private const MODULE_ROUTES = [
        'Order'      => ['order.php'],
        'Material'   => ['purchase.php', 'stock.php'],
        'Quality'    => ['quality.php'],
        'Production' => ['production.php'],
        'Outsourcing' => ['outsourcing.php'],   // 외주관리 — Production 필요
        'Shipment'   => ['shipment.php'],   // Order · Material 필요 ( 수주 줄 · 재고 엔진 )
        'Product'    => ['product.php'],    // Material 필요 ( 재고 엔진 · 창고이동 )
        'Label'      => ['label.php'],      // 바코드 라벨 — Material 필요 ( LOT ) · 출하 라벨은 Shipment
        'Document'   => ['document.php'],   // DATA 관리 — 문서관리( 웹 폴더 )
        'Equip'      => ['equip.php'],      // 설비관리 — 공구 관리( 11-30 ) · Material 필요 ( 재고 엔진 )
        'Approval'   => ['approval.php'],   // 전자결재 ( 12-21 ) — 결재함 · 결재선 관리
        'BI'         => ['bi.php'],         // 경영분석 ( 12-23 ) — 판매현황 · 구매현황 ( 조회 전용 )
    ];

    public function register(): void {
        $this->mergeConfigFrom(
            __DIR__ . '/../config/mes.php', 'mes'
        );

        // 로그 채널 ( 날짜별 폴더 — sql · error · app ) — 설정을 읽기 전에
        \MesCore\Support\Logging\MesLogging::registerChannels();

        // 정책 서비스 : 요청 안에서 한 인스턴스 ( 정의 · 값을 한 번만 읽는다 )
        $this->app->singleton(PolicyService::class);

        // 엑셀 일괄 등록 : 엔티티별 핸들러를 엔진에 등록 ( 업체 모듈은 resolving 으로 더 붙일 수 있다 )
        $this->app->singleton(ExcelImportService::class, function ($app) {
            $service = new ExcelImportService($app->make(ExcelLayouts::class));
            $service->register(new ItemImport());
            $service->register(new PartnerImport());
            return $service;
        });

        // 첨부파일 : 붙일 수 있는 대상 → 권한을 따를 화면 · 대상 모델 ( 업체 모듈은 resolving 으로 더 붙일 수 있다 )
        $this->app->singleton(AttachmentService::class, function () {
            $service = new AttachmentService();
            $service->register('item', 'Config/ItemManage', Item::class);
            $service->register('partner', 'Config/PartnerManage', Partner::class);
            $service->register('sales_order', ['Order/SalesOrderManage', 'Document/CertManage', 'Order/RepairOrderManage'], SalesOrder::class);   // 성적서 관리 [수주] 탭에서도 ( 12-01 · 같은 파일 )
            $service->register('purchase_order', 'Purchase/PurchaseOrderManage', PurchaseOrder::class);
            // 입고 줄 ( 성적서 등 ) — 검사 전에도 붙인다. 입고검사 · 입고관리 어느 쪽 권한으로도
            $service->register('receipt_line', ['Quality/IncomingInspection', 'Purchase/ReceiptManage'], StockTxnLine::class);
            $service->register('work_order', 'Production/WorkOrderManage', WorkOrder::class);
            // 지시 공정 ( 공정검사 성적서 · 11-18 ) — 검사 공정 · 초중종 공정 · 검사 전후 언제든 · 공정검사 권한
            $service->register('work_order_op', ['Quality/ProcessInspection', 'Production/OpResult'], \MesCore\Production\Models\WorkOrderOp::class);   // 공정실적의 [검사] 창에서도 ( 11-19 )
            // 출하 줄 ( 출하검사 성적서 ) — 출하검사 · 출하관리 어느 쪽 권한으로도
            $service->register('shipment_line', ['Quality/ShippingInspection', 'Shipment/ShipmentManage'], \MesCore\Shipment\Models\ShipmentLine::class);
            // 클레임 품목 줄 ( 사진 · 고객 문서 ) — 클레임관리 권한
            $service->register('claim_line', 'Shipment/ClaimManage', \MesCore\Shipment\Models\ClaimLine::class);
            // 문서관리 폴더 ( 웹 폴더 ) — 파일 삭제는 삭제 권한 ( 다른 첨부는 쓰기 권한 )
            $service->register(\MesCore\Document\Models\DocFolder::REF_TYPE, 'Document/DocumentManage', \MesCore\Document\Models\DocFolder::class, 'can_delete');
            // 도면 버전 ( 11-27 ) — 도면 버전 관리 권한 ( 올리기 · 지우기 = 쓰기 )
            $service->register(\MesCore\Document\Models\DrawingVersion::REF_TYPE, ['Document/DrawingManage', 'Order/SalesOrderManage'], \MesCore\Document\Models\DrawingVersion::class);   // 수주 품목 도면 ( 12-01 · 수주관리 권한으로도 올림 )
            // CAD · NC DATA ( 12-01 · 품목별 파일 ) — 메뉴마다 따로 · 삭제는 삭제 권한
            $service->register('item_cad', 'Document/CadDataManage', \MesCore\Config\Models\Item::class, 'can_delete');
            $service->register('item_nc', 'Document/NcDataManage', \MesCore\Config\Models\Item::class, 'can_delete');
            return $service;
        });
    }

    public function boot(): void {
        // 개발 서버가 꺼졌는데 public/hot 이 남았으면 빌드 결과물로 ( 하얀 화면 방지 · 개발 환경만 · 12-03 )
        \MesCore\Support\ViteHotGuard::apply();

        // Config 퍼블리시 (업체에서 config/mes.php 커스텀 가능)
        $this->publishes([
            __DIR__ . '/../config/mes.php' => config_path('mes.php'),
        ], 'mes-core-config');

        // 쿼리 로그 · 쿼리 오류 ( sql.log )
        \MesCore\Support\Logging\MesLogging::boot($this->app);

        // 활동 로그 ( 누가 · 어느 메뉴에서 · 무엇을 — 표 activity_log · 11-12 ) : web 묶음 맨 뒤 ( 세션 · 로그인 뒤 · 라우트 미들웨어 바깥 )
        $router = $this->app->make('router');   // $this->app['router'] 와 같다 ( 편집기 타입 경고만 피함 · 12-15 )
        $router->prependMiddlewareToGroup('web', \MesCore\Support\ApplySessionLifetime::class);   // 로그인 유지 시간 ( 12-22 · 시스템 설정 — 세션 시작 전 )
        $router->prependMiddlewareToGroup('web', \MesCore\Support\Logging\AttachRequestId::class);   // 응답 머리 X-Request-Id ( 12-03 · 화면 오류 번호 )
        $router->pushMiddlewareToGroup('web', \MesCore\Support\ActivityLogger::class);
        $router->pushMiddlewareToGroup('web', \MesCore\Support\NotifyStampHeader::class);   // 응답 머리 X-Notify-Ver ( 12-22 · 종이 바로 안다 )

        // 마이그레이션 등록
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        // 콘솔 명령
        if ($this->app->runningInConsole()) {
            $this->commands([
                \MesCore\Console\ResetTransactionsCommand::class,   // mes:reset-transactions — 업무 데이터 초기화
                \MesCore\Console\DemoBuildCommand::class,           // mes:demo-build — 화면 시연용 DB ( 12-15 )
                \MesCore\Console\PruneCommand::class,               // mes:prune — 만료 캐시 · 활동 로그 보관 정리 ( 12-22 )
            ]);
        }

        // 매일 정리 ( 12-22 ) — 서버 cron 에 「* * * * * php artisan schedule:run」 한 줄이 있어야 돈다
        $this->callAfterResolving(\Illuminate\Console\Scheduling\Schedule::class, function (\Illuminate\Console\Scheduling\Schedule $schedule) {
            $schedule->command('mes:prune')->dailyAt('03:30')->withoutOverlapping();
        });

        // 라우트 등록
        $this->loadRoutes();

        // Observer 등록
        User::observe(UserObserver::class);

        // 메뉴 권한 Gate 등록
        $this->registerMenuGates();

        // 세션 데이터 공유
        View::composer('*', function ($view) {
            if( Auth::check() ) {
                $sessionData = (object) [
                    'userId'    => Session::get('user_id'),
                    'userIdx'   => Session::get('user_idx'),
                    'userLevel' => Session::get('user_level'),
                    'userName'  => Session::get('user_name'),
                    'partCode'  => Session::get('part_code'),
                ];

                $view->with('mSession', $sessionData);
            }
        });
    }

    protected function registerMenuGates(): void {
        $service = $this->app->make(MenuPermissionService::class);

        Gate::define('menu.read', function (User $user, string $menuCode) use ($service) {
            return $service->can($user, $menuCode, 'can_read');
        });

        Gate::define('menu.write', function (User $user, string $menuCode) use ($service) {
            return $service->can($user, $menuCode, 'can_write');
        });

        Gate::define('menu.delete', function (User $user, string $menuCode) use ($service) {
            return $service->can($user, $menuCode, 'can_delete');
        });
    }

    protected function loadRoutes(): void {
        // 바뀜 도장 ( 12-22 · ChangeStamp ) — web 묶음 밖 : 세션 · 로그인 없이 ( 물어도 세션이 늘지 않는다 ) · 이름은 정해진 꼴만
        Route::get('/stamp/{key}', [\MesCore\Basic\Controllers\NotificationController::class, 'stamp'])
            ->where('key', \MesCore\Support\ChangeStamp::PATTERN)->name('stamp');

        Route::middleware('web')->group(function () {
            // Core 라우트
            $this->loadRoutesFrom(__DIR__ . '/../routes/auth.php');
            $this->loadRoutesFrom(__DIR__ . '/../routes/menu.php');
            $this->loadRoutesFrom(__DIR__ . '/../routes/basic.php');
            $this->loadRoutesFrom(__DIR__ . '/../routes/common.php');
            $this->loadRoutesFrom(__DIR__ . '/../routes/config.php');
            $this->loadRoutesFrom(__DIR__ . '/../routes/attachment.php');

            // 업무 모듈 ( 패키지 ) — 늘 읽는다 ( 12-21 ) : 켜고 끄기는 시스템 설정 > 모듈( DB )이 메뉴 · 권한에서 한다
            //   운영은 라우트를 캐시( optimize )하므로 모듈에 따라 라우트를 빼면 켜고 끌 때마다 재시작이 필요하다 · 꺼진 모듈의 화면 · API 는 MenuAuth 가 막는다
            foreach (self::MODULE_ROUTES as $files) {
                foreach ($files as $file) {
                    $this->loadRoutesFrom(__DIR__ . '/../routes/' . $file);
                }
            }

            // 업체 모듈 라우트 ( src/app/Modules/{모듈 코드}/routes.php ) — Core 다음이라 같은 주소면 업체가 이긴다
            foreach (glob(base_path('app/Modules/*/routes.php')) ?: [] as $path) {
                $this->loadRoutesFrom($path);
            }

            // 제네릭 페이지 라우트 ( 반드시 마지막 - 매칭 안 된 경로를 url_path 로 조회해 렌더 )
            Route::fallback([\MesCore\Page\Controllers\PageController::class, 'show']);
        });
    }
}
