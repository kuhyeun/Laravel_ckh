<?php

namespace MesCore\Menu\Services;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * 메뉴관리 → menus.php 반영 ( 12-18 · 개발 PC 전용 )
 *
 *   메뉴는 메뉴관리 화면에서만 만들고 고친다 — menus.php 는 새 설치 · 업데이트용 사본 ( 손으로 고치지 않는다 )
 *   diff()  : 개발 DB 메뉴 ↔ menus.php — 추가( DB 에만 ) · 변경( 값 · 상위 · 순서 ) · 삭제( menus.php 에만 = 메뉴관리에서 지움 )
 *   apply() : 고른 것을 빼고 DB 대로 menus.php 를 다시 쓴다 · 지운 메뉴는 menus_retired.php 로 ( 업데이트 때 미사용 처리 )
 *     주석은 메뉴 코드별로 기억했다 다시 붙인다 ( 항목 앞 · 칸 앞 · 칸 뒤 · 목록 끝 ) · 칸 순서도 파일 그대로
 *     쓰기 전에 새 파일을 읽어 보고 DB 와 같은지 확인한다 ( 틀리면 쓰지 않음 )
 *   제외 : 업체 메뉴( src/config/menus.php 의 코드 ) · 지운 메뉴 목록에 있고 미사용인 메뉴 ( 예 5006 · 5007 )
 *   켜짐 : APP_ENV=local 이고 menus.php 를 쓸 수 있고 시스템 계정( 레벨 0 )일 때만 ( 업체 서버 = 운영 이미지 → 꺼짐 )
 */
class MenuDefinitionSync {

    // 새 항목의 칸 순서 ( 이미 있는 항목은 파일에 적힌 순서 )
    private const ORDER = [
        'menu_code', 'menu_name', 'menu_icon', 'module_code', 'feature_key', 'url_path', 'page_component', 'page_options',
        'is_display', 'is_use', 'menu_level', 'read_only', 'is_admin', 'remark', 'level_perms', 'children',
    ];
    private const LEVELS = [0, 1, 10, 99];
    private const PERMS  = ['can_read', 'can_write', 'can_delete'];
    private const LABELS = [
        'menu_name' => '이름', 'menu_icon' => '아이콘', 'module_code' => '모듈', 'feature_key' => '기능 스위치', 'url_path' => '경로',
        'page_component' => '화면', 'page_options' => '화면 옵션', 'is_display' => '표시', 'is_use' => '사용', 'menu_level' => '레벨',
        'read_only' => '조회 전용', 'is_admin' => '관리자 메뉴', 'remark' => '비고', 'level_perms' => '레벨 권한',
        '_parent' => '상위 메뉴', '_order' => '순서',
    ];

    private string $path;
    private string $retiredPath;

    public function __construct(?string $path = null, ?string $retiredPath = null) {
        $root = dirname(__DIR__, 3) . '/config';
        $this->path        = $path ?? "{$root}/menus.php";
        $this->retiredPath = $retiredPath ?? "{$root}/menus_retired.php";
    }

    public static function enabled(): bool {
        $f = dirname(__DIR__, 3) . '/config/menus.php';
        return app()->environment('local') && is_file($f) && is_writable($f)
            && (int) (Auth::user()?->user_level ?? 99) === 0;   // 시스템 계정만 ( 12-21 )
    }

    // ---------- 비교 ----------

