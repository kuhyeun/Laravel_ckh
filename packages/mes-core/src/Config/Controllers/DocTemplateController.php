<?php

namespace MesCore\Config\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use MesCore\Config\Models\DocTemplate;
use MesCore\Config\Services\SiteConfigService;
use MesCore\Http\Controller;
use MesCore\Support\StampDesign;

// 문서 양식 ( 기준정보관리 > 문서 양식 · Config/DocTemplateManage · 11-18 ) — A4 문서( 발주서 · 출하지시서 )의 배치
//   양식 = 머리 영역( 격자 ) + 품목 표( 열 목록 · 한 장 줄 수 ) + 아래 영역( 격자 ) — 그리기는 화면 DocSheet
//   문서 종류별 기본 양식 하나 : 기본 양식이 있으면 그 문서가 그 양식으로 인쇄된다. 없으면 발주서 = 예전 고정 배치 · 출하지시서 = 처음 배치
//   도장( design.stamps · 11-25 ) : 장 위에 떠 있는 그림( 자사 직인 · 로고 · 올린 그림 ) — 장마다 같은 자리 · 검사는 StampDesign
//     예전 칸 그림( IMAGE · 로고 / 직인 칸 )은 도장으로 바뀌었다 — 그런 칸은 빈 칸으로 저장한다
//   항목 키는 화면 docDesign.js 와 같게 ( 모르는 키는 422 )
class DocTemplateController extends Controller {

    // 머리 · 아래 영역에 넣을 수 있는 항목
    private const FIELDS = [
        'PURCHASE_ORDER' => ['order_no', 'order_date', 'order_name', 'due_date', 'total', 'total_with_kor', 'remark',
            'our_name', 'our_biz_no', 'our_ceo', 'our_address', 'our_tel', 'our_fax',
            'partner_name', 'partner_biz_no', 'partner_ceo', 'partner_address', 'partner_tel', 'partner_contact', 'partner_fax', 'partner_email',
            'writer', 'print_date', 'page_no'],
        'SHIPMENT_ORDER' => ['shipment_no', 'plan_date', 'shipped_at', 'status_label', 'manager_name', 'ship_address', 'total_qty', 'remark',
            'our_name', 'our_biz_no', 'our_ceo', 'our_address', 'our_tel', 'our_fax',
            'partner_name', 'partner_biz_no', 'partner_ceo', 'partner_tel', 'partner_contact', 'partner_fax', 'partner_email',
            'writer', 'print_date', 'page_no'],
        // 검사기준서 ( 11-18 ) — 기준서 이름 · 비고 · 항목 수 ( 품목 · LOT · 검사자 같은 칸은 빈 칸 + 글자로 만들어 손으로 적는다 )
        'INSPECTION_SPEC' => ['spec_name', 'remark', 'item_count',
            'our_name', 'our_biz_no', 'our_ceo', 'our_address', 'our_tel', 'our_fax',
            'writer', 'print_date', 'page_no'],
        // 외주 발주서 ( 11-23 ) — 수신 = 외주처
        'SUBCON_ORDER' => ['order_no', 'order_date', 'due_date', 'manager_name', 'total', 'total_with_kor', 'total_qty', 'remark',
            'our_name', 'our_biz_no', 'our_ceo', 'our_address', 'our_tel', 'our_fax',
            'partner_name', 'partner_biz_no', 'partner_ceo', 'partner_address', 'partner_tel', 'partner_contact', 'partner_fax', 'partner_email',
            'writer', 'print_date', 'page_no'],
        // 검사성적서 ( 11-23 ) — 저장된 검사 기록 + 측정값
        'INSPECTION_REPORT' => ['insp_type_name', 'doc_no', 'item_code', 'item_name', 'item_spec', 'name_spec', 'lot_no', 'partner_name',
            'insp_qty', 'pass_qty', 'fail_qty', 'result_name', 'inspected_at', 'started_at', 'ended_at', 'inspector_name', 'spec_name', 'remark',
            'our_name', 'our_biz_no', 'our_ceo', 'our_address', 'our_tel', 'our_fax',
            'writer', 'print_date', 'page_no'],
        // 공정흐름표 ( 11-26 ) — 작업지시 · 품목
        'WO_FLOW' => ['wo_no', 'sheet_no', 'item_code', 'item_name', 'item_spec', 'name_spec', 'item_material', 'unit', 'qty', 'start_date', 'due_date', 'lot_no', 'order_no', 'remark',
            'our_name', 'our_biz_no', 'our_ceo', 'our_address', 'our_tel', 'our_fax',
            'writer', 'print_date', 'page_no'],
    ];
    // QR · 바코드 칸에 넣을 수 있는 코드 ( 11-26 ) — 칸 종류 CODE
    private const CODE_FIELDS = [
        'WO_FLOW' => ['wo_code'],
    ];
    // QR · 바코드로 그릴 수 있는 표 열 ( 11-26 )
    private const CODE_COLUMNS = ['op_code'];
    // 합계 줄에서 더할 수 있는 열 ( 12-14 · docDesign COLUMNS 의 sum )
    private const SUM_COLUMNS = ['qty', 'amount'];
    // 품목 표의 열
    private const COLUMNS = [
        'PURCHASE_ORDER' => ['no', 'item_code', 'item_name', 'item_spec', 'item_material', 'name_spec', 'unit', 'qty', 'unit_price', 'amount', 'due_date', 'remark', 'blank'],
        'SHIPMENT_ORDER' => ['no', 'item_code', 'item_name', 'item_spec', 'item_material', 'name_spec', 'unit', 'qty', 'lot_nos', 'warehouse', 'order_no', 'customer_po_no', 'remark', 'blank'],
        // 검사기준서 : 표 = 검사 항목 ( 빈 칸 열 = 측정값 · 판정을 손으로 적는 칸 )
        'INSPECTION_SPEC' => ['no', 'inspection_item_name', 'nature', 'method', 'standard_value', 'lower_limit', 'upper_limit', 'limit', 'unit', 'criteria', 'criteria_all', 'blank'],
        // 외주 발주서 : 작업지시의 외주 공정 줄
        'SUBCON_ORDER' => ['no', 'wo_no', 'item_code', 'item_name', 'item_spec', 'item_material', 'name_spec', 'process_name', 'unit', 'qty', 'unit_price', 'amount', 'due_date', 'remark', 'blank'],
        // 검사성적서 : 기준서 열 + 시료 1 ~ 10 · 측정값( 합침 ) · 판정
        'INSPECTION_REPORT' => ['no', 'inspection_item_name', 'nature', 'method', 'standard_value', 'lower_limit', 'upper_limit', 'limit', 'unit', 'criteria', 'criteria_all',
            'x1', 'x2', 'x3', 'x4', 'x5', 'x6', 'x7', 'x8', 'x9', 'x10', 'measured_all', 'judge', 'blank'],
        // 공정흐름표 ( 11-26 ) : 공정 줄 · 공정 코드( QR · 바코드 )
        'WO_FLOW' => ['no', 'seq', 'process_name', 'process_type', 'equipment', 'worker', 'due_date', 'op_code', 'blank'],
    ];
    private const MAX_COLS = 12;
    private const MAX_ROWS = 16;
    private const PAGE = ['P' => [210, 297], 'L' => [297, 210]];

