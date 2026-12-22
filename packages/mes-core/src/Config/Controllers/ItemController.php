<?php

namespace MesCore\Config\Controllers;

use MesCore\Http\Controller;
use MesCore\Config\Models\Bom;
use MesCore\Config\Models\BomLine;
use MesCore\Config\Models\Item;
use MesCore\Config\Models\LeadTime;
use MesCore\Config\Models\ItemPartner;
use MesCore\Config\Models\Partner;
use MesCore\Basic\Services\PolicyService;
use MesCore\Config\Models\Routing;
use MesCore\Config\Services\RoutingService;
use MesCore\Config\Services\BomService;
use MesCore\Config\Services\SpecCodeService;
use MesCore\Config\Models\BomLineSubstitute;
use MesCore\Config\Validation\ItemRules;
use MesCore\Basic\Services\Import\ExcelImportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

// 품목관리 ( BAS-02 )
//   탭 4 추가정보 : 정책 덮어쓰기( 입고검사 · 출하검사 · 차감 위치 ) + 리드타임( lead_time 품목 행 )을 품목 저장과 한 트랜잭션으로
//     덮어쓰기 · 리드타임 저장 권한은 이 화면의 쓰기 권한 ( 정책-설정-설계 §7 )
//   삭제하지 않는다 → is_use = N 으로 내림 ( ADR 0019 )
//   공정 탭 : 라우팅 틀( ① )을 골라 공정을 고치면 저장 때 품목 전용 라우팅( ② ) — docs/라우팅-3단계-설계.md
//     item.routing_idx = ② · 미사용 처리하면 ② 도 미사용
class ItemController extends Controller {
    use \MesCore\Http\Concerns\SearchesKeyword;   // 검색 조건 ( 11-30 )
    use \MesCore\Http\Concerns\RespondsWithList;  // 서버 페이징 · 정렬 · 엑셀 ( 12-14 · page 없으면 예전처럼 { items } )

    // 같은 값끼리 순서 고정 ( 페이지마다 흔들리지 않게 )
    protected function listTieBreaker(): ?string {
        return 'item_idx';
    }

    public function __construct(private RoutingService $routings, private BomService $boms, private SpecCodeService $specs) {}

    // 대분류별로 품목 단위 덮어쓰기가 의미 있는 정책 ( 자재는 입고 · 소비, 제품은 입고 · 출하 )
    private const POLICY_KEYS_BY_TYPE = [
        'MATERIAL' => ['quality.incoming_inspection', 'material.consume_source', 'material.consume_timing', 'material.consume_mode'],
        'PRODUCT'  => ['quality.incoming_inspection', 'quality.shipping_inspection', 'shipment.consume_source'],
    ];

    // 화면 전용 칸의 이름 ( 기본 정보 칸은 ItemRules::ATTRIBUTES )
    private const EXTRA_ATTRIBUTES = [
        'main_material'                => '주 자재',
        'main_material.child_item_idx' => '주 자재',
        'main_material.qty'            => '주 자재 소요',
        'main_material.yield_qty'      => '주 자재의 자재당 생산 수량',
        'routing_lines'                => '공정',
        'partners'                     => '거래처',
        'partners.*.partner_idx'       => '거래처',
        'partners.*.contact_name'      => '담당자 이름',
        'partners.*.contact_phone'     => '담당자 번호',
        'partners.*.unit_price'        => '단가',
        'partners.*.remark'            => '비고',
    ];

    // 목록 : 검색어( 품번·품명 ) + 대분류 + 사용 여부( Y / N / 전체 )
    //   page 가 오면 서버 페이징 { rows, total, page, perPage } · export=1 이면 엑셀 전체 · 둘 다 없으면 { items } ( 다른 화면 호환 )
    public function list(Request $request) {
        $validated = $request->validate([
            'keyword'   => 'nullable|string|max:100',
            'item_type' => ['nullable', Rule::in(array_keys(Item::KINDS_BY_TYPE))],
            'is_use'    => 'nullable|in:Y,N',
        ]);

        $query = Item::query()
            ->where('item_type', '!=', Item::TYPE_TOOL)   // 공구는 공구 관리에서만 ( 11-30 )
            ->tap(fn ($q) => $this->applyKeyword($q, $validated['keyword'] ?? null, [   // 검색 조건 ( 11-30 · 통합검색 = 전부 )
                'item_code' => fn ($q, $kw) => $q->where('item_code', 'like', $kw),
                'item_name' => fn ($q, $kw) => $q->where('item_name', 'like', $kw),
                'spec' => fn ($q, $kw) => $q->where('spec', 'like', $kw),
                'material' => fn ($q, $kw) => $q->where('material', 'like', $kw),
            ]))
            ->when($validated['item_type'] ?? null, fn ($q, $type) => $q->where('item_type', $type))
            ->when($validated['is_use'] ?? null, fn ($q, $isUse) => $q->where('is_use', $isUse))
            ->orderBy('item_code')
            ->orderBy('item_idx');

        // BOM · 사용처 유무 ( 12-22 ) — 이 페이지 품목만 한 번에 · 활성 품목 BOM 기준
        //   has_bom : 제품의 활성 BOM 이 있는가 / used_in : 이 품목을 쓰는 활성 BOM 이 있는가( 주 자재 · 대체 자재 )
        $prepare = function ($rows) {
            $ids = $rows->pluck('item_idx')->all();
            if (!$ids) return;
            $hasBom = Bom::itemBoms()->where('is_active', 'Y')->whereIn('item_idx', $ids)->pluck('item_idx')->flip();
            $active = DB::table('bom')->where('owner_type', Bom::OWNER_ITEM)->where('is_active', 'Y')->select('bom_idx');
            $usedIn = DB::table('bom_line')->whereIn('bom_idx', $active)->whereIn('child_item_idx', $ids)->distinct()->pluck('child_item_idx')
                ->merge(DB::table('bom_line_substitute as s')->join('bom_line as l', 'l.bom_line_idx', '=', 's.bom_line_idx')
                    ->whereIn('l.bom_idx', $active)->whereIn('s.child_item_idx', $ids)->distinct()->pluck('s.child_item_idx'))
                ->flip();
            $rows->each(function ($r) use ($hasBom, $usedIn) {
                $r->setAttribute('has_bom', $r->item_type === 'PRODUCT' ? ($hasBom->has($r->item_idx) ? 'Y' : 'N') : null);
                $r->setAttribute('used_in', $usedIn->has($r->item_idx) ? 'Y' : 'N');
            });
        };

        return $this->listResponse($request, $query, [
            'item_code', 'item_name', 'item_type', 'item_kind', 'spec_unit', 'spec', 'material',
            'safety_stock', 'std_sale_price', 'procure_type', 'is_sale', 'is_use',
        ], 'items', null, $prepare);
    }