    /** @return array{items: array, file: string} */
    public function diff(): array {
        [$db, $dbOrder] = $this->dbTree();
        [$file, $fileOrder] = $this->fileTree();
        $items = [];

        foreach ($db as $code => $n) {
            $code = (string) $code;   // 숫자만인 코드는 배열 키에서 정수가 된다
            if (!isset($file[$code])) {
                $items[] = ['key' => "add:{$code}", 'kind' => 'add', 'code' => $code, 'name' => $n['data']['menu_name'],
                    'parent' => $n['parent'], 'detail' => $this->screenText($n['data']), 'fields' => []];
                continue;
            }
            $fields = $this->fieldDiff($file[$code]['data'], $n['data']);
            if ($file[$code]['parent'] !== $n['parent']) {
                $fields[] = ['field' => self::LABELS['_parent'], 'before' => $file[$code]['parent'] ?? '( 최상위 )', 'after' => $n['parent'] ?? '( 최상위 )'];
            } elseif ($this->movedAmongSiblings($code, $n['parent'], $dbOrder, $fileOrder, $db, $file)) {
                $fields[] = ['field' => self::LABELS['_order'], 'before' => '', 'after' => '바뀜'];
            }
            if ($fields) {
                $items[] = ['key' => "change:{$code}", 'kind' => 'change', 'code' => $code, 'name' => $n['data']['menu_name'],
                    'parent' => $n['parent'], 'detail' => '', 'fields' => $fields];
            }
        }
        foreach ($file as $code => $n) {
            $code = (string) $code;   // 숫자만인 코드는 배열 키에서 정수가 된다
            if (!isset($db[$code])) {
                $items[] = ['key' => "remove:{$code}", 'kind' => 'remove', 'code' => $code, 'name' => $n['data']['menu_name'],
                    'parent' => $n['parent'], 'detail' => $this->screenText($n['data']), 'fields' => []];
            }
        }
        // 상위 메뉴 이름 ( 화면에 「생산관리 아래」 )
        foreach ($items as &$it) {
            $it['parent_name'] = $it['parent'] === null ? null : ($db[$it['parent']]['data']['menu_name'] ?? $file[$it['parent']]['data']['menu_name'] ?? null);
        }
        unset($it);
        return ['items' => $items, 'file' => 'packages/mes-core/config/menus.php'];
    }

    // ---------- 반영 ----------

    /**
     * @param string[] $skip 반영하지 않을 줄 key ( add:코드 · change:코드 · remove:코드 )
     * @return array{added: int, changed: int, removed: int}
     */
    public function apply(array $skip = []): array {
        $skip = array_flip($skip);
        $diff = $this->diff();
        $count = ['added' => 0, 'changed' => 0, 'removed' => 0];
        foreach ($diff['items'] as $it) {
            if (!isset($skip[$it['key']])) $count[['add' => 'added', 'change' => 'changed', 'remove' => 'removed'][$it['kind']]]++;
        }
        if (!array_sum($count)) {
            return $count;
        }
        [$text, $retiredText, $codes, $retired] = $this->build(array_keys($skip));
        $this->writeChecked($this->path, $text, fn ($arr) => $this->codesOf($arr) === $codes);
        $this->writeChecked($this->retiredPath, $retiredText, fn ($arr) => $this->sortedKeys($arr) === $this->sortedKeys($retired));
        return $count;
    }