    public function list(SiteConfigService $site) {
        return response()->json([
            'templates' => DocTemplate::orderBy('doc_type')->orderByRaw("is_default = 'Y' desc")->orderBy('doc_template_idx')->get()->map(fn (DocTemplate $t) => $this->row($t))->values(),
            'images'    => ['seal' => $site->imageDataUri('seal'), 'logo' => $site->imageDataUri('logo')],   // 미리 보기의 도장( 자사 직인 · 로고 )
        ]);
    }

    public function save(Request $request) {
        $v = $request->validate([
            'doc_template_idx' => 'nullable|integer',
            'template_name'    => 'required|string|max:50',
            'doc_type'         => ['required', Rule::in(array_keys(DocTemplate::TYPES))],
            'orientation'      => 'required|in:P,L',
            'is_default'       => 'required|in:Y,N',
            'is_use'           => 'required|in:Y,N',
            'remark'           => 'nullable|string|max:200',
            'design'           => 'required|array',
        ], [], ['template_name' => '양식 이름', 'doc_type' => '문서 종류', 'design' => '배치']);

        $t = !empty($v['doc_template_idx']) ? DocTemplate::find($v['doc_template_idx']) : new DocTemplate();
        if (!$t) {
            return response()->json(['message' => 'NotFound'], 404);
        }
        if ($t->exists && $t->doc_type !== $v['doc_type']) {
            throw ValidationException::withMessages(['doc_type' => ['문서 종류는 바꿀 수 없습니다. 새 양식으로 만드세요.']]);
        }
        if ($v['is_use'] === 'N' && $v['is_default'] === 'Y') {
            throw ValidationException::withMessages(['is_use' => ['기본 양식은 미사용으로 둘 수 없습니다. 기본 양식을 먼저 끄세요.']]);
        }
        $design = $this->design($v['design'], $v['doc_type'], $v['orientation']);

        DB::transaction(function () use ($t, $v, $design) {
            $t->fill([
                'template_name' => trim($v['template_name']), 'doc_type' => $v['doc_type'], 'orientation' => $v['orientation'],
                'design' => $design, 'is_default' => $v['is_default'], 'is_use' => $v['is_use'], 'remark' => $v['remark'] ?? null,
            ])->save();
            if ($t->is_default === 'Y') {   // 종류별 기본 양식은 하나 ( 없어도 된다 — 그러면 고정 배치 · 처음 배치로 인쇄 )
                DocTemplate::where('doc_type', $t->doc_type)->where('doc_template_idx', '!=', $t->doc_template_idx)->where('is_default', 'Y')->update(['is_default' => 'N']);
            }
        });

        return response()->json(['message' => 'Success', 'template' => $this->row($t->fresh())]);
    }