    public function show(int $itemIdx) {
        $item = Item::find($itemIdx);
        if (!$item || $item->item_type === Item::TYPE_TOOL) {   // 공구는 공구 관리에서 ( 11-30 )
            return response()->json(['message' => 'NotFound'], 404);
        }

        return response()->json(['item' => $item]);
    }

    // 품목 상세 [BOM] · [사용처] 탭 ( 12-22 · 조회만 — 고치기는 BOM관리 ) — 품목관리 읽기 권한
    //   up : 이 품목이 들어가는 위 품목 ( whereUsed ) · 제품의 하위 구성은 bomTree ( 흐름도 )
    //   bom_url : BOM관리 화면 주소 ( 그 화면을 읽을 수 있을 때만 — [BOM관리 열기] 는 새 탭 )
    public function bom(int $itemIdx) {
        $item = Item::find($itemIdx);
        if (!$item || $item->item_type === Item::TYPE_TOOL) {
            return response()->json(['message' => 'NotFound'], 404);
        }
        $active = $this->boms->activeItemBom((int) $item->item_idx);
        $perm   = app(\MesCore\Menu\Services\MenuPermissionService::class);
        $bomUrl = $perm->canPageForMe('Config/BomManage', 'can_read')
            ? DB::table('system_menu')->where('page_component', 'Config/BomManage')->where('is_use', 'Y')->value('url_path')
            : null;
        return response()->json([
            'up'         => $this->boms->whereUsed((int) $item->item_idx),
            'active_bom' => $active ? ['bom_idx' => (int) $active->bom_idx, 'version' => $active->version, 'approved' => $active->isApproved()] : null,
            'bom_count'  => Bom::itemBoms()->where('item_idx', $item->item_idx)->count(),
            'bom_url'    => $bomUrl,
        ]);
    }

    // 품목 상세 [BOM] 탭의 트리 ( 12-22 · BomTree readonly ) — BOM관리 [트리 보기] 와 같은 모양 · 품목관리 읽기 권한 · 편집 없음
    public function bomTree(int $itemIdx) {
        $item = Item::find($itemIdx);
        if (!$item || $item->item_type !== 'PRODUCT') {
            return response()->json(['message' => 'NotFound'], 404);
        }
        return response()->json([
            'item'      => ['item_idx' => $item->item_idx, 'item_code' => $item->item_code, 'item_name' => $item->item_name, 'spec' => $item->spec, 'spec_unit' => $item->spec_unit],
            'can_write' => false,
        ] + $this->boms->treeData((int) $item->item_idx));
    }

    // 선택 삭제 = 미사용 처리 ( 소프트 삭제, ADR 0019 )
    //   물리 삭제하지 않음 → 과거 전표가 참조해도 깨지지 않고, 수정 화면에서 다시 사용으로 되살릴 수 있다
    //   이미 미사용인 품목은 건너뛰고, 대상이 하나도 없으면 404
    public function deleteMany(Request $request) {
        $validated = $request->validate([
            'item_idxs'   => 'required|array|min:1',
            'item_idxs.*' => 'integer',
        ]);

        $idxs = Item::whereIn('item_idx', array_values(array_unique($validated['item_idxs'])))->where('item_type', '!=', Item::TYPE_TOOL)->pluck('item_idx')->all();   // 공구 빼고 ( 11-30 )

        if (!$idxs) {
            return response()->json(['message' => 'NotFound'], 404);
        }

        try {
            // 모델 이벤트( 수정자 기록 )를 타도록 개별 저장
            $changed = 0;
            Item::whereIn('item_idx', $idxs)->where('is_use', 'Y')->get()
                ->each(function (Item $item) use (&$changed) {
                    $item->is_use = 'N';
                    $item->save();
                    if ($own = $this->routings->itemRouting($item->item_idx)) {
                        $this->routings->setUse($own, $item);   // 품목 라우팅도 미사용
                    }
                    $changed++;
                });

            return response()->json(['message' => 'Success', 'changed' => $changed], 200);
        } catch (\Throwable $e) {
            Log::error('품목 미사용 처리 실패 : ' . $e->getMessage());

            return response()->json(['message' => 'Failed'], 500);
        }
    }