    /**
     * 새 menus.php · menus_retired.php 글자 ( 쓰지는 않는다 — apply 와 시험이 쓴다 )
     * @param string[] $skip
     * @return array{0: string, 1: string, 2: string[], 3: array<string, array>}
     */
    public function build(array $skip = []): array {
        $skip = array_flip($skip);
        $src  = file_get_contents($this->path);
        $nl   = str_contains($src, "\r\n") ? "\r\n" : "\n";
        $meta = $this->parseComments($src);
        [$db] = $this->dbTree();
        [$file] = $this->fileTree();

        // 출력 트리 — DB 순서 · 뺀 추가는 하위까지 빼고 · 뺀 변경은 파일 값 그대로
        $children = [];
        $dropped  = [];
        foreach ($db as $code => $n) {
            $code = (string) $code;   // 숫자만인 코드는 배열 키에서 정수가 된다
            $p = $n['parent'];
            if (($p !== null && isset($dropped[$p])) || (!isset($file[$code]) && isset($skip["add:{$code}"]))) {
                $dropped[$code] = true;
                continue;
            }
            $data = !isset($file[$code]) ? $n['data'] : (isset($skip["change:{$code}"]) ? $file[$code]['data'] : $this->preferFile($file[$code]['data'], $n['data']));
            $children[$p ?? ''][] = ['code' => $code, 'data' => $data];
        }
        // 뺀 삭제 = 파일 항목을 그대로 둔다 ( 원래 상위의 맨 뒤 · 상위가 없으면 최상위 맨 뒤 )
        $retired = $this->retired();
        foreach ($file as $code => $n) {
            $code = (string) $code;   // 숫자만인 코드는 배열 키에서 정수가 된다
            if (isset($db[$code])) continue;
            if (isset($skip["remove:{$code}"])) {
                $p = $n['parent'] !== null && (isset($db[$n['parent']]) || isset($file[$n['parent']])) ? $n['parent'] : '';
                $children[$p][] = ['code' => $code, 'data' => $n['data']];
            } else {
                $retired[$code] = [$n['data']['menu_name'], $n['data']['page_component'] ?? null, date('Y-m-d')];
            }
        }
        // 지운 메뉴 앞 주석은 같은 목록의 다음 메뉴로 ( 없으면 목록 끝 ) — 여러 메뉴를 함께 설명하는 주석이 있다
        $kept = [];
        foreach ($children as $list) {
            foreach ($list as $c) $kept[$c['code']] = true;
        }
        [, $fileOrder] = $this->fileTree();
        foreach ($file as $code => $n) {
            $code = (string) $code;
            if (isset($kept[$code]) || empty($meta['entries'][$code]['before'])) continue;
            $sibs = $fileOrder[$n['parent'] ?? ''] ?? [];
            $next = null;
            foreach (array_slice($sibs, (int) array_search($code, $sibs, true) + 1) as $c) {
                if (isset($kept[$c])) { $next = $c; break; }
            }
            $owner = $n['parent'] ?? '';
            if ($next !== null) {
                $meta['entries'][$next]['before'] = array_merge($meta['entries'][$code]['before'], $meta['entries'][$next]['before'] ?? []);
            } elseif (isset($meta['entries'][$owner])) {
                $meta['entries'][$owner]['end'] = array_merge($meta['entries'][$owner]['end'], $meta['entries'][$code]['before']);
            }
        }

        // 다시 만든 메뉴는 지운 목록에서 뺀다
        foreach ($children as $list) {
            foreach ($list as $c) unset($retired[$c['code']]);
        }

        $text = implode($nl, $meta['header']) . $nl . $this->renderList($children, '', 1, $meta, $nl) . '];' . $nl;
        return [$text, $this->renderRetired($retired, $nl), $this->codesOfTree($children, ''), $retired];
    }

    // ---------- DB ----------

    /** @return array{0: array<string, array{data: array, parent: ?string}>, 1: array<string, string[]>} 코드 → 항목 ( 부모 다음 자식 · 형제는 레벨 0 정렬 순 ) · 부모 → 자식 코드 */
    private function dbTree(): array {
        $rows = DB::table('system_menu')->get()->keyBy('menu_code');
        $opts = DB::table('system_menu_option as o')->join('system_menu as m', 'm.menu_idx', '=', 'o.menu_idx')
            ->get(['m.menu_code', 'o.menu_level', 'o.menu_sort', 'o.can_read', 'o.can_write', 'o.can_delete'])->groupBy('menu_code');
        $skip    = $this->vendorCodes();
        $retired = $this->retired();
        $byParent = [];
        foreach ($rows as $code => $r) {
            if (isset($skip[$code]) || (isset($retired[$code]) && $r->is_use === 'N')) continue;
            $byParent[$r->parent_menu_code ?? ''][] = $r;
        }
        // 형제 순서 = 레벨 0 정렬 번호 — 사용자 · 관리자 메뉴는 번호를 따로 세어 같은 번호가 있다 → 같으면 지금 파일 순서 · 그다음 코드
        $sort = fn ($r) => (int) (($opts[$r->menu_code] ?? collect())->firstWhere('menu_level', 0)->menu_sort ?? 1e9);
        $filePos = [];
        foreach ($this->fileTree()[1] as $codes) {
            foreach ($codes as $i => $c) $filePos[$c] = $i;
        }
        $pos = fn ($r) => $filePos[$r->menu_code] ?? PHP_INT_MAX;
        foreach ($byParent as &$list) {
            usort($list, fn ($a, $b) => ($sort($a) <=> $sort($b)) ?: ($pos($a) <=> $pos($b)) ?: strcmp($a->menu_code, $b->menu_code));
        }
        unset($list);

        $out = []; $order = [];
        $walk = function (string $parent) use (&$walk, &$out, &$order, $byParent, $opts) {
            foreach ($byParent[$parent] ?? [] as $r) {
                $out[$r->menu_code] = ['data' => $this->entryOf($r, $opts[$r->menu_code] ?? collect()), 'parent' => $parent === '' ? null : $parent];
                $order[$parent][] = $r->menu_code;
                $walk($r->menu_code);
            }
        };
        $walk('');
        return [$out, $order];
    }

