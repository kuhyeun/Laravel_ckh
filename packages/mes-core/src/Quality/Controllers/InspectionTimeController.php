<?php

namespace MesCore\Quality\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use MesCore\Auth\Models\User;
use MesCore\Http\Controller;
use MesCore\Menu\Services\MenuPermissionService;
use MesCore\Quality\Models\Inspection;
use MesCore\Quality\Services\InspectionTime;

// 검사 시작 · 종료일시 수정 ( 12-17 ) — 저장한 검사 한 건 · 권한은 그 검사를 판정하는 화면의 쓰기 ( 검사일시 수정과 같다 )
class InspectionTimeController extends Controller {

    private const SCREENS = [
        'INCOMING' => ['Quality/IncomingInspection', 'Purchase/ReceiptManage'],
        'SHIPPING' => ['Quality/ShippingInspection'],
        'SUBCON'   => ['Outsourcing/SubconInspection'],
    ];
    private const PROCESS_SCREENS = ['Quality/ProcessInspection', 'Production/OpResult'];   // 회차 · 초중종

    public function editDate(Request $request, int $inspectionIdx, MenuPermissionService $perms) {
        $type = Inspection::whereKey($inspectionIdx)->value('insp_type') ?? abort(404, '검사 기록을 찾을 수 없습니다.');
        $user = Auth::user();
        if (!$user instanceof User || !$perms->canPage($user, self::SCREENS[$type] ?? self::PROCESS_SCREENS, 'can_write')) {
            abort(403, 'Permission Denied.');
        }
        DB::transaction(fn () => InspectionTime::edit(
            Inspection::whereKey($inspectionIdx)->lockForUpdate()->first(), $request->input('started_at'), $request->input('ended_at'),
        ));
        return response()->json(['message' => '검사 시간을 고쳤습니다.']);
    }
}