    public function delete(Request $request) {
        $v = $request->validate(['doc_template_idx' => 'required|integer']);
        $t = DocTemplate::find($v['doc_template_idx']);
        if (!$t) {
            return response()->json(['message' => 'NotFound'], 404);
        }
        $t->delete();   // 문서는 양식을 기억하지 않는다 ( 인쇄할 때의 기본 양식으로 그린다 ) — 지워도 남는 것이 없다

        return response()->json(['message' => 'Success']);
    }

    private function row(DocTemplate $t): array {
        return $t->only(['doc_template_idx', 'template_name', 'doc_type', 'orientation', 'design', 'is_default', 'is_use', 'remark']);
    }

    // ---- 배치 검사 · 정리 ----

    private function design(array $d, string $type, string $orientation): array {
        $fail  = fn (string $msg) => throw ValidationException::withMessages(['design' => [$msg]]);
        [$pageW, $pageH] = self::PAGE[$orientation];
        $margin = $this->clamp($d['margin_mm'] ?? 8, 3, 25);
        $head   = $this->grid(is_array($d['head'] ?? null) ? $d['head'] : [], $type, '머리 영역');
        $foot   = $this->grid(is_array($d['foot'] ?? null) ? $d['foot'] : [], $type, '아래 영역');

        $t    = is_array($d['table'] ?? null) ? $d['table'] : [];
        $cols = [];
        foreach (array_slice(is_array($t['columns'] ?? null) ? array_values($t['columns']) : [], 0, 16) as $c) {
            if (!in_array($c['field'] ?? null, self::COLUMNS[$type], true)) {
                $fail('품목 표에 이 문서에 없는 열이 있습니다.');
            }
            $cols[] = [
                'field' => $c['field'],
                'label' => mb_substr((string) ($c['label'] ?? ''), 0, 30),
                'width' => $this->clamp($c['width'] ?? 1, 0.2, 20, 2),
                'align' => in_array($c['align'] ?? null, ['left', 'center', 'right'], true) ? $c['align'] : 'left',
                // 줄바꿈 ( 11-24 ) — 저장에서 빠져 다시 열면 사라졌다 ( 11-25 ) · 안 정한 열은 null = 열 종류별 기본값( docDesign defaultWrap )
                'wrap'  => array_key_exists('wrap', $c) && $c['wrap'] !== null ? (bool) $c['wrap'] : null,
                // 코드 열 ( 11-26 ) : QR · 바코드 ( 기본 QR ) · 번호 글자 표시
                'code'    => in_array($c['field'], self::CODE_COLUMNS, true) ? (($c['code'] ?? 'QR') === 'BARCODE' ? 'BARCODE' : 'QR') : null,
                'show_no' => in_array($c['field'], self::CODE_COLUMNS, true) ? !empty($c['show_no']) : null,
                'scale'   => in_array($c['field'], self::CODE_COLUMNS, true) ? self::codeScale($c['scale'] ?? null) : null,   // 코드 크기 % ( 11-26 · QR )
                'scale_w' => in_array($c['field'], self::CODE_COLUMNS, true) ? self::codeScale($c['scale_w'] ?? $c['scale'] ?? null) : null,   // 바코드 가로 %
                'scale_h' => in_array($c['field'], self::CODE_COLUMNS, true) ? self::codeScale($c['scale_h'] ?? $c['scale'] ?? null) : null,   // 세로 %
                // 합계 줄 칸 ( 12-14 ) : BLANK · LABEL · SUM( 더하는 열만 ) · null = 안 정함( 옛 양식 — 첫 열 글자 + 더하는 열 )
                'sum_cell' => self::sumCell($c['sum_cell'] ?? null, $c['field']),
            ];
        }
        if (!$cols) {
            $fail('품목 표에 열이 하나는 있어야 합니다.');
        }
        // 범위 밖이면 말없이 바꾸지 않고 알린다 ( 11-26 — 줄 높이 30mm 넘게 넣으면 30 으로 저장돼 「저장이 안 된다」 )
        foreach ([['rows_per_page', '한 장 줄 수', 1, 60, ''], ['row_h_mm', '줄 높이', 4, 100, 'mm'], ['head_h_mm', '머리글 높이', 4, 30, 'mm']] as [$k, $label, $min, $max, $unit]) {
            if (isset($t[$k]) && is_numeric($t[$k]) && ((float) $t[$k] < $min || (float) $t[$k] > $max)) {
                $fail("{$label}는 {$min} ~ {$max}{$unit} 사이로 넣으세요.");
            }
        }
        $table = [
            'rows_per_page' => (int) $this->clamp($t['rows_per_page'] ?? 18, 1, 60, 0),
            'row_h_mm'      => $this->clamp($t['row_h_mm'] ?? 7.5, 4, 100),   // 상한 30 → 100 ( 11-26 · 공정흐름표처럼 큰 줄 )
            'head_h_mm'     => $this->clamp($t['head_h_mm'] ?? 7, 4, 30),
            'size'          => $this->clamp($t['size'] ?? 9, 5, 20),
            'sum'           => ($t['sum'] ?? 'Y') === 'N' ? 'N' : 'Y',
            'sum_label'     => mb_substr(trim((string) ($t['sum_label'] ?? '')), 0, 20),   // 합계 글자 ( 12-14 · 비우면 「합계」 )
            'sum_pages'     => ($t['sum_pages'] ?? 'ALL') === 'LAST' ? 'LAST' : 'ALL',      // 장마다 · 마지막 장만
            'columns'       => $cols,
        ];

        // 종이 높이 : 여백 × 2 + 머리 + 표( 머리줄 + 줄 × 줄 수 + 합계 줄 ) + 아래
        $need = $margin * 2 + $head['height_mm'] + $foot['height_mm'] + $table['head_h_mm'] + $table['row_h_mm'] * ($table['rows_per_page'] + ($table['sum'] === 'Y' ? 1 : 0));
        if ($need > $pageH + 0.01) {
            $fail('배치가 종이 높이( ' . $pageH . 'mm )를 넘습니다. ( 지금 ' . round($need, 1) . 'mm ) 한 장 줄 수나 영역 높이를 줄이세요.');
        }

        $stamps = StampDesign::clean($d['stamps'] ?? [], $pageW, $pageH);   // 장( A4 · 여백 포함 ) 왼쪽 위 기준 mm

        return ['margin_mm' => $margin, 'head' => $head, 'table' => $table, 'foot' => $foot, 'stamps' => $stamps];
    }

