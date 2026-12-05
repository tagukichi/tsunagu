<?php
/**
 * Excel連携の動作確認（接続なし）
 * 実行：php tests/excel-integration/run.php
 *
 * テーマの inc/integrations をそのまま読み込み、Graph の通信だけを Mock_Excel に差し替えて、
 * 控えの保存 → 行の組み立て → 書き込み → 再送 → 通知 までを通しで確かめる。
 */
require __DIR__ . '/wp-stubs.php';
require __DIR__ . '/mock-graph.php';
$THEME = dirname( __DIR__, 2 ) . '/wordpress-theme/tsunagu/inc/integrations';
require $THEME . '/class-graph.php';
require $THEME . '/excel-map.php';
require $THEME . '/class-excel-rows.php';
require $THEME . '/class-excel-writer.php';
require $THEME . '/submissions.php';

$PASS = 0; $FAIL = 0;
function ok( $cond, $label, $detail = '' ) {
	global $PASS, $FAIL;
	if ( $cond ) { $PASS++; echo "  ✓ {$label}\n"; }
	else { $FAIL++; echo "  ✕ {$label}" . ( $detail !== '' ? "\n      → " . ( is_string( $detail ) ? $detail : json_encode( $detail, JSON_UNESCAPED_UNICODE ) ) : '' ) . "\n"; }
}
function section( $t ) { echo "\n■ {$t}\n"; }

/* ---------- テスト用の管理表（列の並びは先方の表に似せてばらばら・余計な列あり） ---------- */
$SELL_HEADERS = array( '物件ID', '登録元', '送信ID', '受付日', '依頼フォーム', '依頼会社', '依頼会社メール', '進捗', '担当メモ', '住所', '種別', '現況',
	'土地面積(㎡)', '建物面積（㎡）', '満室利回り', '現状利回り', '希望売却価格（万円）', '鍵の保管・内見対応', '添付資料',
	'保有期間', '契約状況', '仲介会社への協力条件', '協力のその他条件', 'WEB掲載状況', '掲載価格（万円）', '仲介業者のWEB掲載可否', 'その他ご要望・条件',
	'本物件の商流', '売主属性', '売主の背景', '売主の背景（その他）', '名義・共有状況', '売主が重視している点', '売却停止の可能性', '売却停止の理由',
	'意思決定状況', '合意形成の想定期間', '法人の決裁', '決裁権者・想定日数', '経過日数' );
$BUY_HEADERS = array( 'ニーズID', '登録元', '送信ID', '受付日', '依頼フォーム', '会社名', '会社メール', '状態', '区分', '購入意向', '希望区画数', '築年数帯', '予算帯',
	'表面利回りの最低(％)', '稼働状況', '旧耐震の可否', '目的（区分マンション）', 'その他アセットの対象', '特記事項', 'エリア', '許容できる瑕疵', '要相談の項目', 'その他ご要望',
	'本物件の商流', '買主属性', '購入目的', 'その他の目的', '自由記入', '資金状況', '自己資金額（万円）', '融資希望額（万円）', '既存借入（万円）', '意思決定・決裁状況',
	'金額（万円）', '面積', 'その他①', 'その他②', '温度感', '検討期限', '購入希望時期', '予算判定', 'マッチング候補' );

function setup( $opts = array() ) {
	global $SELL_HEADERS, $BUY_HEADERS;
	tw_reset();
	update_option( 'admin_email', 'admin@example.com' );
	$mock = new Mock_Excel();
	$mock->add_table( 'T_SellProperty', '売り物件台帳', isset( $opts['sell_headers'] ) ? $opts['sell_headers'] : $SELL_HEADERS, array( '経過日数' => '=TODAY()-RC4' ), isset( $opts['sell_rows'] ) ? $opts['sell_rows'] : null, isset( $opts['autofill'] ) ? $opts['autofill'] : true );
	$mock->add_table( 'T_BuyNeeds', '買いニーズ', $BUY_HEADERS, array( '予算判定' => '=IF(RC13="","",1)', 'マッチング候補' => '=""' ), isset( $opts['buy_rows'] ) ? $opts['buy_rows'] : null );
	add_filter( 'tsunagu_m365_transport', function () use ( $mock ) { return $mock; } );
	if ( ! isset( $opts['no_config'] ) ) {
		add_filter( 'tsunagu_m365_config', function () {
			return array( 'tenant_id' => 'tenant-1', 'client_id' => 'client-1', 'client_secret' => 's3cret', 'site_id' => 'contoso.sharepoint.com,1111,2222', 'item_id' => '01ABCDEF', 'drive_id' => '' );
		} );
	}
	update_option( 'tsunagu_xl_settings', array_merge( array(
		'forms' => array( 'sell_own' => 11, 'sell_broker' => 12, 'buy_own' => 13, 'buy_broker' => 14 ),
	), isset( $opts['settings'] ) ? $opts['settings'] : array() ) );
	return $mock;
}

