<?php

namespace MesCore\Menu\Models;

use Illuminate\Support\Facades\Auth;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use MesCore\Basic\Services\PolicyService;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use MesCore\Database\Factories\Menu\MenuFactory;

class Menu extends Model {
    use \MesCore\Support\SerializesLocalDate;   // 날짜 JSON = KST ( 12-02 · 기본은 UTC 로 바꿔 9 시간 어긋나 보였다 )
    use HasFactory;

    protected static function newFactory() {
        return MenuFactory::new();
    }

    protected $table = 'system_menu';
    protected $primaryKey = 'menu_idx';
    public $incrementing = true;
    protected $fillable = [
        'menu_name',
        'menu_code',
        'parent_menu_code',
        'top_menu_code',
        'menu_depth',
        'module_code',
        'feature_key',
        'menu_route_name',
        'url_path',
        'page_component',
        'page_options',
        'menu_icon',
        'is_use',
        'is_display',
        'is_admin',
        'read_only',
        'create_account_idx',
        'update_account_idx',
        'remark',
    ];
    protected $attributes = [
        'is_use' => 'Y',
        'is_display' => 'Y',
        'read_only'  => 'N',
    ];

    const CREATED_AT = 'create_datetime';
    const UPDATED_AT = 'update_datetime';

    public static function validateMenuData(?int $ignoreId = null): array {
        // 수정 시에는 자기 자신을 unique 검사에서 제외
        $codeUnique = 'unique:system_menu,menu_code';
        $pathUnique = 'unique:system_menu,url_path';
        if ($ignoreId !== null) {
            $codeUnique .= ',' . $ignoreId . ',menu_idx';
            $pathUnique .= ',' . $ignoreId . ',menu_idx';
        }

        return [
            // 최상위 메뉴는 직접 입력( 1000 · 2000 … ) · 하위 메뉴는 비우면 자동 생성 ( 등록 : nextCode · 수정 : 기존 코드 유지 )
            'menu_code'        => 'required_without:parent_menu_code|nullable|string|max:30|' . $codeUnique,
            'top_menu_code'    => 'required|string|max:30',
            'parent_menu_code' => 'nullable|string|max:30|exists:system_menu,menu_code',
            'menu_name'        => 'required|string|max:50',
            'menu_depth'       => 'required|integer|min:1',
            'module_code'      => 'required|string|max:50',
            'menu_route_name'  => 'nullable|string|max:50',
            // 접속 경로: '/order/list' 형태 ( 슬래시로 시작, 영숫자/-/_/ 만 )
            'url_path'         => 'nullable|string|max:150|regex:/^\/[A-Za-z0-9\/_-]*$/|' . $pathUnique,
            // 렌더할 컴포넌트: 'Modules/Order/Pages/OrderList' 형태 ( 경로 탈출 차단 )
            'page_component'   => 'nullable|string|max:150|regex:/^[A-Za-z0-9\/_]+$/',
            // 화면 옵션 : JSON 객체 ( 같은 화면을 여러 메뉴가 쓸 때 메뉴마다 다르게 — 예 {"warehouse_filter": false} )
            'page_options'     => 'nullable|string|max:500|json',
            'menu_icon'        => 'nullable|string|max:50',
            'is_use'           => 'sometimes|in:Y,N',
            'is_display'       => 'sometimes|in:Y,N',
            // 조회 전용 : 같은 화면을 이력 메뉴로 한 번 더 쓸 때 — 쓰기 · 삭제 권한이 항상 꺼진다
            'read_only'        => 'sometimes|in:Y,N',
            'remark'           => 'nullable|string',
        ];
    }

    // 하위 메뉴 코드 자동 생성 — 숫자만, 단계마다 두 자리 ( 최상위 메뉴는 직접 입력 )
    //   2단계 = 최상위의 끝 '00' 자리에 01 ~ 99 ( 1000 → 1001 ) · 3단계 이하 = 부모 코드 + 01 ~ 99 ( 4005 → 400501 )
    //   형제 중 가장 큰 번호 + 1
    public static function nextCode(string $parentCode): string {
        $parent = static::where('menu_code', $parentCode)->first(['menu_code', 'parent_menu_code']);
        $prefix = ($parent && $parent->parent_menu_code === null && str_ends_with($parentCode, '00'))
            ? substr($parentCode, 0, -2)
            : $parentCode;

        $used = static::where('menu_code', 'like', $prefix . '__')->pluck('menu_code')
            ->filter(fn ($c) => strlen($c) === strlen($prefix) + 2 && ctype_digit(substr($c, -2)))
            ->map(fn ($c) => (int) substr($c, -2))
            ->all();

        for ($n = ($used ? max($used) : 0) + 1; $n <= 99; $n++) {
            $code = $prefix . sprintf('%02d', $n);
            if (!static::where('menu_code', $code)->exists()) {
                return $code;
            }
        }
        throw new \RuntimeException('NoFreeMenuCode');
    }

