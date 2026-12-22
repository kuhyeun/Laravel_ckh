<?php

namespace MesCore\Approval\Services;

/**
 * 결재를 받는 업무 문서 ( 출하 … ) — ApprovalService::DOC_TYPES 의 target
 *   결재 본체는 업무 내용을 모른다. 상신할 때 이 문서의 요약을 받고, 결과가 나면 이 문서에 알려 준다
 */
interface ApprovalTarget {

    /**
     * 상신할 때의 요약 ( 결재함에 그대로 남는다 — 뒤에 원본이 바뀌어도 )
     * @return array{doc_no:string, title:string, amount:?float, fields:array<int, array{0:string, 1:string}>, lines:array<int, array<string, string>>, line_cols:array<string, string>}
     */
    public function meta(int $refIdx): array;

    /**
     * 결과를 원본에 — APPROVED · REJECTED · CANCELED( 회수 ) · 결재 본체 트랜잭션 안에서
     *   원본이 이미 다른 상태( 취소 · 다른 결재 문서 )면 아무것도 하지 않는다
     */
    public function onResult(int $refIdx, object $doc): void;

    /**
     * 원본의 지금 상태 ( 결재함의 「원본 상태」 표시 · 12-22 ) — 없는 원본은 빼고 돌려준다( = 삭제됨 )
     * @param int[] $refIdxs
     * @return array<int, array{status:string, approval_status:string, approval_doc_idx:?int}>
     */
    public function currentStates(array $refIdxs): array;
}