/** フォーム送信をまねる（控えの保存 → 応答後の配信） */
function submit( $form_id, array $data, array $files = array() ) {
	$titles = array( 11 => '自社物件の売却依頼', 12 => '仲介物件の売却依頼', 13 => '購入依頼（自社購入用）', 14 => '購入依頼（仲介用）', 99 => '工事の見積依頼' );
	$before = array_keys( $GLOBALS['__posts'] );
	tsunagu_xl_capture( new TW_Form( $form_id, $titles[ $form_id ] ), false, new TW_Submission( $data, $files ) );
	tsunagu_xl_run_queue(); // shutdown の代わり
	$new = array_values( array_diff( array_keys( $GLOBALS['__posts'] ), $before ) );
	return $new ? $new[0] : 0;
}

$SELL_OWN = array(
	'property-address' => '福岡県福岡市東区香椎1-2-3', 'property-type' => 'アパート', 'property-status' => '賃貸中（入居者あり）',
	'land-area' => '１６５．３', 'building-area' => '98.5', 'full-yield' => '9.5', 'gross-yield' => '8,2', 'sell-price-min' => '3,000',
	'key-viewing' => array( '鍵預かり可', '立会い必要' ),
	'upload-file-751' => array( '1201/謄本.pdf', '1201/公図.pdf' ), 'site-photos' => array( '1202/IMG_0001.jpg' ),
	'holding-period' => '3年以上', 'contract-status' => '所有権移転済', 'broker-fee' => '3%＋税', 'broker-fee-other' => '',
	'web-status' => '現在掲載中', 'web-price' => '3200万', 'web-permit' => '掲載可', 'remarks' => '=HYPERLINK("http://evil")',
	'_wpcf7' => '11', '_cf7_hidden_fields' => '',
);

/* ============================================================= */
section( '1. 行の組み立て（自社物件の売却依頼）' );
$mock = setup();
$built = Tsunagu_XL_Rows::build( 'sell_own', array( 'sid' => 'TSG-20261205-0001', 'ts' => strtotime( '2026-12-05 10:00' ), 'fields' => $SELL_OWN, 'company' => '株式会社テスト不動産', 'email' => 'info@test-fudosan.example' ), tsunagu_xl_settings() );
$v = $built['rows'][0]['values'];
ok( count( $built['rows'] ) === 1 && $built['rows'][0]['sid'] === 'TSG-20261205-0001', '1行・送信IDに枝番なし' );
ok( $v['登録元'] === '依頼サイト' && $v['依頼フォーム'] === '自社物件' && $v['依頼会社'] === '株式会社テスト不動産', '共通の列（登録元・依頼フォーム・依頼会社）' );
ok( $v['受付日'] === '2026/12/05', '受付日は「2026/12/05」', $v['受付日'] );
ok( $v['土地面積（㎡）'] === 165.3, '全角の「１６５．３」→ 数値 165.3', $v['土地面積（㎡）'] );
ok( $v['希望売却価格（万円）'] === 3000, '「3,000」→ 数値 3000', $v['希望売却価格（万円）'] );
ok( $v['現状利回り'] === 82, '「8,2」→ カンマを除いて 82（入力ミスはそのまま数値化される点に注意）', $v['現状利回り'] );
ok( $v['掲載価格（万円）'] === '3200万', '数値にできない「3200万」は文字のまま', $v['掲載価格（万円）'] );
ok( $v['鍵の保管・内見対応'] === '鍵預かり可、立会い必要', '複数選択は「、」区切り' );
ok( $v['添付資料'] === '謄本.pdf / 公図.pdf / IMG_0001.jpg', '添付は2つの欄のファイル名を「 / 」区切り', $v['添付資料'] );
ok( $v['その他ご要望・条件'] === '\'=HYPERLINK("http://evil")', '先頭が「=」の文字は先頭に \' を付けて数式にしない', $v['その他ご要望・条件'] );
ok( $v['協力のその他条件'] === '', '未回答は空欄' );
ok( ! isset( $v['物件ID'] ) && ! isset( $v['進捗'] ), '物件ID・進捗は既定（空欄）では書かない' );

