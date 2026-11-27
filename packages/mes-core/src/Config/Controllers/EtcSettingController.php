<?php

namespace MesCore\Config\Controllers;

use Illuminate\Support\Facades\Route;
use MesCore\Basic\Services\PolicyService;
use MesCore\Http\Controller;

/**
 * 기타 설정 ( Config/EtcSetting · 11-27 ) — LOT 규칙 · 라벨 양식 · 문서 양식을 탭 하나로
 *   권한은 이 메뉴 하나 ( 세 화면의 API 도 Config/EtcSetting 권한으로 — routes/config.php · routes/label.php )
 *   tabs : 보일 탭 — LOT 규칙 = feature.lot · 라벨 양식 = feature.barcode + Label 모듈 · 문서 양식 = 늘
 */
class EtcSettingController extends Controller {

    public function __construct(private PolicyService $policy) {}

    public function tabs() {
        $tabs = [
            ['key' => 'lot',   'label' => 'LOT 규칙', 'on' => $this->policy->isEnabled('feature.lot')],
            ['key' => 'label', 'label' => '라벨 양식', 'on' => $this->policy->isEnabled('feature.barcode') && Route::has('label.template.list')],
            ['key' => 'doc',   'label' => '문서 양식', 'on' => true],
        ];
        return response()->json(['tabs' => array_values(array_filter($tabs, fn ($t) => $t['on']))]);
    }
}