    // DB 한 줄 → menus.php 항목 ( 기본값인 칸은 적지 않는다 )
    private function entryOf(object $r, $opts): array {
        $level = (int) ($opts->max('menu_level') ?? 99);
        $e = [
            'menu_code' => $r->menu_code, 'menu_name' => $r->menu_name, 'menu_icon' => $r->menu_icon ?: null, 'module_code' => (string) $r->module_code,
        ];
        foreach (['feature_key', 'url_path', 'page_component', 'page_options', 'remark'] as $k) {
            if ($r->$k !== null && $r->$k !== '') $e[$k] = $r->$k;
        }
        if ($r->is_display === 'N') $e['is_display'] = 'N';
        if ($r->is_use === 'N') $e['is_use'] = 'N';
        $e['menu_level'] = $level;
        if ($r->read_only === 'Y') $e['read_only'] = 'Y';
        if ($r->is_admin !== ($level <= 1 ? 'Y' : 'N')) $e['is_admin'] = $r->is_admin;
        // 레벨 권한 — 기본( 레벨 0 · 사용자 메뉴 = 모두 Y / 관리자 메뉴 = 읽기만 )과 다른 것만
        $perms = [];
        foreach (self::LEVELS as $l) {
            $o = $opts->firstWhere('menu_level', $l);
            if (!$o || $l > $level) continue;
            $base = ($level > 1 || $l === 0) ? 'YYY' : 'YNN';
            foreach (self::PERMS as $i => $p) {
                if ($o->$p !== $base[$i]) $perms[$l][$p] = $o->$p;
            }
        }
        if ($perms) $e['level_perms'] = $perms;
        return $e;
    }

    // 업체 메뉴 코드 ( src/config/menus.php — 업체 파일이 관리 )
    private function vendorCodes(): array {
        $list = config('menus', []);
        return is_array($list) ? array_flip($this->codesOf($list)) : [];
    }

    /** @return array<string, array{0: string, 1: ?string, 2: string}> 지운 메뉴 코드 → [ 이름 · 화면 · 반영한 날 ] */
    public function retired(): array {
        if (!is_file($this->retiredPath)) return [];
        $data = require $this->retiredPath;
        return is_array($data) ? array_combine(array_map('strval', array_keys($data)), array_values($data)) : [];
    }

    // ---------- 파일 ----------

    /** @return array{0: array<string, array{data: array, parent: ?string}>, 1: array<string, string[]>} */
    private function fileTree(): array {
        $list = (static fn ($f) => require $f)($this->path);
        $out = []; $order = [];
        $walk = function (array $items, ?string $parent) use (&$walk, &$out, &$order) {
            foreach ($items as $m) {
                $code = (string) $m['menu_code'];
                $data = $m;
                unset($data['children']);
                $out[$code] = ['data' => $data, 'parent' => $parent];
                $order[$parent ?? ''][] = $code;
                if (!empty($m['children'])) $walk($m['children'], $code);
            }
        };
        $walk(is_array($list) ? $list : [], null);
        return [$out, $order];
    }