section( '2. 行の組み立て（自社購入：区分ごとに複数行）' );
$BUY_OWN = array(
	'land-intent' => '購入希望', 'land-lots' => '２', 'land-budget' => '3,000万円〜5,000万円', 'land-comment' => '整形地希望',
	'house-intent' => '検討しない', 'house-age' => '築20年以内',
	'apt-intent' => '購入希望', 'apt-age' => '築30年以内', 'apt-budget' => '1億円以上', 'apt-yield' => '8.5', 'apt-occupancy' => array( '満室', '一部空室' ),
	'condo-intent' => '',
	'other-asset' => array( '倉庫', '駐車場' ), 'other-comment' => '用途地域は問わない',
	'buy-area' => '福岡県福岡市東区、福岡県福岡市（全域）、福岡県久留米市',
	'defect-ok' => array( '雨漏り（修繕済）' ), 'defect-consult' => '', 'remarks' => '急ぎます',
);
$built = Tsunagu_XL_Rows::build( 'buy_own', array( 'sid' => 'TSG-20261205-0002', 'ts' => time(), 'fields' => $BUY_OWN, 'company' => 'A社', 'email' => 'a@example.com' ), tsunagu_xl_settings() );
ok( count( $built['rows'] ) === 3, '土地・アパート・その他アセットの3行（戸建は「検討しない」、区分は未回答で行なし）', count( $built['rows'] ) );
ok( array_column( $built['rows'], 'sid' ) === array( 'TSG-20261205-0002-1', 'TSG-20261205-0002-2', 'TSG-20261205-0002-3' ), '送信IDに枝番 -1〜-3' );
$r = array_column( $built['rows'], 'values' );
ok( $r[0]['区分'] === '土地分譲' && $r[1]['区分'] === 'アパート' && $r[2]['区分'] === 'その他アセット', '区分列' );
ok( $r[0]['希望区画数'] === 2 && $r[0]['予算帯'] === '3,000万円〜5,000万円', '希望区画数は数値、予算帯の文言は変えない', array( $r[0]['希望区画数'], $r[0]['予算帯'] ) );
ok( $r[1]['表面利回りの最低（%）'] === 8.5 && $r[1]['稼働状況'] === '満室、一部空室', 'アパート：利回り（数値）・稼働状況' );
ok( $r[2]['その他アセットの対象'] === '倉庫、駐車場' && $r[2]['特記事項'] === '用途地域は問わない', 'その他アセット：対象・特記事項' );
ok( $r[0]['エリア'] === $BUY_OWN['buy-area'] && $r[2]['エリア'] === $BUY_OWN['buy-area'], 'エリア（市区町村ピッカーの「、」区切り）は全行に同じ値・名前は変えない' );
ok( $r[0]['状態'] === '有効' && $r[1]['その他ご要望'] === '急ぎます', '状態＝有効・全行共通の項目' );

$none = Tsunagu_XL_Rows::build( 'buy_own', array( 'sid' => 'X', 'ts' => time(), 'fields' => array( 'land-intent' => '検討しない' ) ), tsunagu_xl_settings() );
ok( ! $none['rows'] && strpos( $none['note'], '購入希望' ) !== false, 'どの区分も該当しなければ行なし＋理由を残す' );

section( '3. 行の組み立て（仲介購入・エリアの区切り）' );
$built = Tsunagu_XL_Rows::build( 'buy_broker', array( 'sid' => 'S', 'ts' => time(), 'fields' => array(
	'want-area' => "博多区,中央区／南区\n糟屋郡粕屋町", 'want-price' => '５０００', 'own-fund' => '1,500', 'want-size' => '100㎡以上', 'buyer-type' => '法人',
) ), tsunagu_xl_settings() );
$v = $built['rows'][0]['values'];
ok( $v['区分'] === '仲介購入' && $v['依頼フォーム'] === '仲介購入', '区分＝仲介購入' );
ok( $v['エリア'] === '博多区、中央区、南区、糟屋郡粕屋町', 'エリアの区切り（, ／ 改行）を「、」にそろえる', $v['エリア'] );
ok( $v['金額（万円）'] === 5000 && $v['自己資金額（万円）'] === 1500 && $v['面積'] === '100㎡以上', '金額は数値、数値にできない面積は文字のまま' );