    // 등록/수정 ( item_idx 있으면 수정 )
    public function save(Request $request) {
        $idx  = $request->input('item_idx');
        $item = $idx ? Item::find($idx) : new Item();
        if ($idx && (!$item || $item->item_type === Item::TYPE_TOOL)) {   // 공구는 공구 관리에서 ( 11-30 )
            return response()->json(['message' => 'NotFound'], 404);
        }

        $type = $request->input('item_type');

        // 새 품목인데 품번을 비웠으면 자동으로 매긴다 ( 자재 MT · 반제품 SM · 제품 PD + 일련번호 — CodeGenerator · 11-12 )
        if (!$item->exists && trim((string) $request->input('item_code')) === '' && isset(Item::KINDS_BY_TYPE[$type])) {
            $request->merge(['item_code' => \MesCore\Config\Services\CodeGenerator::item($type, $request->input('item_kind'))]);
        }

        // 기본 정보 규칙은 엑셀 일괄 등록과 같이 쓴다 ( ItemRules ) + 화면 전용 칸
        $validated = $request->validate(ItemRules::rules($item, $type, $request->input('spec')) + [
            // 주 자재 : 가공품은 제품 1 : 원자재 1 이 대부분 → 저장 시 BOM V1 을 대신 만들어 준다
            'main_material'                 => 'nullable|array',
            'main_material.child_item_idx'  => 'required_with:main_material|integer|exists:item,item_idx',
            'main_material.qty'             => 'required_with:main_material|numeric|gt:0|max:9999999999',
            'main_material.yield_qty'       => 'nullable|numeric|gt:0|max:9999',   // 자재당 = 자재 1개로 만드는 제품 수 ( 12-16 · 있으면 qty 는 1 ÷ N )
            'main_material.calc_code'       => 'nullable|string|max:30',
            'main_material.ext_n01'         => 'nullable|numeric|min:0|max:9999999999',
            // 이미 주 자재가 있는데 다른 자재를 고르면 : REPLACE 교체( 기본 ) / SUBSTITUTE 대체 자재로 추가 ( 주 자재는 그대로 )
            'main_material.mode'            => 'nullable|in:REPLACE,SUBSTITUTE',
            // 탭 4 : 정책 덮어쓰기 [ key => 값 | null( 따름 ) ] — 값 검증은 PolicyService
            'policies'   => 'nullable|array',
            'policies.*' => 'nullable|string|max:300',
            // 탭 4 : 리드타임 — DEFAULT( 기본값 따름 ) / ITEM( 품목별 5구간 )
            'lead_time'               => 'nullable|array',
            'lead_time.mode'          => 'required_with:lead_time|in:DEFAULT,ITEM',
            'lead_time.purchase_days' => 'nullable|integer|min:0|max:999',
            'lead_time.receive_days'  => 'nullable|integer|min:0|max:999',
            'lead_time.produce_days'  => 'nullable|integer|min:0|max:999',
            'lead_time.inspect_days'  => 'nullable|integer|min:0|max:999',
            'lead_time.pack_days'     => 'nullable|integer|min:0|max:999',
            // 공정 탭 : 품목 라우팅( ② ) 공정 줄 — 보내지 않으면( null ) 손대지 않음
            'routing_lines'           => 'nullable|array|max:100',
            // 거래처 탭 ( 11-25 ) : 구매처 N · 주 거래처 하나 — 보내지 않으면( null ) 손대지 않음
            'partners'                    => 'nullable|array|max:100',
            'partners.*.item_partner_idx' => 'nullable|integer',
            'partners.*.partner_idx'      => 'required|integer|exists:partner,partner_idx',
            'partners.*.is_main'          => 'required|in:Y,N',
            'partners.*.contact_name'     => 'nullable|string|max:50',
            'partners.*.contact_phone'    => 'nullable|string|max:30',
            'partners.*.unit_price'       => 'nullable|numeric|min:0|max:9999999999999',
            'partners.*.remark'           => 'nullable|string|max:500',
            // 세트 구성 ( 11-27 · 대분류 세트만 ) — 구성 품목 IDX 목록 ( 순서대로 · 수량 없음 )
            'set_items'                   => 'nullable|array|max:200',
            'set_items.*'                 => 'integer|distinct',
        ] + RoutingService::lineRules('routing_lines'), ItemRules::MESSAGES + [
            'main_material.qty.gt'                     => '주 자재 소요는 0보다 커야 합니다.',
            'main_material.yield_qty.gt'               => '주 자재의 자재당 생산 수량은 0보다 커야 합니다.',
            'main_material.qty.required_with'          => '주 자재 소요를 넣으세요.',
            'main_material.child_item_idx.required_with' => '주 자재를 고르세요.',
        ], ItemRules::ATTRIBUTES + self::EXTRA_ATTRIBUTES + RoutingService::lineAttributes('routing_lines'));

        // 빈 숫자 → 0, 소재 항목 정리 ( 엑셀 일괄 등록과 같은 규칙 )
        $validated = ItemRules::normalize($validated);

        // 주 자재( BOM 자동 생성 )는 제품만. 자재는 받지도 지우지도 않는다
        $isProduct    = ($validated['item_type'] ?? null) === 'PRODUCT';
        $mainMaterial = $isProduct ? ($validated['main_material'] ?? null) : null;
        $policyValues = $validated['policies'] ?? null;
        $leadTime     = $validated['lead_time'] ?? null;
        // 라우팅 : 틀( ① ) + 공정 줄 → 저장 뒤 품목 라우팅( ② ) ( item.routing_idx 는 서비스가 맞춘다 )
        $templateIdx  = isset($validated['routing_idx']) ? (int) $validated['routing_idx'] : null;
        $routingLines = $isProduct && isset($validated['routing_lines']) ? array_values($validated['routing_lines']) : null;
        $partners     = isset($validated['partners']) ? array_values($validated['partners']) : null;
        $isSet        = ($validated['item_type'] ?? null) === Item::TYPE_SET;
        $setItems     = $isSet ? array_values(array_map('intval', $validated['set_items'] ?? [])) : null;
        unset($validated['main_material'], $validated['policies'], $validated['lead_time'], $validated['routing_idx'], $validated['routing_lines'], $validated['partners'], $validated['set_items']);
        // 세트 : 공정 · 단가 · 거래처 · 추가정보 없음 — 받지 않는다 ( 판매는 늘 켬 · 조달 = 생산 · 시리얼 끔 )
        if ($isSet) {
            $policyValues = null; $leadTime = null; $partners = null; $routingLines = null; $templateIdx = null;
            $validated['is_sale'] = 'Y'; $validated['procure_type'] = 'NONE'; $validated['serial_use'] = 'N';
            $this->assertSetItems($item, $setItems);
        }

        $policy = app(PolicyService::class);

        // 시리얼 기능 스위치 · 라우팅 사용 여부 ( 엑셀 일괄 등록과 같은 규칙 )
        ItemRules::assertBusiness($item, $validated);

        // E_LEAD_EMPTY : 품목별 리드타임인데 5구간이 모두 비어 있음
        if (($leadTime['mode'] ?? null) === 'ITEM'
            && collect(array_keys(LeadTime::STAGES))->every(fn ($c) => ($leadTime[$c] ?? null) === null)) {
            throw ValidationException::withMessages(['lead_time' => ['품목별 리드타임은 구간을 하나 이상 입력하세요. 모두 비우려면 기본값을 고르세요.']]);
        }

        if ($mainMaterial) {
            $this->assertMainMaterial($item, $mainMaterial['child_item_idx']);
        }
        if ($partners !== null) {
            $partners = $this->assertPartners($item, $partners);
        }

        // 공정 줄 업무 규칙 ( 검사 · 선행 승인 ) — 공정 없음은 허용( 라우팅 없는 제품 )
        $warnings = $routingLines !== null
            ? $this->routings->assertLines($routingLines, $item->exists ? $this->routings->itemRouting($item->item_idx) : null, 'routing_lines', true)
            : [];

        try {
            DB::transaction(function () use ($item, $validated, $isProduct, $mainMaterial, $policyValues, $leadTime, $policy, $templateIdx, $routingLines, $partners, $setItems, &$warnings) {
                $item->fill($validated)->save();
                $this->specs->ensure($item->spec);   // 없는 규격은 규격 코드에 더한다
                $this->specs->ensureMaterial($item->material);   // 없는 재질은 재질 코드에 더한다 ( 11-27 )
                // 품목 라우팅( ② ) — 제품이 아니면 미사용으로 · 1개 생산 표준시간도 여기서
                $warnings = array_merge($warnings, $this->routings->syncItemRouting($item, $templateIdx, $routingLines));
                if ($isProduct) {
                    $warnings = array_merge($warnings, $this->syncMainMaterial($item, $mainMaterial));
                }

                if ($policyValues !== null) {
                    // 대분류에 맞지 않는 정책의 덮어쓰기는 해제 ( 대분류를 바꾼 경우 )
                    $own    = self::POLICY_KEYS_BY_TYPE[$item->item_type] ?? [];
                    $values = collect($this->allPolicyKeys())
                        ->mapWithKeys(fn ($k) => [$k => in_array($k, $own, true) ? ($policyValues[$k] ?? null) : null])
                        ->all();
                    $policy->applyEntity($this->allPolicyKeys(), $values, 'ITEM', $item->item_idx);
                }

                if ($leadTime !== null) {
                    $this->syncLeadTime($item, $leadTime);
                }
                if ($partners !== null) {
                    $this->syncPartners($item, $partners);
                }
                if ($setItems !== null) {
                    $this->syncSetItems($item, $setItems);
                }
            });

            return response()->json([
                'message'  => 'Success',
                'warnings' => $warnings,
                'item'     => $item->fresh(),
            ], 200);
        } catch (ValidationException $e) {
            $policy->flush();   // 롤백된 값이 이 요청의 메모에 남지 않도록
            throw $e;
        } catch (\Throwable $e) {
            $policy->flush();
            Log::error('품목 저장 실패 : ' . $e->getMessage());

            return response()->json(['message' => 'Failed'], 500);
        }
    }

