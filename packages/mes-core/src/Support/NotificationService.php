<?php

namespace MesCore\Support;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use MesCore\Auth\Models\User;
use MesCore\Menu\Services\MenuPermissionService;

/**
 * 알림 보내기 ( 표 notification · 11-13 ) — 받는 사람마다 한 줄
 *   send()          : 받는 사람 목록에게 ( 일으킨 본인은 뺀다 )
 *   usersWithPage() : 그 화면의 권한이 있는 사용 중 사용자
 *   결재 알림 ( 12-21 · 전자결재 ) : ApprovalService 가 보낸다 — 요청 · 참조 → 결재선의 그 단계 사람( 결재함으로 ) · 승인 · 반려 → 올린 사람( 원본 화면으로 )
 *   알림을 못 보내도 업무는 그대로 ( 경고 로그만 ) · 읽은 지 90일 지난 알림은 가끔 지운다
 *   받기 설정 ( notification_pref · 11-23 ) : 그 종류를 끈 사람( is_on = N )은 뺀다 — 행이 없으면 받음 · 알림관리 화면에서 정한다
 */
class NotificationService {

    // 종류 = 업무 + 사건 ( 11-23 — 결재가 출하 말고도 생기면 따로 받기 설정하도록 업무를 키에 넣는다 · 이름은 받는 사람 입장 )
    //   끝말 _REQUEST · _APPROVED · _REJECTED 는 화면 색( 종 · 내 알림 )이 따른다
    public const KINDS = [
        // 업무 알림 ( 11-27 · BizNotifier ) — 그 화면 읽기 권한자에게
        'SO_CREATED'             => '수주 등록',
        'SO_CANCELED'            => '수주 취소',
        'PO_CREATED'             => '자재 발주 등록',
        'PO_CANCELED'            => '자재 발주 취소',
        'WO_CREATED'             => '작업지시 등록',
        'WO_UPDATED'             => '작업지시 수정',
        'WO_CANCELED'            => '작업지시 취소',
        'RECEIPT_CREATED'        => '자재 입고',
        'SUBCON_RECEIVED'        => '외주 입고',
        'PROD_DONE'              => '생산완료',
        'SHIP_CREATED'           => '출하 등록',
        'SO_APPROVAL_REQUEST'    => '수주 결재 요청 받음',     // 12-21 · 전자결재 2b
        'SO_APPROVAL_APPROVED'   => '내 수주 결재 승인됨',
        'SO_APPROVAL_REJECTED'   => '내 수주 결재 반려됨',
        'SO_APPROVAL_REFERENCE'  => '수주 결재 참조 받음',
        'PO_APPROVAL_REQUEST'    => '발주 결재 요청 받음',
        'PO_APPROVAL_APPROVED'   => '내 발주 결재 승인됨',
        'PO_APPROVAL_REJECTED'   => '내 발주 결재 반려됨',
        'PO_APPROVAL_REFERENCE'  => '발주 결재 참조 받음',
        'SHIP_APPROVAL_REQUEST'  => '출하 결재 요청 받음',
        'SHIP_APPROVAL_APPROVED' => '내 출하 결재 승인됨',
        'SHIP_APPROVAL_REJECTED' => '내 출하 결재 반려됨',
        'SHIP_APPROVAL_REFERENCE' => '출하 결재 참조 받음',
        'SHIP_DONE'              => '출하 처리',
        'SHIP_CANCELED'          => '출하 취소',
        'TOOL_REQUEST_CREATED'   => '공구 구매요청 받음',     // 11-30 · 공구 관리
        'TOOL_REQUEST_REJECTED'  => '내 공구 구매요청 반려됨',
    ];