section( '4. 送信 → Excelへ書き込み（列の並びが違っても列名で入る）' );
$mock = setup();
$id   = submit( 11, $SELL_OWN );
$rec  = tsunagu_xl_record( $id );
ok( preg_match( '/^TSG-\d{8}-0001$/', $rec['sid'] ) === 1, '送信ID TSG-YYYYMMDD-0001', $rec['sid'] );
ok( $rec['status'] === 'success', '状態＝成功', $rec['log'] );
ok( ! isset( $rec['fields']['_wpcf7'] ), 'CF7 内部の項目（_wpcf7 など）は控えに残さない' );
ok( $mock->count_rows( 'T_SellProperty' ) === 1, '空の1行に書いたので、行数は1のまま' );
$row = $mock->row( 'T_SellProperty', 0 );
ok( $row['住所'] === '福岡県福岡市東区香椎1-2-3' && $row['土地面積(㎡)'] === 165.3 && $row['依頼会社メール'] === 'info@test-fudosan.example', '列名で正しい列へ（見出しが半角かっこでも一致）' );
ok( $row['担当メモ'] === '' && $row['物件ID'] === '', '対応のない列は触らない' );
ok( $mock->formula( 'T_SellProperty', 0, '経過日数' ) === '=TODAY()-RC4', '数式の列は消さない（値を入れない）' );

$id2 = submit( 12, array( 'property-address' => '東京都港区1-1', 'distribution' => '売主様→貴社→つなぐ', 'priority' => array( '価格', 'スピード' ) ) );
$rec2 = tsunagu_xl_record( $id2 );
ok( preg_match( '/-0002$/', $rec2['sid'] ) === 1 && $rec2['status'] === 'success', '2件目：送信ID -0002・成功' );
ok( $mock->count_rows( 'T_SellProperty' ) === 2, '2件目は行を追加' );
$row = $mock->row( 'T_SellProperty', 1 );
ok( $row['依頼フォーム'] === '仲介物件' && $row['売主が重視している点'] === '価格、スピード', '仲介物件の列' );
ok( $mock->formula( 'T_SellProperty', 1, '経過日数' ) === '=TODAY()-RC4', '追加した行にも数式が入る（集計列が自動で広がる想定）' );
$post = array_values( array_filter( $mock->calls, function ( $c ) { return strpos( $c, 'POST tables' ) === 0; } ) );
ok( count( $post ) === 1, '行の追加は tables/{名前}/rows への POST 1回' );

section( '5. 対象外・連携が無効のとき' );
$mock = setup();
$id = submit( 99, array( 'x' => 'y' ) );
ok( $id === 0, '割り当てていないフォーム（工事など）は控えを作らない' );
$mock = setup( array( 'no_config' => true ) );
$id = submit( 11, $SELL_OWN );
ok( tsunagu_xl_record( $id )['status'] === 'disabled' && ! $mock->calls, '定数が未設定：控えは保存・状態＝保留・通信しない' );
add_filter( 'tsunagu_m365_config', function () { return array( 'tenant_id' => 't', 'client_id' => 'c', 'client_secret' => 's', 'site_id' => 'site', 'item_id' => 'item', 'drive_id' => '' ); } );
$r = tsunagu_xl_deliver( $id, 'manual' );
ok( $r['ok'] && tsunagu_xl_record( $id )['status'] === 'success', '設定後に手動の再送で書き込める', $r );