    // ---- 엑셀 일괄 등록 ( 양식 item.import ) — 검증은 저장하지 않고, 반영은 다시 검증 후 전부 성공일 때만 ----
    public function importValidate(Request $request, ExcelImportService $imports) {
        return response()->json($imports->run('item', $this->importRequest($request), false));
    }

    public function importCommit(Request $request, ExcelImportService $imports) {
        $result = $imports->run('item', $this->importRequest($request), true);
        return response()->json($result, $result['committed'] ? 200 : 422);
    }

    private function importRequest(Request $request): array {
        return $request->validate([
            'layout'          => 'required|string|max:100',
            'version'         => 'required|integer',
            'mode'            => 'required|in:create,upsert',
            'rows'            => 'required|array',
            'rows.*.row'      => 'required|integer',
            'rows.*.values'   => 'present|array',
        ]);
    }

    /**
     * 자재 찾기 · 새로 등록 ( 자재 고르기 MaterialPicker 의 [새 자재 등록] ) — docs/품목-규격구분-설계.md §2-4
     *   품번 + 규격( specKey )이 같은 자재가 있으면 그것을 돌려준다( found ) / 없으면 소분류 · 단위만 받아 새 자재로
     *   검증은 품목 저장과 같은 ItemRules ( 같은 품번의 제품이 있으면 막힘 )
     */
    public function quickMaterial(Request $request) {
        // 품번을 비우면 자동( MT + 일련번호 · 품목 등록과 같게 · 12-17 )
        if (trim((string) $request->input('item_code')) === '') {
            $request->merge(['item_code' => \MesCore\Config\Services\CodeGenerator::item('MATERIAL', $request->input('item_kind'))]);
        }
        $v = $request->validate([
            'item_code' => 'required|string|max:40',
            'item_name' => 'required|string|max:100',
            'spec'      => 'nullable|string|max:100',
            'reactivate' => 'nullable|boolean',
        ], [], ItemRules::ATTRIBUTES);

        // 같은 품번 · 규격이 있으면 그것 ( 미사용이어도 — 품번 + 규격은 하나뿐 )
        //   미사용이면 화면이 "다시 사용으로 바꿔 쓸까요?" 를 묻고 reactivate 로 다시 부른다 → 사용으로 바꿔 돌려준다
        $found = Item::where('item_type', 'MATERIAL')->where('item_code', $v['item_code'])->where('spec_key', Item::specKey($v['spec'] ?? null))->first();
        if ($found) {
            if ($found->is_use !== 'Y' && !empty($v['reactivate'])) {
                $found->update(['is_use' => 'Y']);
                $this->specs->ensure($found->spec);
            }
            return response()->json(['found' => true, 'item' => $found->fresh()->pickerRow()]);
        }

        $item = new Item();
        // 받는 것 = 품번 · 품명 · 규격 · 재질( 12-17 · 수주 [자재] 창의 새 규격 ) · 소분류 · 조달 구분( 12-02 · 창 기본 = 생산 ) · 단위 — 나머지는 품목 등록 기본값 ( 조달 구분을 안 보내면 자재 기본 = 구매 )
        $input = array_merge(['serial_use' => 'N', 'is_use' => 'Y'], $request->only(['item_code', 'item_name', 'spec', 'material', 'item_kind', 'procure_type', 'spec_unit']), ['item_type' => 'MATERIAL']);
        $data  = ItemRules::normalize(Validator::make($input, ItemRules::rules($item, 'MATERIAL', $v['spec'] ?? null),
            ItemRules::MESSAGES, ItemRules::ATTRIBUTES)->validate());
        ItemRules::assertBusiness($item, $data);
        unset($data['routing_idx']);

        DB::transaction(function () use ($item, $data) {
            $item->fill($data)->save();
            $this->specs->ensure($item->spec);
            $this->specs->ensureMaterial($item->material);
            $this->routings->syncItemRouting($item, null, []);   // 자재 — 라우팅 없음 ( 표준시간 0 )
        });

        return response()->json(['found' => false, 'item' => $item->fresh()->pickerRow()]);
    }