    /**
     * 주석 · 칸 순서 기억 — 줄 단위 ( menus.php 모양 : 항목 「[」 한 줄 · 칸 한 줄 · 「'children' => [」 · 「],」 )
     * @return array{header: string[], entries: array<string, array{before: string[], fields: array<string, string[]>, inline: array<string, string>, order: string[], end: string[]}>}
     */
    private function parseComments(string $src): array {
        $lines = preg_split('/\r\n|\n/', $src);
        $start = null;
        foreach ($lines as $i => $l) {
            if (preg_match('/^return \[\s*$/', $l)) { $start = $i; break; }
        }
        if ($start === null) throw new RuntimeException('menus.php 모양을 알 수 없습니다. ( return [ 줄이 없음 )');
        $meta = ['header' => array_slice($lines, 0, $start + 1), 'entries' => ['' => ['before' => [], 'fields' => [], 'inline' => [], 'order' => [], 'end' => []]]];
        $stack   = [['type' => 'list', 'owner' => '']];   // list( owner = 상위 코드 ) · entry( code )
        $pending = [];
        $entryBefore = [];
        foreach (array_slice($lines, $start + 1) as $l) {
            $t = trim($l);
            if ($t === '' ) continue;
            if (str_starts_with($t, '//')) { $pending[] = $t; continue; }
            if ($t === '[') {
                $stack[] = ['type' => 'entry', 'code' => null];
                $entryBefore = $pending; $pending = [];
                continue;
            }
            if (preg_match("/^'children' => \[\],?$/", $t)) {
                $top = &$stack[count($stack) - 1];
                $this->metaField($meta, $top['code'], 'children', $pending, '');
                unset($top);
                $pending = [];
                continue;
            }
            if (preg_match("/^'children' => \[$/", $t)) {
                $code = $stack[count($stack) - 1]['code'];
                $this->metaField($meta, $code, 'children', $pending, '');
                $pending = [];
                $stack[] = ['type' => 'list', 'owner' => $code];
                continue;
            }
            if (preg_match('/^\],?$/', $t) || $t === '];') {
                $top = array_pop($stack);
                if ($top['type'] === 'list') {
                    $meta['entries'][$top['owner']]['end'] = $pending;
                }
                $pending = [];
                continue;
            }
            if (preg_match("/^'(\w+)' => (.+?),(\s+\/\/.*)?$/", $t, $m)) {
                $top = &$stack[count($stack) - 1];
                if ($m[1] === 'menu_code') {
                    $top['code'] = trim($m[2], "'");
                    $meta['entries'][$top['code']] = ['before' => $entryBefore, 'fields' => [], 'inline' => [], 'order' => [], 'end' => []];
                }
                $this->metaField($meta, $top['code'], $m[1], $pending, isset($m[3]) ? trim($m[3]) : '');
                unset($top);
                $pending = [];
                continue;
            }
            throw new RuntimeException("menus.php 에서 알 수 없는 줄 : {$t}");
        }
        return $meta;
    }

    private function metaField(array &$meta, ?string $code, string $field, array $before, string $inline): void {
        if ($code === null) throw new RuntimeException("menus.php 에서 menu_code 보다 먼저 나온 칸 : {$field}");
        $meta['entries'][$code]['order'][] = $field;
        if ($before) $meta['entries'][$code]['fields'][$field] = $before;
        if ($inline !== '') $meta['entries'][$code]['inline'][$field] = $inline;
    }

    // ---------- 쓰기 ----------