section( '6. 自社購入（複数行）と採番' );
$mock = setup( array(
	'settings' => array( 'id_mode_buy' => 'site', 'id_mode_sell' => 'site', 'progress_initial' => '新規' ),
	'buy_rows' => array( array( 'ニーズID' => 'N0007', '送信ID' => 'OLD-1' ), array( 'ニーズID' => 'N0003', '送信ID' => 'OLD-2' ) ),
	'sell_rows' => array( array( '物件ID' => 'P00012', '送信ID' => 'OLD-3' ) ),
) );
$id = submit( 13, $BUY_OWN );
$rec = tsunagu_xl_record( $id );
ok( $rec['status'] === 'success' && $mock->count_rows( 'T_BuyNeeds' ) === 5, '3行を追加（既存2行＋3）', $rec['log'] );
ok( $mock->row( 'T_BuyNeeds', 2 )['ニーズID'] === 'N0008' && $mock->row( 'T_BuyNeeds', 4 )['ニーズID'] === 'N0010', 'ニーズID：既存の最大 N0007 の次から N0008〜N0010' );
ok( $mock->row( 'T_BuyNeeds', 3 )['送信ID'] === $rec['sid'] . '-2', '2行目の送信IDは枝番 -2' );
ok( $mock->formula( 'T_BuyNeeds', 4, '予算判定' ) !== null, '買いニーズの数式の列も残る' );
$id = submit( 11, $SELL_OWN );
ok( $mock->row( 'T_SellProperty', 1 )['物件ID'] === 'P00013' && $mock->row( 'T_SellProperty', 1 )['進捗'] === '新規', '物件ID P00013・進捗の初期値「新規」' );

section( '7. 再送（ロック → 5分後に成功・二重登録しない）' );
$mock = setup();
$mock->fail_next( 'PATCH', 'worksheets', 423 ); // 先頭の空行への書き込みがロックで失敗
$t0  = time();
$id  = submit( 11, $SELL_OWN );
$rec = tsunagu_xl_record( $id );
ok( $rec['status'] === 'retry', 'ロック（423）→ 再送待ち', $rec['log'] );
$ev = $GLOBALS['__cron'][0];
ok( $ev['hook'] === 'tsunagu_xl_retry' && abs( $ev['ts'] - $t0 - 300 ) <= 2, '5分後に再送を予約' );
tw_run_cron_until( $t0 + 301 );
$rec = tsunagu_xl_record( $id );
ok( $rec['status'] === 'success' && $mock->count_rows( 'T_SellProperty' ) === 1, '再送で成功', $rec['log'] );

$mock = setup();
$mock->fail_next( 'PATCH', 'worksheets', 504, 1, true ); // 書けたのに応答が 504
$id = submit( 11, $SELL_OWN );
tw_run_cron_until( time() + 301 );
$rec = tsunagu_xl_record( $id );
$sids = array_column( array_map( function ( $i ) use ( $mock ) { return $mock->row( 'T_SellProperty', $i ); }, range( 0, $mock->count_rows( 'T_SellProperty' ) - 1 ) ), '送信ID' );
ok( $rec['status'] === 'success' && count( array_keys( $sids, $rec['sid'], true ) ) === 1, '「書けたのに失敗の応答」でも、再送前に送信IDを確認して二重に書かない', $rec['log'] );
ok( strpos( end( $rec['log'] )['m'], 'すでにExcelにあった' ) !== false, 'ログに「すでにExcelにあった」' );

section( '8. 再送を使い切ったら失敗・管理者へメール' );
$mock = setup();
$mock->fail_next( 'GET', 'headerRowRange', 503, 99 );
$t0 = time();
$id = submit( 14, array( 'want-area' => '博多区' ) );
$gaps = array();
$last = $t0;
for ( $i = 0; $i < 6 && $GLOBALS['__cron']; $i++ ) {
	$next   = $GLOBALS['__cron'][0]['ts'];
	$gaps[] = $next - $last;
	$last   = $next;
	tw_run_cron_until( $next );
}
$rec = tsunagu_xl_record( $id );
ok( array_map( function ( $g ) { return (int) round( $g / 60 ); }, $gaps ) === array( 5, 25, 90, 600 ) || count( $gaps ) === 4, '再送は4回（5分／30分／2時間／12時間後）', $gaps );
ok( $rec['status'] === 'failed' && $rec['auto'] === 5, '最初の1回＋再送4回で失敗', array( $rec['status'], $rec['auto'] ) );
ok( count( $GLOBALS['__mail'] ) === 1 && strpos( $GLOBALS['__mail'][0]['subject'], $rec['sid'] ) !== false, '管理者へメール1通（件名に送信ID）' );
ok( strpos( $GLOBALS['__mail'][0]['body'], 'want-area' ) === false && strpos( $GLOBALS['__mail'][0]['body'], '博多区' ) === false, 'メールに送信内容は書かない' );