    // 자재의 재질만 고치기 ( 수주 [자재] 창 · 12-17 ) — 재질은 품목에 하나라 그 자재를 쓰는 모든 곳에 바뀐다 · 품목관리 쓰기 권한
    public function quickItemMaterial(Request $request) {
        $v = $request->validate([
            'items'            => 'required|array|min:1|max:200',
            'items.*.item_idx' => 'required|integer',
            'items.*.material' => 'nullable|string|max:100',
        ], [], ['items.*.material' => '재질']);

        $rows = DB::transaction(fn () => collect($v['items'])->map(function ($r) {
            $item = Item::where('item_type', 'MATERIAL')->findOrFail($r['item_idx']);
            $item->update(['material' => trim((string) ($r['material'] ?? '')) ?: null]);
            $this->specs->ensureMaterial($item->material);   // 없는 재질은 재질 코드에 더한다
            return $item->pickerRow();
        }));

        return response()->json(['items' => $rows->values()]);
    }

    // 규격 고르기의 [+ 새 규격 추가] — 규격 코드에 더하고( 같은 규격이 있으면 그것 ) 돌려준다 · 품목관리 쓰기 권한
    //   group = MATERIAL 이면 재질 코드 ( 재질 고르기의 [+ 새 재질 추가] · 11-27 )
    public function quickSpec(Request $request) {
        $v = $request->validate(['spec' => 'required|string|max:100', 'group' => 'nullable|in:' . implode(',', SpecCodeService::GROUPS)], [], ['spec' => '규격']);
        $code = $this->specs->ensure($v['spec'], $v['group'] ?? SpecCodeService::GROUP);
        return response()->json(['code' => ['key' => $code->system_code_key, 'name' => $code->system_code_name, 'is_use' => $code->is_use]]);
    }

    // 공정 탭 : 고른 틀( ① )의 공정을 "복사할 새 줄"로 ( 틀을 바꾸면 화면이 공정을 갈아 끼운다 )
    public function routingTemplate(int $routingIdx) {
        $template = Routing::templates()->find($routingIdx);
        if (!$template) {
            return response()->json(['message' => 'NotFound'], 404);
        }
        return response()->json(['lines' => $this->routings->copyRows($template)]);
    }

    // 품목 모달용 : 라우팅 틀 선택지 · 공정 선택지 · 품목 라우팅( ② ) · 자재 선택지 · 주 자재( BOM ) 현황
    //   BOM 줄이 2개 이상이면 주 자재 칸은 읽기 전용 → BOM관리에서 다룬다
    // 세트 구성 검사 ( 11-27 ) — 구성품 = 사용 중 제품 · 판매 여부가 켜진 자재 ( 세트 · 자기 자신 X ) · 하나 이상
    //   이미 들어 있던 구성품은 그 뒤 판매 · 사용이 꺼졌어도 그대로 둔다
    private function assertSetItems(Item $item, array $ids): void {
        if (!$ids) {
            throw ValidationException::withMessages(['set_items' => ['세트에 넣을 품목을 하나 이상 고르세요.']]);
        }
        $kept = $item->exists ? DB::table('item_set_line')->where('set_item_idx', $item->item_idx)->pluck('child_item_idx')->map(fn ($v) => (int) $v)->all() : [];
        $rows = Item::whereIn('item_idx', $ids)->get(['item_idx', 'item_code', 'item_type', 'is_sale', 'is_use'])->keyBy('item_idx');
        foreach ($ids as $id) {
            $r = $rows->get($id);
            if ($item->exists && $id === (int) $item->item_idx) {
                throw ValidationException::withMessages(['set_items' => ['세트에 자기 자신을 넣을 수 없습니다.']]);
            }
            if (!$r || $r->item_type === Item::TYPE_SET) {
                throw ValidationException::withMessages(['set_items' => ['세트에는 제품 · 판매 자재만 넣을 수 있습니다. ( 세트 안에 세트 X )']]);
            }
            if (in_array($id, $kept, true)) continue;
            if ($r->is_use !== 'Y' || ($r->item_type === 'MATERIAL' && $r->is_sale !== 'Y')) {
                throw ValidationException::withMessages(['set_items' => ["{$r->item_code} : 사용 중인 제품 · 판매 여부가 켜진 자재만 넣을 수 있습니다."]]);
            }
        }
    }