    // 합계 줄 칸 ( 12-14 )
    private static function sumCell($v, string $field): ?string {
        if (!in_array($v, ['BLANK', 'LABEL', 'SUM'], true)) {
            return null;
        }
        return $v === 'SUM' && !in_array($field, self::SUM_COLUMNS, true) ? 'BLANK' : $v;
    }

    // 격자 영역 하나 — 범위 · 겹침 · 항목 키
    private function grid(array $g, string $type, string $name): array {
        $fail = fn (string $msg) => throw ValidationException::withMessages(['design' => ["{$name} : {$msg}"]]);
        $cols = (int) ($g['cols'] ?? 0);
        $rows = (int) ($g['rows'] ?? 0);
        if ($cols < 1 || $cols > self::MAX_COLS || $rows < 1 || $rows > self::MAX_ROWS) {
            $fail('칸 수가 올바르지 않습니다. ( 열 1 ~ ' . self::MAX_COLS . ' · 행 1 ~ ' . self::MAX_ROWS . ' )');
        }
        $weights = fn ($list, int $n) => array_map(fn ($i) => $this->clamp((is_array($list) ? array_values($list) : [])[$i] ?? 1, 0.2, 20, 2), range(0, $n - 1));

        $taken = [];
        $cells = [];
        foreach (array_slice(is_array($g['cells'] ?? null) ? $g['cells'] : [], 0, $cols * $rows) as $c) {
            $r = (int) ($c['r'] ?? -1); $k = (int) ($c['c'] ?? -1);
            $rs = max(1, (int) ($c['rs'] ?? 1)); $cs = max(1, (int) ($c['cs'] ?? 1));
            if ($r < 0 || $k < 0 || $r + $rs > $rows || $k + $cs > $cols) {
                $fail('칸이 영역 밖으로 나갔습니다.');
            }
            for ($y = $r; $y < $r + $rs; $y++) {
                for ($x = $k; $x < $k + $cs; $x++) {
                    if (isset($taken["$y:$x"])) {
                        $fail('겹치는 칸이 있습니다.');
                    }
                    $taken["$y:$x"] = true;
                }
            }
            $kind = in_array($c['type'] ?? null, ['FIELD', 'TEXT', 'CODE'], true) ? $c['type'] : null;   // 예전 그림 칸( IMAGE )은 빈 칸으로 ( 11-25 — 도장으로 )
            if ($kind === 'FIELD' && !in_array($c['field'] ?? null, self::FIELDS[$type], true)) {
                $fail('이 문서에 넣을 수 없는 항목이 있습니다.');
            }
            if ($kind === 'CODE' && !in_array($c['field'] ?? null, self::CODE_FIELDS[$type] ?? [], true)) {
                $fail('이 문서에 넣을 수 없는 코드가 있습니다.');
            }
            if ($kind === null && $rs === 1 && $cs === 1 && empty($c['bg'])) {
                continue;   // 빈 한 칸은 저장하지 않는다
            }
            $cells[] = [
                'r' => $r, 'c' => $k, 'rs' => $rs, 'cs' => $cs, 'type' => $kind,
                'field' => in_array($kind, ['FIELD', 'CODE'], true) ? $c['field'] : null,
                'code'  => $kind === 'CODE' ? (($c['code'] ?? 'QR') === 'BARCODE' ? 'BARCODE' : 'QR') : null,   // QR · 바코드 ( 11-26 )
                'show_no' => $kind === 'CODE' ? !empty($c['show_no']) : null,                                      // 코드 아래 번호 글자
                'scale'   => $kind === 'CODE' ? self::codeScale($c['scale'] ?? null) : null,                       // 코드 크기 % ( 칸 대비 · 11-26 · QR )
                'scale_w' => $kind === 'CODE' ? self::codeScale($c['scale_w'] ?? $c['scale'] ?? null) : null,     // 바코드 가로 %
                'scale_h' => $kind === 'CODE' ? self::codeScale($c['scale_h'] ?? $c['scale'] ?? null) : null,     // 세로 %
                'text'  => $kind === 'TEXT' ? mb_substr((string) ($c['text'] ?? ''), 0, 200) : null,
                'size'  => $this->clamp($c['size'] ?? 9, 5, 40),
                'bold'  => !empty($c['bold']),
                'align' => in_array($c['align'] ?? null, ['left', 'center', 'right'], true) ? $c['align'] : 'left',
                'wrap'  => !empty($c['wrap']),
                'bg'    => !empty($c['bg']),
            ];
        }

        return [
            'height_mm' => $this->clamp($g['height_mm'] ?? 40, 0, 250),
            'cols' => $cols, 'rows' => $rows, 'col_w' => $weights($g['col_w'] ?? [], $cols), 'row_h' => $weights($g['row_h'] ?? [], $rows),
            'border' => ($g['border'] ?? 'Y') === 'N' ? 'N' : 'Y',
            'cells' => $cells,
        ];
    }

    private function clamp($v, float $min, float $max, int $round = 1): float {
        return round(max($min, min($max, is_numeric($v) ? (float) $v : $min)), $round);
    }

    // QR · 바코드 크기 ( 칸 · 행 높이 대비 % · 20 ~ 100 · 기본 100 — 11-26 )
    private static function codeScale($v): int {
        $n = (int) round((float) ($v ?? 100));
        return $n <= 0 ? 100 : max(20, min(100, $n));
    }
}
