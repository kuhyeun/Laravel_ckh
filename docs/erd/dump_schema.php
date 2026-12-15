<?php
// ERD 용 스키마 뽑기 — make.sh 가 컨테이너에서 tinker 로 부른다 ( 결과 : /tmp/erd_schema.json )
//   표 · 설명 / 컬럼( 이름 · 형 · 키 · 설명 ) / 외래키
$db   = DB::getDatabaseName();
$fk   = DB::select("select table_name t, column_name c, referenced_table_name rt, referenced_column_name rc from information_schema.key_column_usage where table_schema = ? and referenced_table_name is not null order by t, c", [$db]);
$cols = DB::select("select table_name t, column_name c, column_type ty, column_key k, column_comment cm, ordinal_position o from information_schema.columns where table_schema = ? order by t, o", [$db]);
$tabs = DB::select("select table_name t, table_comment c from information_schema.tables where table_schema = ? and table_type = 'BASE TABLE'", [$db]);
file_put_contents('/tmp/erd_schema.json', json_encode(['fk' => $fk, 'cols' => $cols, 'tabs' => $tabs], JSON_UNESCAPED_UNICODE));
echo 'tables ' . count($tabs) . ' · columns ' . count($cols) . ' · fk ' . count($fk) . "\n";