    private function syncSetItems(Item $item, array $ids): void {
        DB::table('item_set_line')->where('set_item_idx', $item->item_idx)->delete();
        $now = now();
        DB::table('item_set_line')->insert(array_map(fn ($id, $i) => [
            'set_item_idx' => $item->item_idx, 'child_item_idx' => $id, 'seq' => $i + 1, 'create_account_idx' => Auth::id() ?? 0, 'create_datetime' => $now,
        ], $ids, array_keys($ids)));
    }

    // 세트 구성품 ( 수주에서 세트를 고르면 — 11-27 ) : 순서대로 · 사용 중인 것만 · 수주 고르기와 같은 칸 + 판매단가
    public function setItems(int $itemIdx) {
        return response()->json(['rows' => $this->setRows($itemIdx, true)]);
    }

    // 세트 구성 줄 ( 순서대로 ) — $useOnly : 사용 중인 것만 ( 수주 펼치기 )
    private function setRows(int $setIdx, bool $useOnly = false) {
        $ids  = DB::table('item_set_line')->where('set_item_idx', $setIdx)->orderBy('seq')->pluck('child_item_idx')->map(fn ($v) => (int) $v)->all();
        $rows = Item::forPicker(['std_sale_price'])->whereIn('item_idx', $ids ?: [0])->when($useOnly, fn ($q) => $q->where('is_use', 'Y'))->get()->keyBy('item_idx');
        return collect($ids)->map(fn ($id) => $rows->get($id))->filter()->values();
    }

    public function formData(Request $request) {
        $validated = $request->validate([
            'item_idx' => 'nullable|integer|exists:item,item_idx',
        ]);

        // 라우팅 틀( ① )만
        $routings = Routing::templates()->select('routing_idx', 'routing_code', 'routing_name', 'is_default')
            ->where('is_use', 'Y')
            ->orderByRaw("is_default = 'Y' DESC")   // enum( 'Y','N' ) 은 orderByDesc 가 N 을 앞에 둔다
            ->orderBy('routing_code')
            ->get();

        // 주 자재 선택지는 보내지 않는다 — 화면의 ItemPicker 가 공용 검색에서 자재만 30개씩 ( 저장 검사는 assertMainMaterial )

        $bomLineCount = 0;
        $mainMaterial = null;

        if (!empty($validated['item_idx'])) {
            $bom = $this->activeBom((int) $validated['item_idx']);
            if ($bom) {
                $lines        = $bom->lines()->with('childItem')->get();
                $bomLineCount = $lines->count();
                if ($bomLineCount === 1) {
                    $line = $lines->first();
                    $mainMaterial = [
                        'substitute_count' => $line->substitutes()->count(),
                        'bom_line_idx'    => $line->bom_line_idx,
                        'child_item_idx'  => $line->child_item_idx,
                        'child_item_name' => $line->childItem?->item_name,
                        'child_item_code' => $line->childItem?->item_code,
                        'child_item_spec' => $line->childItem?->spec,
                        'child_item_unit' => $line->childItem?->spec_unit,
                        'qty'             => $line->qty,
                        'yield_qty'       => $line->yield_qty,
                        'calc_code'       => $line->calc_code,
                        'ext_n01'         => $line->ext_n01,
                    ];
                }
            }
        }

        $itemIdx = $validated['item_idx'] ?? null;
        $policy  = app(PolicyService::class);
        $own     = $itemIdx ? $this->routings->itemRouting((int) $itemIdx) : null;
        $base    = $own?->base_routing_idx ? Routing::find($own->base_routing_idx) : null;

        // 공정 선택지 ( 라우팅 관리 권한 없이도 — 품목 화면 권한으로 )
        $processes = $this->routings->processOptions();
        // 리드타임 행 → [ 5구간 일수 …, is_use ] ( 행이 없으면 null )
        $days = function (?LeadTime $l): ?array {
            if (!$l) {
                return null;
            }
            $row = [];
            foreach (array_keys(LeadTime::STAGES) as $column) {
                $row[$column] = $l->getAttribute($column);
            }
            $row['is_use'] = $l->is_use;
            return $row;
        };

        // 거래처 탭 ( 11-25 ) : 이 품목의 거래처 줄 + 고를 수 있는 구매처
        $itemPartners = $itemIdx
            ? ItemPartner::with('partner:partner_idx,partner_code,partner_name,is_supplier,is_use')
                ->where('item_idx', $itemIdx)->orderBy('sort_order')->orderBy('item_partner_idx')->get()
                ->map(fn (ItemPartner $p) => [
                    'item_partner_idx' => $p->item_partner_idx,
                    'partner_idx'      => $p->partner_idx,
                    'partner_code'     => $p->partner?->partner_code,
                    'partner_name'     => $p->partner?->partner_name,
                    'is_main'          => $p->is_main,
                    'contact_name'     => $p->contact_name,
                    'contact_phone'    => $p->contact_phone,
                    'unit_price'       => $p->unit_price,
                    'remark'           => $p->remark,
                ])->values()
            : [];
        $suppliers = Partner::where('is_supplier', 'Y')->where('is_use', 'Y')->orderBy('partner_name')->forPicker()->get();

        return response()->json([
            'item_partners'       => $itemPartners,
            'supplier_partners'   => $suppliers,
            'routings'            => $routings,
            'default_routing_idx' => $routings->firstWhere('is_default', 'Y')?->routing_idx,
            'processes'           => $processes,
            // 품목 라우팅( ② ) : 틀 · 공정 줄 ( 없으면 null — 등록 화면은 기본 틀을 불러온다 )
            'item_routing'        => $own ? [
                'routing_idx'      => $own->routing_idx,
                'base_routing_idx' => $own->base_routing_idx,
                'base_name'        => $base?->routing_name,
                'base_is_use'      => $base?->is_use,
                'lines'            => $this->routings->linesPayload($own),
            ] : null,
            'bom_line_count'      => $bomLineCount,
            'main_material'       => $mainMaterial,
            // 탭 4 : 정책 덮어쓰기 칸 ( 대분류별 표시는 policy_keys_by_type 으로 화면이 거른다 )
            'policies'            => $policy->entityFields($this->allPolicyKeys(), 'ITEM', $itemIdx),
            'policy_keys_by_type' => self::POLICY_KEYS_BY_TYPE,
            // 탭 4 : 리드타임 ( 기본값 행 · 이 품목 행 )
            'lead_time'           => [
                'default' => $days(LeadTime::whereNull('item_idx')->first()),
                'item'    => $itemIdx ? $days(LeadTime::where('item_idx', $itemIdx)->first()) : null,
            ],
            'serial_enabled'      => $policy->isEnabled('feature.serial'),
            // 세트 ( 11-27 ) : 이 세트의 구성품 / 이 품목이 들어 있는 세트
            'set_items'           => $itemIdx ? $this->setRows((int) $itemIdx) : [],
            'included_sets'       => $itemIdx ? DB::table('item_set_line as sl')->join('item as s', 's.item_idx', '=', 'sl.set_item_idx')
                ->where('sl.child_item_idx', $itemIdx)->orderBy('s.item_code')->get(['s.item_idx', 's.item_code', 's.item_name', 's.is_use']) : [],
        ]);
    }