    private function renderList(array $children, string $owner, int $depth, array $meta, string $nl): string {
        $pad = str_repeat('    ', $depth * 2 - 1);   // 항목 「[」 들여쓰기 : 4 · 12 · 20 …
        $in  = $pad . '    ';
        $out = '';
        foreach ($children[$owner] ?? [] as $c) {
            $m = $meta['entries'][$c['code']] ?? ['before' => [], 'fields' => [], 'inline' => [], 'order' => [], 'end' => []];
            foreach ($m['before'] as $cm) $out .= $pad . $cm . $nl;
            $out .= $pad . '[' . $nl;
            $data = $c['data'];
            $has  = !empty($children[$c['code']]);
            $keys = array_keys($data);
            if ($has || in_array('children', $m['order'], true)) $keys[] = 'children';
            foreach ($this->fieldOrder($keys, $m['order']) as $k) {
                foreach ($m['fields'][$k] ?? [] as $cm) $out .= $in . $cm . $nl;
                if ($k === 'children') {
                    if (!$has) { $out .= "{$in}'children' => []," . $nl; continue; }
                    $out .= "{$in}'children' => [" . $nl . $this->renderList($children, $c['code'], $depth + 1, $meta, $nl) . "{$in}]," . $nl;
                    continue;
                }
                $out .= "{$in}'{$k}' => " . $this->export($k, $data[$k]) . ',' . (isset($m['inline'][$k]) ? '   ' . $m['inline'][$k] : '') . $nl;
            }
            $out .= $pad . '],' . $nl;
        }
        foreach ($meta['entries'][$owner]['end'] ?? [] as $cm) $out .= $pad . $cm . $nl;
        return $out;
    }

    // 파일에 적힌 순서 그대로 · 새 칸은 ORDER 에서 바로 앞 칸 뒤에
    private function fieldOrder(array $keys, array $fileOrder): array {
        $pos = [];
        foreach ($keys as $k) {
            $i = array_search($k, $fileOrder, true);
            if ($i !== false) { $pos[$k] = $i; continue; }
            $p = -1;
            foreach (array_slice(self::ORDER, 0, (int) array_search($k, self::ORDER, true)) as $prev) {
                $j = array_search($prev, $fileOrder, true);
                if ($j !== false) $p = max($p, $j);
            }
            $pos[$k] = $p + 0.5 + array_search($k, self::ORDER, true) / 100;
        }
        asort($pos);
        return array_keys($pos);
    }

    private function export(string $key, $v): string {
        if ($v === null) return 'null';
        if (is_int($v)) return (string) $v;
        if ($key === 'level_perms') {
            ksort($v);
            return '[ ' . implode(', ', array_map(fn ($l, $p) => "{$l} => [ " . implode(', ', array_map(fn ($k, $x) => "'{$k}' => " . $this->str($x), array_keys($p), $p)) . ' ]', array_keys($v), $v)) . ' ]';
        }
        if (is_array($v)) return var_export($v, true);
        return $this->str((string) $v);
    }