    // 종류 설명 ( 알림관리 받기 설정 화면 ) — when : 언제 · to : 누구에게 · needs : 받으려면 있어야 하는 화면 권한 ( 없으면 켜도 안 온다 )
    public const KIND_INFO = [
        'SO_CREATED'      => ['when' => '수주를 새로 등록했을 때', 'to' => '수주관리를 볼 수 있는 사람', 'needs' => ['Order/SalesOrderManage', 'can_read', '수주관리 읽기 권한']],
        'SO_CANCELED'     => ['when' => '수주를 삭제 · 취소했을 때 ( 아래 단계가 없으면 삭제 · 있으면 취소 )', 'to' => '수주관리를 볼 수 있는 사람', 'needs' => ['Order/SalesOrderManage', 'can_read', '수주관리 읽기 권한']],
        'PO_CREATED'      => ['when' => '자재 발주서를 새로 등록했을 때', 'to' => '발주관리를 볼 수 있는 사람', 'needs' => ['Purchase/PurchaseOrderManage', 'can_read', '발주관리 읽기 권한']],
        'PO_CANCELED'     => ['when' => '자재 발주서를 삭제 · 취소했을 때 ( 입고가 없으면 삭제 · 있으면 취소 )', 'to' => '발주관리를 볼 수 있는 사람', 'needs' => ['Purchase/PurchaseOrderManage', 'can_read', '발주관리 읽기 권한']],
        'WO_CREATED'      => ['when' => '작업지시서를 새로 등록했을 때', 'to' => '작업지시관리를 볼 수 있는 사람', 'needs' => ['Production/WorkOrderManage', 'can_read', '작업지시관리 읽기 권한']],
        'WO_UPDATED'      => ['when' => '작업지시서를 수정했을 때 ( 누가 · 바뀐 항목 — 바뀐 것이 없으면 안 보냄 )', 'to' => '작업지시관리를 볼 수 있는 사람', 'needs' => ['Production/WorkOrderManage', 'can_read', '작업지시관리 읽기 권한']],
        'RECEIPT_CREATED' => ['when' => '자재 입고를 등록했을 때 ( 발주 입고 · 수동 입고 )', 'to' => '입고관리를 볼 수 있는 사람', 'needs' => ['Purchase/ReceiptManage', 'can_read', '입고관리 읽기 권한']],
        'SUBCON_RECEIVED' => ['when' => '외주 입고를 등록했을 때', 'to' => '외주 입고를 볼 수 있는 사람', 'needs' => ['Outsourcing/SubconReceipt', 'can_read', '외주 입고 읽기 권한']],
        'WO_CANCELED'     => ['when' => '작업지시를 취소했을 때 ( 품목 취소 · 지시서 전체 취소 )', 'to' => '작업지시관리를 볼 수 있는 사람', 'needs' => ['Production/WorkOrderManage', 'can_read', '작업지시관리 읽기 권한']],
        'PROD_DONE'       => ['when' => '작업지시 품목의 공정이 모두 끝나 제품이 입고됐을 때', 'to' => '작업지시관리를 볼 수 있는 사람', 'needs' => ['Production/WorkOrderManage', 'can_read', '작업지시관리 읽기 권한']],
        'SHIP_CREATED'    => ['when' => '출하를 등록했을 때 ( 출하대기 )', 'to' => '출하관리를 볼 수 있는 사람', 'needs' => ['Shipment/ShipmentManage', 'can_read', '출하관리 읽기 권한']],
        'SO_APPROVAL_REQUEST'    => ['when' => '수주 결재가 내 단계로 왔을 때 ( 결재 · 합의 )', 'to' => '결재선에서 그 단계 결재자', 'needs' => ['Approval/ApprovalBox', 'can_read', '결재함 읽기 권한']],
        'SO_APPROVAL_APPROVED'   => ['when' => '내가 요청한 수주 결재가 승인됐을 때 ( 수주 확정 )', 'to' => '결재를 요청한 사람', 'needs' => ['Order/SalesOrderManage', 'can_write', '수주관리 쓰기( 결재 요청 ) 권한']],
        'SO_APPROVAL_REJECTED'   => ['when' => '내가 요청한 수주 결재가 반려됐을 때', 'to' => '결재를 요청한 사람', 'needs' => ['Order/SalesOrderManage', 'can_write', '수주관리 쓰기( 결재 요청 ) 권한']],
        'SO_APPROVAL_REFERENCE'  => ['when' => '수주 결재가 참조 단계를 지날 때', 'to' => '결재선에서 참조로 지정된 사람', 'needs' => ['Approval/ApprovalBox', 'can_read', '결재함 읽기 권한']],
        'PO_APPROVAL_REQUEST'    => ['when' => '발주 결재가 내 단계로 왔을 때 ( 결재 · 합의 )', 'to' => '결재선에서 그 단계 결재자', 'needs' => ['Approval/ApprovalBox', 'can_read', '결재함 읽기 권한']],
        'PO_APPROVAL_APPROVED'   => ['when' => '내가 요청한 발주 결재가 승인됐을 때 ( 발주 확정 )', 'to' => '결재를 요청한 사람', 'needs' => ['Purchase/PurchaseOrderManage', 'can_write', '구매관리 쓰기( 결재 요청 ) 권한']],
        'PO_APPROVAL_REJECTED'   => ['when' => '내가 요청한 발주 결재가 반려됐을 때', 'to' => '결재를 요청한 사람', 'needs' => ['Purchase/PurchaseOrderManage', 'can_write', '구매관리 쓰기( 결재 요청 ) 권한']],
        'PO_APPROVAL_REFERENCE'  => ['when' => '발주 결재가 참조 단계를 지날 때', 'to' => '결재선에서 참조로 지정된 사람', 'needs' => ['Approval/ApprovalBox', 'can_read', '결재함 읽기 권한']],
        'SHIP_APPROVAL_REQUEST'  => ['when' => '출하 결재가 내 단계로 왔을 때 ( 결재 · 합의 )', 'to' => '결재선에서 그 단계 결재자', 'needs' => ['Approval/ApprovalBox', 'can_read', '결재함 읽기 권한']],
        'SHIP_APPROVAL_REFERENCE' => ['when' => '출하 결재가 참조 단계를 지날 때', 'to' => '결재선에서 참조로 지정된 사람', 'needs' => ['Approval/ApprovalBox', 'can_read', '결재함 읽기 권한']],
        'SHIP_APPROVAL_APPROVED' => ['when' => '내가 요청한 출하 결재가 승인됐을 때', 'to' => '결재를 요청한 사람', 'needs' => ['Shipment/ShipmentManage', 'can_write', '출하관리 쓰기( 결재 요청 ) 권한']],
        'SHIP_APPROVAL_REJECTED' => ['when' => '내가 요청한 출하 결재가 반려됐을 때', 'to' => '결재를 요청한 사람', 'needs' => ['Shipment/ShipmentManage', 'can_write', '출하관리 쓰기( 결재 요청 ) 권한']],
        'SHIP_DONE'       => ['when' => '출하 처리를 했을 때', 'to' => '출하관리를 볼 수 있는 사람', 'needs' => ['Shipment/ShipmentManage', 'can_read', '출하관리 읽기 권한']],
        'SHIP_CANCELED'   => ['when' => '출하를 취소했을 때 ( 출하대기 취소 · 출하완료 취소 — 재고 되돌림 )', 'to' => '출하관리를 볼 수 있는 사람', 'needs' => ['Shipment/ShipmentManage', 'can_read', '출하관리 읽기 권한']],
        'TOOL_REQUEST_CREATED'  => ['when' => '공구 관리에서 구매요청을 올렸을 때', 'to' => '구매관리에서 발주할 수 있는 사람', 'needs' => ['Purchase/PurchaseOrderManage', 'can_write', '구매관리 쓰기 권한']],
        'TOOL_REQUEST_REJECTED' => ['when' => '내가 올린 공구 구매요청이 반려됐을 때', 'to' => '요청한 사람', 'needs' => ['Equip/ToolManage', 'can_read', '공구 관리 읽기 권한']],
    ];