    // 등록 : 하위 메뉴의 코드를 비웠으면 자동 생성 ( 최상위는 검증에서 필수 )
    private static function withMenuCode(array $data): array {
        if (empty($data['menu_code'])) {
            $data['menu_code'] = static::nextCode($data['parent_menu_code']);
        }
        return $data;
    }

    public static function createUserMenu(Request $request): self {
        $validatedData = $request->validate(self::validateMenuData());

        return DB::transaction(function () use ($validatedData) {
            $menu = static::create(array_merge(static::withMenuCode($validatedData), [
                'is_admin' => 'N',
                'create_account_idx' => Auth::id()
            ]));

            // 사용자 메뉴의 레벨 옵션 = 상한(cap)이므로 전부 Y. 실제 권한은 템플릿/개인 지정으로 부여
            // ( 새 메뉴는 템플릿에 행이 없으므로 누구에게도 자동 노출되지 않음 )
            $menu->menuOptions()->createMany([
                ['menu_level' => 0,  'menu_sort' => 0, 'can_read' => 'Y', 'can_write' => 'Y', 'can_delete' => 'Y', 'create_account_idx' => Auth::id()],
                ['menu_level' => 1,  'menu_sort' => 0, 'can_read' => 'Y', 'can_write' => 'Y', 'can_delete' => 'Y', 'create_account_idx' => Auth::id()],
                ['menu_level' => 10, 'menu_sort' => 0, 'can_read' => 'Y', 'can_write' => 'Y', 'can_delete' => 'Y', 'create_account_idx' => Auth::id()],
                ['menu_level' => 99, 'menu_sort' => 0, 'can_read' => 'Y', 'can_write' => 'Y', 'can_delete' => 'Y', 'create_account_idx' => Auth::id()],
            ]);
            $menu->moveToEnd();

            return $menu;
        });
    }

    public static function createAdminMenu(Request $request): self {
        $validatedData = $request->validate(self::validateMenuData());

        return DB::transaction(function () use ($validatedData) {
            $menu = static::create(array_merge(static::withMenuCode($validatedData), [
                'is_admin' => 'Y',
                'create_account_idx' => Auth::id()
            ]));

            $menu->menuOptions()->createMany([
                ['menu_level' => 0, 'menu_sort' => 0, 'can_read' => 'Y', 'can_write' => 'Y', 'can_delete' => 'Y', 'create_account_idx' => Auth::id()],
                ['menu_level' => 1, 'menu_sort' => 0, 'can_read' => 'Y', 'can_write' => 'N', 'can_delete' => 'N', 'create_account_idx' => Auth::id()],
            ]);
            $menu->moveToEnd();

            return $menu;
        });
    }

    // 같은 부모 · 같은 레벨 형제의 맨 뒤 정렬 번호 ( 레벨 옵션 행을 새로 만들 때 )
    public static function nextSort(?string $parentCode, int $level, ?int $exceptIdx = null): int {
        $max = DB::table('system_menu_option as smo')
            ->join('system_menu as sm', 'sm.menu_idx', '=', 'smo.menu_idx')
            ->where('smo.menu_level', $level)
            ->when($exceptIdx, fn ($q) => $q->where('sm.menu_idx', '<>', $exceptIdx))
            ->when($parentCode === null,
                fn ($q) => $q->whereNull('sm.parent_menu_code'),
                fn ($q) => $q->where('sm.parent_menu_code', $parentCode))
            ->max('smo.menu_sort');

        return (int) $max + 1;
    }

    // 새 메뉴 · 상위 메뉴를 바꾼 메뉴 → 모든 레벨에서 형제 맨 뒤로
    public function moveToEnd(): void {
        foreach ($this->menuOptions()->get() as $opt) {
            $opt->update(['menu_sort' => static::nextSort($this->parent_menu_code, (int) $opt->menu_level, $this->menu_idx)]);
        }
    }

    // 연결된 기능 스위치가 꺼진 메뉴 제외 ( 정책-설정-설계 §7 메뉴 노출 ① )
    //   사이드바 · 페이지 접근 · API 권한 · 권한 설정 화면이 같은 기준을 쓴다
    public function scopeFeatureEnabled(Builder $query): Builder {
        $policy   = app(PolicyService::class);
        $disabled = collect($policy->definitions())
            ->filter(fn ($def) => $def['category'] === 'FEATURE')
            ->keys()
            ->reject(fn ($key) => $policy->isEnabled($key))
            ->values()
            ->all();

        return $query->where(fn ($q) => $q->whereNull($this->qualifyColumn('feature_key'))
                                          ->orWhereNotIn($this->qualifyColumn('feature_key'), $disabled ?: ['']));
    }

    public function menuOptions(): HasMany {
        return $this->hasMany(MenuOption::class, 'menu_idx', 'menu_idx');
    }
}