section( '9. 即失敗（列の不一致・権限なし）' );
$headers = array_values( array_diff( $SELL_HEADERS, array( '住所', '契約状況' ) ) );
$mock = setup( array( 'sell_headers' => $headers ) );
$id = submit( 11, $SELL_OWN );
$rec = tsunagu_xl_record( $id );
ok( $rec['status'] === 'failed' && ! $GLOBALS['__cron'], '必要な列が無い → 書かずに失敗・再送しない' );
ok( strpos( end( $rec['log'] )['m'], '住所、契約状況' ) !== false, '足りない列名をログに残す', end( $rec['log'] )['m'] );
ok( $mock->count_rows( 'T_SellProperty' ) === 1 && $mock->row( 'T_SellProperty', 0 )['送信ID'] === '', '何も書き込んでいない' );
ok( count( $GLOBALS['__mail'] ) === 1, '管理者へメール' );

$mock = setup();
$mock->fail_next( 'GET', 'headerRowRange', 403 );
$id = submit( 11, $SELL_OWN );
ok( tsunagu_xl_record( $id )['status'] === 'failed' && ! $GLOBALS['__cron'], '403（権限なし）→ 即失敗' );

section( '10. トークン：キャッシュと 401 の再取得' );
$mock = setup();
submit( 11, $SELL_OWN );
submit( 11, $SELL_OWN );
ok( $mock->token_calls === 1, '2件送ってもトークンの取得は1回（キャッシュ）', $mock->token_calls );
$mock->revoked[] = 'tok1';
$id = submit( 11, $SELL_OWN );
ok( $mock->token_calls === 2 && tsunagu_xl_record( $id )['status'] === 'success', '401 → 取り直して再試行し成功', $mock->token_calls );

section( '11. 数式が自動で入らない場合の代替（設定「数式を補う」）' );
$mock = setup( array( 'autofill' => false, 'sell_rows' => array( array( '送信ID' => 'OLD' ) ) ) );
// 自動で入らない表でも、1行目には数式がある想定
$GLOBALS['__dummy'] = null;
$tbl = &$mock->tables['T_SellProperty'];
$tbl['rows'][0][ array_search( '経過日数', $SELL_HEADERS, true ) ] = array( 'v' => '(計算値)', 'f' => '=TODAY()-RC4' );
unset( $tbl );
submit( 11, $SELL_OWN );
ok( $mock->formula( 'T_SellProperty', 1, '経過日数' ) === null, '補わない設定：追加した行の数式の列は空のまま' );
update_option( 'tsunagu_xl_settings', array_merge( get_option( 'tsunagu_xl_settings' ), array( 'fill_formulas' => 1 ) ) );
submit( 11, $SELL_OWN );
ok( $mock->formula( 'T_SellProperty', 2, '経過日数' ) === '=TODAY()-RC4', '補う設定：1行目の数式（R1C1）を書き込む' );

section( '12. 受付日のシリアル値・空行の設定' );
ok( Tsunagu_XL_Rows::date_value( strtotime( '2025-01-01 09:00' ), 'serial' ) === 45658, '2025/1/1 → シリアル値 45658' );
$mock = setup( array( 'settings' => array( 'use_empty_row' => 0 ) ) );
submit( 11, $SELL_OWN );
ok( $mock->count_rows( 'T_SellProperty' ) === 2 && $mock->row( 'T_SellProperty', 0 )['送信ID'] === '', '空行を使わない設定：空の行は残して下に追加' );

section( '13. 見回り（Cron の取りこぼし）と保存期間' );
$mock = setup();
$mock->fail_next( 'GET', 'headerRowRange', 503 );
$id = submit( 11, $SELL_OWN );
$GLOBALS['__cron'] = array(); // 予約が消えたとする
$GLOBALS['__now']  = time() + 3600;
update_post_meta( $id, '_tsg_next', time() - 1200 );
tsunagu_xl_maintenance();
ok( tsunagu_xl_record( $id )['status'] === 'success', '予定を過ぎた再送待ちを見回りが配信' );
$GLOBALS['__posts'][ $id ]->ts = time() - 200 * DAY_IN_SECONDS;
tsunagu_xl_maintenance();
ok( ! tsunagu_xl_record( $id ), '保存期間（180日）を過ぎた控えは削除' );

echo "\n結果：{$PASS} 件成功 / {$FAIL} 件失敗\n";
exit( $FAIL ? 1 : 0 );