    private const KEEP_DAYS = 90;

    public function __construct(private MenuPermissionService $perms) {}

    /**
     * @param int[] $to 받는 사람 account_idx
     * @param array{title:string, body?:?string, page?:?string, keyword?:?string, ref_type?:?string, ref_idx?:?int} $msg
     */
    public function send(string $kind, array $to, array $msg): int {
        try {
            $actor = Auth::id();
            $to    = array_values(array_unique(array_filter(array_map('intval', $to), fn ($x) => $x > 0 && $x !== (int) $actor)));
            if (!$to) return 0;
            // 그 종류를 끈 사람은 뺀다 ( 받기 설정 )
            $off = DB::table('notification_pref')->where('kind', $kind)->where('is_on', 'N')->whereIn('account_idx', $to)->pluck('account_idx')->map(fn ($x) => (int) $x)->all();
            $to  = array_values(array_diff($to, $off));
            if (!$to) return 0;
            $now  = now();
            $rows = array_map(fn ($idx) => [
                'account_idx'    => $idx,
                'kind'           => $kind,
                'title'          => mb_substr($msg['title'], 0, 200),
                'body'           => isset($msg['body']) ? mb_substr((string) $msg['body'], 0, 500) : null,
                'page_component' => $msg['page'] ?? null,
                'keyword'        => isset($msg['keyword']) ? mb_substr((string) $msg['keyword'], 0, 100) : null,
                'ref_type'       => $msg['ref_type'] ?? null,
                'ref_idx'        => $msg['ref_idx'] ?? null,
                'actor_idx'      => $actor,
                'created_at'     => $now,
                'read_at'        => null,
            ], $to);
            DB::table('notification')->insert($rows);
            ChangeStamp::touchNotify($to);   // 받는 사람 종이 30초 안에 ( 일하는 중이면 바로 ) 안다 ( 12-22 )
            if (random_int(1, 50) === 1) {
                DB::table('notification')->whereNotNull('read_at')->where('read_at', '<', $now->copy()->subDays(self::KEEP_DAYS))->delete();
            }
            return count($rows);
        } catch (\Throwable $e) {
            Log::warning("알림을 보내지 못함 ( {$kind} ) : " . $e->getMessage());
            return 0;
        }
    }

    /** @return int[] 그 화면에 $action 권한이 있는 사용 중 사용자 ( 시스템 계정 제외 — 알림관리 목록과 같다 · 11-27 ) */
    public function usersWithPage(string $page, string $action): array {
        return User::pickable()->get()
            ->filter(fn (User $u) => $this->perms->canPage($u, $page, $action))
            ->map(fn (User $u) => (int) $u->account_idx)->values()->all();
    }
}