    // ---- 내부 ----

    private function allPolicyKeys(): array {
        return array_values(array_unique(array_merge(...array_values(self::POLICY_KEYS_BY_TYPE))));
    }

    // 리드타임 품목 행 동기화 ( BAS-09 와 같은 행 )
    //   ITEM    → 행을 만들거나 고쳐서 사용으로
    //   DEFAULT → 행이 있으면 미사용으로 내림 ( 지우지 않는다 — 다시 품목별로 바꾸면 되살린다 )
    /**
     * 거래처 탭 검사 ( 11-25 ) — 같은 거래처 두 번 X · 구매처만( 이미 저장된 줄은 그 뒤 구분이 바뀌어도 그대로 둔다 ) · 주 거래처는 하나
     * 줄이 있는데 주 거래처가 없으면 첫 줄을 주 거래처로 — 정리된 줄을 돌려준다
     */
    private function assertPartners(Item $item, array $rows): array {
        $errors = [];
        $saved  = $item->exists
            ? ItemPartner::where('item_idx', $item->item_idx)->pluck('partner_idx', 'item_partner_idx')->all()
            : [];
        $suppliers = Partner::whereIn('partner_idx', array_column($rows, 'partner_idx'))->pluck('is_supplier', 'partner_idx')->all();

        $seen = [];
        foreach ($rows as $i => $r) {
            $pid = (int) $r['partner_idx'];
            if (isset($seen[$pid])) {
                $errors["partners.{$i}.partner_idx"] = ['같은 거래처가 이미 있습니다.'];
            }
            $seen[$pid] = true;
            $unchanged = !empty($r['item_partner_idx']) && (int) ($saved[$r['item_partner_idx']] ?? 0) === $pid;
            if (!$unchanged && ($suppliers[$pid] ?? 'N') !== 'Y') {
                $errors["partners.{$i}.partner_idx"] = ['구매처만 고를 수 있습니다.'];
            }
        }
        if (collect($rows)->where('is_main', 'Y')->count() > 1) {
            $errors['partners'] = ['주 거래처는 하나만 고르세요.'];
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        if ($rows && !collect($rows)->contains('is_main', 'Y')) {
            $rows[0]['is_main'] = 'Y';
        }
        return $rows;
    }

    // 거래처 줄 맞추기 — 보낸 줄만 남긴다 ( 없는 줄은 지움 · idx 가 있으면 고침 · 없으면 새로 )
    private function syncPartners(Item $item, array $rows): void {
        $keep = [];
        foreach ($rows as $i => $r) {
            $row = (!empty($r['item_partner_idx'])
                ? ItemPartner::where('item_idx', $item->item_idx)->find($r['item_partner_idx'])
                : null) ?? new ItemPartner(['item_idx' => $item->item_idx]);
            $row->fill([
                'partner_idx'   => (int) $r['partner_idx'],
                'is_main'       => $r['is_main'],
                'contact_name'  => $r['contact_name'] ?? null,
                'contact_phone' => $r['contact_phone'] ?? null,
                'unit_price'    => ($r['unit_price'] ?? '') === '' ? null : $r['unit_price'],
                'remark'        => $r['remark'] ?? null,
                'sort_order'    => $i,
            ]);
            $row->item_idx = $item->item_idx;
            $keep[] = $row;
        }
        // 지울 줄 먼저 ( 같은 거래처를 지웠다 다시 넣는 경우 unique 에 걸리지 않게 )
        ItemPartner::where('item_idx', $item->item_idx)
            ->whereNotIn('item_partner_idx', collect($keep)->pluck('item_partner_idx')->filter()->all())
            ->delete();
        foreach ($keep as $row) {
            $row->save();
        }
    }

    private function syncLeadTime(Item $item, array $leadTime): void {
        $row = LeadTime::where('item_idx', $item->item_idx)->first();

        if ($leadTime['mode'] === 'DEFAULT') {
            if ($row && $row->is_use === 'Y') {
                $row->is_use = 'N';
                $row->save();
            }
            return;
        }

        $row ??= new LeadTime(['item_idx' => $item->item_idx]);
        foreach (array_keys(LeadTime::STAGES) as $c) {
            $row->{$c} = $leadTime[$c] ?? null;
        }
        $row->is_use = 'Y';
        $row->save();
    }

    private function activeBom(int $itemIdx): ?Bom {
        // is_active 는 enum( 'Y','N' ) — orderByDesc 는 선언 순서로 정렬돼 N 이 먼저 온다 → 활성을 직접 앞으로
        return Bom::itemBoms()->where('item_idx', $itemIdx)
            ->orderByRaw("is_active = 'Y' DESC")
            ->orderByDesc('bom_idx')
            ->first();
    }

    // 주 자재 검증 : 자기 자신 · 순환
    private function assertMainMaterial(Item $item, int $childItemIdx): void {
        if ($item->exists && (int) $childItemIdx === (int) $item->item_idx) {
            throw ValidationException::withMessages(['main_material.child_item_idx' => ['자기 자신을 자재로 넣을 수 없습니다.']]);
        }

        // 주 자재는 자재만 ( 이미 BOM 에 들어 있던 값은 그대로 저장 허용 — 제품 하위는 BOM관리에서 )
        $current = $item->exists ? $this->activeBom($item->item_idx)?->lines()->value('child_item_idx') : null;
        if ((int) $childItemIdx !== (int) $current && Item::whereKey($childItemIdx)->value('item_type') !== 'MATERIAL') {
            throw ValidationException::withMessages(['main_material.child_item_idx' => ['주 자재는 자재만 고를 수 있습니다. ( 제품을 하위로 넣으려면 BOM관리에서 )']]);
        }

        if (!$item->exists) {
            return;   // 신규 품목은 아직 아무도 참조하지 않으므로 순환이 생길 수 없다
        }

        // 자재의 BOM( 대체 자재 포함 )을 따라 내려가 이 품목이 나오면 순환
        if ($this->boms->reaches($this->boms->edges(), $childItemIdx, (int) $item->item_idx)) {
            throw ValidationException::withMessages(['main_material.child_item_idx' => ['순환 참조입니다. 이 자재의 BOM 이 이 품목을 포함합니다.']]);
        }
    }

    // 주 자재 ↔ BOM 동기화 ( 진실은 bom · bom_line 하나. 품목에 자재 컬럼을 두지 않는다 )
    //   BOM 없음  + 주 자재 있음 → BOM V1 생성( 활성 ) + 줄 하나
    //   BOM 1줄   + 주 자재 있음 → 그 줄 수정 ( 다른 자재 + SUBSTITUTE 면 그 줄의 대체 자재로 추가 — 주 자재는 그대로 )
    //   BOM 1줄   + 주 자재 비움 → 그 줄 삭제 ( BOM 버전은 남긴다 )
    //   BOM 2줄 이상            → 건드리지 않는다 ( BOM관리에서 다룬다 )
    private function syncMainMaterial(Item $item, ?array $mainMaterial): array {
        $bom       = $this->activeBom($item->item_idx);
        $lineCount = $bom ? $bom->lines()->count() : 0;

        if ($lineCount >= 2) {
            return $mainMaterial ? ['BOM 자재가 2건 이상이라 주 자재 입력은 반영하지 않았습니다. BOM관리에서 수정하세요.'] : [];
        }

        if (!$mainMaterial) {
            if ($bom && $lineCount === 1) {
                $bom->lines()->delete();
                return ['주 자재를 비워 BOM 자재가 삭제되었습니다.'];
            }
            return [];
        }

        if (!$bom) {
            $bom = Bom::create([
                'item_idx'     => $item->item_idx,
                'version'      => 'V1',
                'is_active'    => 'Y',
                'activated_at' => now(),
                'remark'       => '품목 등록 시 자동 생성',
            ]);
        }

        $line = $bom->lines()->first() ?? new BomLine(['bom_idx' => $bom->bom_idx]);

        if ($line->exists && ($mainMaterial['mode'] ?? 'REPLACE') === 'SUBSTITUTE'
            && (int) $line->child_item_idx !== (int) $mainMaterial['child_item_idx']) {
            $sub = BomLineSubstitute::firstOrNew(['bom_line_idx' => $line->bom_line_idx, 'child_item_idx' => $mainMaterial['child_item_idx']]);
            $sub->fill([
                'seq'       => $sub->exists ? $sub->seq : (int) $line->substitutes()->max('seq') + 1,
                ...\MesCore\Config\Services\BomService::qtyColumns($mainMaterial),
                'calc_code' => $mainMaterial['calc_code'] ?? null,
                'ext_n01'   => isset($mainMaterial['ext_n01']) ? (string) $mainMaterial['ext_n01'] : null,
            ])->save();
            if ($bom->isApproved()) {
                $bom->clearApproval();
                $bom->save();
            }
            return ['대체 자재로 추가했습니다. ( 주 자재는 그대로 · BOM관리에서 확인 )'];
        }

        $line->fill([
            'seq'            => 1,
            'child_item_idx' => $mainMaterial['child_item_idx'],
            ...\MesCore\Config\Services\BomService::qtyColumns($mainMaterial),
            'calc_code'      => $mainMaterial['calc_code'] ?? null,
            'ext_n01'        => $mainMaterial['ext_n01'] ?? null,
        ])->save();

        // 교체한 자재가 그 줄의 대체 자재였으면 대체에서 뺀다 ( 주 자재 = 대체 자재가 되지 않게 )
        BomLineSubstitute::where('bom_line_idx', $line->bom_line_idx)->where('child_item_idx', $line->child_item_idx)->delete();

        return $bom->wasRecentlyCreated ? ['BOM ' . $bom->version . ' 이 자동으로 만들어졌습니다.'] : [];
    }
}