    private function str(string $s): string {
        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $s) . "'";
    }

    private function renderRetired(array $retired, string $nl): string {
        ksort($retired, SORT_STRING);
        $out = ['<?php', '',
            '// 지운 Core 메뉴 ( 12-18 · 메뉴관리 [menus.php 반영] 이 적는다 — 손으로 고치지 않는다 )',
            '//   코드 => [ 이름 · 화면( page_component ) · 반영한 날 ]',
            '//   이미 설치된 곳은 업데이트( MenuSeeder ) 때 미사용( is_use N )으로 — 지우지는 않는다 ( 권한 · 로그가 참조 ) · 화면이 같은 메뉴만 ( 업체가 같은 코드로 만든 메뉴는 그대로 )',
            '//   같은 코드를 다시 만들어 반영하면 여기서 빠진다',
            'return ['];
        foreach ($retired as $code => [$name, $screen, $at]) {
            $out[] = '    ' . $this->str((string) $code) . ' => [ ' . $this->str((string) $name) . ', ' . ($screen === null ? 'null' : $this->str($screen)) . ', ' . $this->str((string) $at) . ' ],';
        }
        $out[] = '];';
        return implode($nl, $out) . $nl;
    }

    // 임시 파일에 쓰고 읽어 본 뒤 맞으면 진짜 파일에
    private function writeChecked(string $path, string $text, callable $check): void {
        $tmp = $path . '.tmp-' . getmypid();
        file_put_contents($tmp, $text);
        try {
            $arr = (static fn ($f) => require $f)($tmp);
            if (!is_array($arr) || !$check($arr)) throw new RuntimeException(basename($path) . ' 을 만들었지만 내용이 맞지 않아 쓰지 않았습니다.');
        } finally {
            @unlink($tmp);
        }
        if (file_put_contents($path, $text, LOCK_EX) === false) throw new RuntimeException(basename($path) . ' 을 쓰지 못했습니다.');
        if (function_exists('opcache_invalidate')) @opcache_invalidate($path, true);
    }

    // ---------- 도움 ----------

    // 뜻이 같으면 파일에 적힌 모양 그대로 ( page_options 띄어쓰기 · 기본값을 적어 둔 칸 ) — 바뀐 것 없으면 파일이 그대로 나온다
    private function preferFile(array $file, array $db): array {
        $out = $db;
        foreach ($file as $k => $v) {
            $d = array_key_exists($k, $db) ? $db[$k] : $this->defaultOf($k, $db);
            if ($this->same($k, $v, $d)) $out[$k] = $v;
        }
        return $out;
    }

    private function sortedKeys(array $a): array {
        $k = array_map('strval', array_keys($a));
        sort($k, SORT_STRING);
        return $k;
    }

    private function codesOf(array $list): array {
        $out = [];
        foreach ($list as $m) {
            $out[] = (string) $m['menu_code'];
            if (!empty($m['children'])) array_push($out, ...$this->codesOf($m['children']));
        }
        return $out;
    }

    private function codesOfTree(array $children, string $owner): array {
        $out = [];
        foreach ($children[$owner] ?? [] as $c) {
            $out[] = $c['code'];
            array_push($out, ...$this->codesOfTree($children, $c['code']));
        }
        return $out;
    }

    private function fieldDiff(array $file, array $db): array {
        $out = [];
        foreach (array_unique(array_merge(array_keys($file), array_keys($db))) as $k) {
            if ($k === 'menu_code') continue;
            $a = $file[$k] ?? $this->defaultOf($k, $file);
            $b = $db[$k] ?? $this->defaultOf($k, $db);
            if ($this->same($k, $a, $b)) continue;
            $out[] = ['field' => self::LABELS[$k] ?? $k, 'before' => $this->show($a), 'after' => $this->show($b)];
        }
        return $out;
    }

    private function defaultOf(string $k, array $e) {
        return match ($k) {
            'is_display', 'is_use' => 'Y',
            'read_only'            => 'N',
            'is_admin'             => ((int) ($e['menu_level'] ?? 99)) <= 1 ? 'Y' : 'N',
            'level_perms'          => [],
            'module_code'          => '',
            default                => null,
        };
    }

    private function same(string $k, $a, $b): bool {
        if ($k === 'page_options' && is_string($a) && is_string($b)) return json_decode($a, true) == json_decode($b, true);
        if ($k === 'level_perms') return $this->normPerms($a) === $this->normPerms($b);
        if ($k === 'menu_level') return (int) $a === (int) $b;
        return (string) ($a ?? '') === (string) ($b ?? '');
    }

    private function normPerms($p): array {
        $p = is_array($p) ? $p : [];
        ksort($p);
        foreach ($p as &$x) ksort($x);
        return $p;
    }

    private function show($v): string {
        if ($v === null || $v === '') return '( 없음 )';
        if (is_array($v)) return $v ? json_encode($v, JSON_UNESCAPED_UNICODE) : '( 기본 )';
        return (string) $v;
    }

    private function screenText(array $e): string {
        return implode(' · ', array_filter([$e['url_path'] ?? null, $e['page_component'] ?? null]));
    }

    // 같은 상위 안에서 순서가 바뀌었나 ( 양쪽에 다 있는 형제끼리 앞뒤 비교 )
    private function movedAmongSiblings(string $code, ?string $parent, array $dbOrder, array $fileOrder, array $db, array $file): bool {
        $p = $parent ?? '';
        $a = array_values(array_filter($dbOrder[$p] ?? [], fn ($c) => isset($file[$c]) && $file[$c]['parent'] === $parent));
        $b = array_values(array_filter($fileOrder[$p] ?? [], fn ($c) => isset($db[$c]) && $db[$c]['parent'] === $parent));
        return array_search($code, $a, true) !== array_search($code, $b, true);
    }
}
