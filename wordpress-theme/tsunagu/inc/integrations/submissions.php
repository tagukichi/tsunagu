<?php
/**
 * フォーム送信の控え・配信・再送
 *
 * ・対象フォーム（管理画面「フォーム連携 → 設定」で割り当てた4つ）の送信を、非公開の投稿タイプに1件ずつ保存する。
 * ・保存したあと、応答を返してから（shutdown）Excelへ書き込む。失敗してもフォーム送信・メールには影響しない。
 * ・失敗したら WP-Cron で 5分／30分／2時間／12時間後に再送。使い切ったら管理者へメール。
 *   ロック（423・409）・混雑（429）・一時障害（5xx）・通信断は再送、列の不一致・認証や設定の誤りは即失敗。
 * ・1時間ごとの見回りで、Cron の取りこぼしを拾い、保存期間を過ぎた控えを削除する。
 */
if ( ! defined( 'ABSPATH' ) ) exit;

define( 'TSUNAGU_XL_CPT', 'tsg_submission' );

/* ---------- 設定 ---------- */

function tsunagu_xl_default_settings() {
	return array(
		'forms'              => array( 'sell_own' => 0, 'sell_broker' => 0, 'buy_own' => 0, 'buy_broker' => 0 ),
		'id_mode_sell'       => 'blank',   // 物件ID：site＝サイトが採番（既存の最大＋1）／blank＝空欄
		'id_mode_buy'        => 'blank',   // ニーズID：同上
		'progress_initial'   => '',        // 売り物件台帳「進捗」の初期値（空欄なら触らない）
		'gross_yield_column' => '現状利回り', // gross-yield の書き込み先の列名
		'date_format'        => 'text',    // 受付日：text＝「2026/12/05」／serial＝日付シリアル値
		'use_empty_row'      => 1,         // テーブルが空の1行だけなら、その行に書く
		'fill_formulas'      => 0,         // 追加した行に、1行目の数式を書き込む（数式が自動で入らない場合の代替）
		'notify_email'       => '',        // 失敗の通知先（空ならサイト管理者のメール）
		'retention_days'     => 180,       // 控えの保存期間（日）。0 なら削除しない
	);
}

function tsunagu_xl_settings() {
	$d = tsunagu_xl_default_settings();
	$s = get_option( 'tsunagu_xl_settings', array() );
	if ( ! is_array( $s ) ) $s = array();
	$out          = array_merge( $d, $s );
	$out['forms'] = array_merge( $d['forms'], ( isset( $s['forms'] ) && is_array( $s['forms'] ) ) ? $s['forms'] : array() );
	return $out;
}

/** CF7 のフォームID → 対応表のキー（sell_own など）。割り当てが無ければ '' */
function tsunagu_xl_form_key( $form_id ) {
	$form_id = (int) $form_id;
	if ( $form_id <= 0 ) return '';
	foreach ( tsunagu_xl_settings()['forms'] as $key => $id ) {
		if ( (int) $id === $form_id ) return $key;
	}
	return '';
}

function tsunagu_xl_retry_delays() {
	return apply_filters( 'tsunagu_xl_retry_delays', array( 5 * MINUTE_IN_SECONDS, 30 * MINUTE_IN_SECONDS, 2 * HOUR_IN_SECONDS, 12 * HOUR_IN_SECONDS ) );
}

function tsunagu_xl_status_labels() {
	return array(
		'pending'  => '配信待ち',
		'success'  => '成功',
		'retry'    => '再送待ち',
		'failed'   => '失敗',
		'skipped'  => '対象の行なし',
		'disabled' => '保留（連携未設定）',
	);
}

function tsunagu_xl_graph( array $cfg ) {
	return new Tsunagu_Graph( $cfg, apply_filters( 'tsunagu_m365_transport', null ) );
}

/* ---------- 投稿タイプ（控え） ---------- */

add_action( 'init', function () {
	register_post_type( TSUNAGU_XL_CPT, array(
		'label'               => 'フォーム送信',
		'public'              => false,
		'show_ui'             => false,
		'show_in_rest'        => false,
		'publicly_queryable'  => false,
		'exclude_from_search' => true,
		'rewrite'             => false,
		'query_var'           => false,
		'can_export'          => false,
		'supports'            => array( 'title' ),
	) );
} );

/** 送信ID：TSG-YYYYMMDD-連番（日ごとに 0001 から） */
function tsunagu_xl_next_sid( $ts ) {
	global $wpdb;
	$date = wp_date( 'Ymd', $ts );
	$key  = 'tsunagu_xl_seq_' . $date;
	add_option( $key, '0', '', 'no' );
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value + 1 WHERE option_name = %s", $key ) );
	$n = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
	wp_cache_delete( $key, 'options' );
	return sprintf( 'TSG-%s-%04d', $date, max( 1, $n ) );
}

function tsunagu_xl_record( $post_id ) {
	$post = get_post( $post_id );
	if ( ! $post || $post->post_type !== TSUNAGU_XL_CPT ) return null;
	$payload = get_post_meta( $post->ID, '_tsg_payload', true );
	$log     = get_post_meta( $post->ID, '_tsg_log', true );
	return array(
		'post_id'    => (int) $post->ID,
		'sid'        => (string) get_post_meta( $post->ID, '_tsg_sid', true ),
		'ts'         => (int) get_post_meta( $post->ID, '_tsg_ts', true ),
		'form_key'   => (string) get_post_meta( $post->ID, '_tsg_form_key', true ),
		'form_id'    => (int) get_post_meta( $post->ID, '_tsg_form_id', true ),
		'form_title' => (string) get_post_meta( $post->ID, '_tsg_form_title', true ),
		'company'    => (string) get_post_meta( $post->ID, '_tsg_company', true ),
		'email'      => (string) get_post_meta( $post->ID, '_tsg_email', true ),
		'fields'     => ( is_array( $payload ) && isset( $payload['fields'] ) ) ? (array) $payload['fields'] : array(),
		'files'      => ( is_array( $payload ) && isset( $payload['files'] ) ) ? (array) $payload['files'] : array(),
		'status'     => (string) get_post_meta( $post->ID, '_tsg_status', true ),
		'attempts'   => (int) get_post_meta( $post->ID, '_tsg_attempts', true ),
		'auto'       => (int) get_post_meta( $post->ID, '_tsg_auto', true ),
		'next'       => (int) get_post_meta( $post->ID, '_tsg_next', true ),
		'log'        => is_array( $log ) ? $log : array(),
	);
}

/** 配信ログ（エラー内容のみ。送信内容は書かない）。直近30件 */
function tsunagu_xl_log( $post_id, $result, $message ) {
	$log = get_post_meta( $post_id, '_tsg_log', true );
	if ( ! is_array( $log ) ) $log = array();
	$log[] = array( 't' => time(), 'r' => $result, 'm' => $message );
	if ( count( $log ) > 30 ) $log = array_slice( $log, -30 );
	update_post_meta( $post_id, '_tsg_log', wp_slash( $log ) );
}

function tsunagu_xl_set_status( $post_id, $status, $next = 0 ) {
	update_post_meta( $post_id, '_tsg_status', $status );
	if ( $next > 0 ) update_post_meta( $post_id, '_tsg_next', (int) $next );
	else delete_post_meta( $post_id, '_tsg_next' );
}

/* ---------- 1) 送信の控え（CF7 の送信フック） ---------- */

add_action( 'wpcf7_before_send_mail', 'tsunagu_xl_capture', 20, 3 );

function tsunagu_xl_capture( $contact_form, $abort = null, $submission = null ) {
	try {
		if ( ! is_object( $contact_form ) || ! method_exists( $contact_form, 'id' ) ) return;
		$key = tsunagu_xl_form_key( $contact_form->id() );
		if ( $key === '' ) return;
		if ( ! $submission && class_exists( 'WPCF7_Submission' ) ) $submission = WPCF7_Submission::get_instance();
		if ( ! $submission ) return;

		$fields = (array) $submission->get_posted_data();
		foreach ( array_keys( $fields ) as $k ) {
			if ( strpos( (string) $k, '_' ) === 0 ) unset( $fields[ $k ] ); // CF7 内部の項目
		}
		$files = array();
		if ( method_exists( $submission, 'uploaded_files' ) ) {
			foreach ( (array) $submission->uploaded_files() as $field => $paths ) {
				foreach ( (array) $paths as $path ) $files[ $field ][] = wp_basename( (string) $path );
			}
		}

		$user    = wp_get_current_user();
		$ts      = time();
		$sid     = tsunagu_xl_next_sid( $ts );
		$post_id = wp_insert_post( array(
			'post_type'   => TSUNAGU_XL_CPT,
			'post_status' => 'private',
			'post_title'  => $sid,
			'post_author' => (int) $user->ID,
		), true );
		if ( is_wp_error( $post_id ) || ! $post_id ) return;

		update_post_meta( $post_id, '_tsg_sid', $sid );
		update_post_meta( $post_id, '_tsg_ts', $ts );
		update_post_meta( $post_id, '_tsg_form_key', $key );
		update_post_meta( $post_id, '_tsg_form_id', (int) $contact_form->id() );
		update_post_meta( $post_id, '_tsg_form_title', wp_slash( (string) $contact_form->title() ) );
		update_post_meta( $post_id, '_tsg_company', wp_slash( (string) $user->display_name ) );
		update_post_meta( $post_id, '_tsg_email', wp_slash( (string) $user->user_email ) );
		update_post_meta( $post_id, '_tsg_payload', wp_slash( array( 'fields' => $fields, 'files' => $files ) ) );
		update_post_meta( $post_id, '_tsg_attempts', 0 );
		update_post_meta( $post_id, '_tsg_auto', 0 );
		// 最初の配信が途中で止まっても、見回り（1時間ごと）が拾えるよう予定時刻を入れておく
		tsunagu_xl_set_status( $post_id, 'pending', $ts + 5 * MINUTE_IN_SECONDS );
		tsunagu_xl_log( $post_id, 'info', '受け付けました（' . $sid . '）' );

		$GLOBALS['tsunagu_xl_queue'][] = (int) $post_id;
		if ( ! has_action( 'shutdown', 'tsunagu_xl_run_queue' ) ) add_action( 'shutdown', 'tsunagu_xl_run_queue', 20 );
	} catch ( Throwable $e ) {
		error_log( '[tsunagu] フォーム送信の控えを保存できませんでした：' . $e->getMessage() );
	}
}

/** 応答を返したあとで配信する（PHP-FPM / LiteSpeed なら利用者を待たせない） */
function tsunagu_xl_run_queue() {
	$ids = isset( $GLOBALS['tsunagu_xl_queue'] ) ? array_unique( (array) $GLOBALS['tsunagu_xl_queue'] ) : array();
	$GLOBALS['tsunagu_xl_queue'] = array();
	if ( ! $ids ) return;
	if ( function_exists( 'fastcgi_finish_request' ) ) {
		fastcgi_finish_request();
	} elseif ( function_exists( 'litespeed_finish_request' ) ) {
		litespeed_finish_request();
	}
	ignore_user_abort( true );
	foreach ( $ids as $id ) {
		try {
			tsunagu_xl_deliver( $id, 'auto' );
		} catch ( Throwable $e ) {
			error_log( '[tsunagu] Excel配信で予期しないエラー：' . $e->getMessage() );
		}
	}
}

/* ---------- 2) 配信 ---------- */

/**
 * 控え1件を Excel へ書き込む。$mode：auto＝送信直後／retry＝自動の再送／manual＝管理画面の再送
 * 返り値 [ 'ok' => bool, 'message' => 文字 ]
 */
function tsunagu_xl_deliver( $post_id, $mode = 'auto' ) {
	$post_id = (int) $post_id;
	$lock    = 'tsunagu_xl_lock_' . $post_id;
	if ( get_transient( $lock ) ) return array( 'ok' => false, 'message' => 'ほかの処理がこの送信を配信中です。少し待ってから確認してください。' );
	set_transient( $lock, 1, 2 * MINUTE_IN_SECONDS );
	try {
		return tsunagu_xl_deliver_now( $post_id, $mode );
	} catch ( Throwable $e ) {
		tsunagu_xl_set_status( $post_id, 'failed' );
		tsunagu_xl_log( $post_id, 'fail', '予期しないエラー：' . $e->getMessage() );
		if ( $mode !== 'manual' ) tsunagu_xl_notify( $post_id, '予期しないエラー：' . $e->getMessage() );
		return array( 'ok' => false, 'message' => '予期しないエラー：' . $e->getMessage() );
	} finally {
		delete_transient( $lock );
	}
}

function tsunagu_xl_deliver_now( $post_id, $mode ) {
	$rec = tsunagu_xl_record( $post_id );
	if ( ! $rec ) return array( 'ok' => false, 'message' => '控えが見つかりません。' );
	if ( $rec['status'] === 'success' && $mode !== 'manual' ) return array( 'ok' => true, 'message' => '書き込み済みです。' );

	$cfg = tsunagu_m365_config();
	if ( ! $cfg ) {
		tsunagu_xl_set_status( $post_id, 'disabled' );
		$msg = '接続情報（wp-config.php の定数）が未設定のため、Excelへは書き込んでいません。設定後に「再送」で書き込めます。';
		tsunagu_xl_log( $post_id, 'hold', $msg );
		return array( 'ok' => false, 'message' => $msg );
	}

	$s     = tsunagu_xl_settings();
	$map   = tsunagu_xl_map();
	$built = Tsunagu_XL_Rows::build( $rec['form_key'], $rec, $s, $map );
	if ( ! $built['rows'] ) {
		tsunagu_xl_set_status( $post_id, 'skipped' );
		tsunagu_xl_log( $post_id, 'skip', $built['note'] !== '' ? $built['note'] : '書き込む行がありません。' );
		return array( 'ok' => true, 'message' => $built['note'] );
	}

	$attempts = $rec['attempts'] + 1;
	$auto     = $rec['auto'] + ( $mode === 'manual' ? 0 : 1 );
	update_post_meta( $post_id, '_tsg_attempts', $attempts );
	update_post_meta( $post_id, '_tsg_auto', $auto );
	$t = $map['tables'][ $built['table'] ];

	try {
		$writer = new Tsunagu_XL_Writer( tsunagu_xl_graph( $cfg ), $t['table'] );
		$res    = $writer->write( $built['rows'], array(
			'required'      => $built['required'],
			'sid_column'    => $t['sid_column'],
			'dedupe'        => ( $attempts > 1 || $mode === 'manual' ),
			'id_mode'       => $s[ 'id_mode_' . $built['table'] ],
			'id_column'     => $t['id_column'],
			'id_prefix'     => $t['id_prefix'],
			'id_digits'     => $t['id_digits'],
			'use_empty_row' => ! empty( $s['use_empty_row'] ),
			'fill_formulas' => ! empty( $s['fill_formulas'] ),
		) );
		wp_clear_scheduled_hook( 'tsunagu_xl_retry', array( $post_id ) );
		tsunagu_xl_set_status( $post_id, 'success' );
		update_option( 'tsunagu_xl_last_success', time(), false );

		$parts = array();
		if ( $res['written'] ) $parts[] = $res['written'] . '行を書き込みました（' . implode( '、', $res['ids'] ) . '）';
		if ( $res['skipped'] ) $parts[] = $res['skipped'] . '行はすでにExcelにあったため書きませんでした';
		if ( ! empty( $res['assigned'] ) ) $parts[] = '採番：' . implode( '、', $res['assigned'] );
		if ( ! empty( $res['used_empty_row'] ) ) $parts[] = '先頭の空行に書き込みました';
		if ( ! empty( $res['note'] ) ) $parts[] = $res['note'];
		$msg = implode( '。', $parts ) . '。';
		tsunagu_xl_log( $post_id, 'ok', $msg );
		return array( 'ok' => true, 'message' => $msg );
	} catch ( Tsunagu_Graph_Error $e ) {
		$msg = $e->getMessage();
		if ( ! $e->retryable ) {
			wp_clear_scheduled_hook( 'tsunagu_xl_retry', array( $post_id ) );
			tsunagu_xl_set_status( $post_id, 'failed' );
			tsunagu_xl_log( $post_id, 'fail', $msg . '（再送しても直らない内容のため、自動の再送はしません）' );
			if ( $mode !== 'manual' ) tsunagu_xl_notify( $post_id, $msg );
			return array( 'ok' => false, 'message' => $msg );
		}
		$delays = tsunagu_xl_retry_delays();
		$idx    = max( 0, $auto - 1 ); // 自動の再送を何回使ったか
		if ( $idx < count( $delays ) ) {
			$next = time() + (int) $delays[ $idx ];
			wp_clear_scheduled_hook( 'tsunagu_xl_retry', array( $post_id ) );
			wp_schedule_single_event( $next, 'tsunagu_xl_retry', array( $post_id ) );
			tsunagu_xl_set_status( $post_id, 'retry', $next );
			tsunagu_xl_log( $post_id, 'retry', $msg . '（' . wp_date( 'n/j H:i', $next ) . ' に再送します）' );
			return array( 'ok' => false, 'message' => $msg . '（' . wp_date( 'n/j H:i', $next ) . ' に自動で再送します）' );
		}
		tsunagu_xl_set_status( $post_id, 'failed' );
		tsunagu_xl_log( $post_id, 'fail', $msg . '（自動の再送をすべて使いました）' );
		if ( $mode !== 'manual' ) tsunagu_xl_notify( $post_id, $msg . '（自動の再送をすべて使いました）' );
		return array( 'ok' => false, 'message' => $msg );
	}
}

add_action( 'tsunagu_xl_retry', function ( $post_id ) {
	tsunagu_xl_deliver( (int) $post_id, 'retry' );
} );

/* ---------- 3) 失敗の通知 ---------- */

function tsunagu_xl_notify( $post_id, $error ) {
	$rec = tsunagu_xl_record( $post_id );
	if ( ! $rec ) return;
	$s  = tsunagu_xl_settings();
	$to = is_email( $s['notify_email'] ) ? $s['notify_email'] : get_option( 'admin_email' );
	if ( ! $to ) return;
	$map   = tsunagu_xl_map();
	$label = isset( $map['forms'][ $rec['form_key'] ]['label'] ) ? $map['forms'][ $rec['form_key'] ]['label'] : $rec['form_title'];
	$body  = "依頼フォームの送信内容を、Excel（SharePoint）へ自動入力できませんでした。\n"
		. "フォーム送信とメール通知は完了しています。管理画面から内容を確認し、必要なら「再送」してください。\n\n"
		. '送信ID　：' . $rec['sid'] . "\n"
		. 'フォーム：' . $label . "\n"
		. '会社名　：' . $rec['company'] . "\n"
		. '受付日時：' . wp_date( 'Y/m/d H:i', $rec['ts'] ) . "\n"
		. '試行回数：' . $rec['attempts'] . "\n"
		. 'エラー　：' . $error . "\n\n"
		. '管理画面：' . admin_url( 'admin.php?page=tsunagu-xl&view=' . $post_id ) . "\n";
	wp_mail( $to, '【' . get_bloginfo( 'name' ) . '】Excelへの自動入力に失敗しました（' . $rec['sid'] . '）', $body );
}

/* ---------- 4) 見回り（1時間ごと） ---------- */

add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'tsunagu_xl_maintenance' ) ) {
		wp_schedule_event( time() + 10 * MINUTE_IN_SECONDS, 'hourly', 'tsunagu_xl_maintenance' );
	}
} );

add_action( 'tsunagu_xl_maintenance', 'tsunagu_xl_maintenance' );

function tsunagu_xl_maintenance() {
	global $wpdb;
	// Cron の取りこぼし：予定時刻を10分以上過ぎた「配信待ち・再送待ち」を配信する
	if ( tsunagu_m365_config() ) {
		$ids = get_posts( array(
			'post_type'   => TSUNAGU_XL_CPT,
			'post_status' => 'private',
			'numberposts' => 10,
			'fields'      => 'ids',
			'meta_query'  => array(
				'relation' => 'AND',
				array( 'key' => '_tsg_status', 'value' => array( 'pending', 'retry' ), 'compare' => 'IN' ),
				array( 'key' => '_tsg_next', 'value' => time() - 10 * MINUTE_IN_SECONDS, 'compare' => '<=', 'type' => 'NUMERIC' ),
			),
		) );
		foreach ( $ids as $id ) tsunagu_xl_deliver( (int) $id, 'retry' );
	}
	// 保存期間を過ぎた控えを削除（個人情報を含むため）
	$days = (int) tsunagu_xl_settings()['retention_days'];
	if ( $days > 0 ) {
		$old = get_posts( array(
			'post_type'   => TSUNAGU_XL_CPT,
			'post_status' => 'private',
			'numberposts' => 50,
			'fields'      => 'ids',
			'date_query'  => array( array( 'before' => $days . ' days ago' ) ),
		) );
		foreach ( $old as $id ) {
			wp_clear_scheduled_hook( 'tsunagu_xl_retry', array( (int) $id ) );
			wp_delete_post( (int) $id, true );
		}
	}
	// 送信IDの連番の古い記録
	$wpdb->query( $wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name < %s",
		$wpdb->esc_like( 'tsunagu_xl_seq_' ) . '%',
		'tsunagu_xl_seq_' . wp_date( 'Ymd', time() - 3 * DAY_IN_SECONDS )
	) );
}

/* ---------- 5) 接続テスト（読み取りのみ。書き込みはしない） ---------- */

function tsunagu_xl_connection_test() {
	$cfg = tsunagu_m365_config();
	if ( ! $cfg ) {
		return array( 'ok' => false, 'time' => time(), 'lines' => array( array( 'ng', '接続情報が未設定です：' . implode( '、', tsunagu_m365_missing_constants() ) ) ) );
	}
	$graph = tsunagu_xl_graph( $cfg );
	$lines = array();
	$ok    = true;
	try {
		$graph->forget_token();
		$tok     = $graph->token( true );
		$lines[] = array( 'ok', 'アクセストークンを取得できました（テナント・クライアントID・シークレットは正しい）。' );
		// トークンに入っている権限（roles）を表示する。トークンそのものは表示しない。
		$parts  = explode( '.', (string) $tok );
		$claims = isset( $parts[1] ) ? json_decode( base64_decode( strtr( $parts[1], '-_', '+/' ) ), true ) : null;
		if ( is_array( $claims ) ) {
			$roles = isset( $claims['roles'] ) && is_array( $claims['roles'] ) ? $claims['roles'] : array();
			$appid = isset( $claims['appid'] ) ? (string) $claims['appid'] : '';
			if ( in_array( 'Sites.Selected', $roles, true ) ) {
				$lines[] = array( 'ok', 'アプリの権限：' . implode( '、', $roles ) . '（管理者の同意は済んでいる）。アプリのクライアントID：' . $appid );
			} else {
				$lines[] = array( 'ng', 'アプリの権限に Sites.Selected がありません（今ある権限：' . ( $roles ? implode( '、', $roles ) : 'なし' ) . '）。Entra の「API のアクセス許可」で、Microsoft Graph の「アプリケーションの許可」の Sites.Selected を追加し、管理者の同意を与えてください（手順C）。アプリのクライアントID：' . $appid );
			}
		}
	} catch ( Tsunagu_Graph_Error $e ) {
		return array( 'ok' => false, 'time' => time(), 'lines' => array( array( 'ng', $e->getMessage() ) ) );
	}
	// ファイルそのものが見えるか（Excel の機能を使わない読み取り）。ここが通って表だけ失敗するなら、
	// サイトへの許可は有効で、Excel の操作がアプリ専用の権限では断られている。
	$file_ok = false;
	try {
		$f       = $graph->file_info();
		$file_ok = true;
		$lines[] = array( 'ok', 'ファイル「' . ( isset( $f['name'] ) ? $f['name'] : '?' ) . '」を見られました（サイトへの許可・サイトID・ドライブID・ファイルIDは正しい）。' );
	} catch ( Tsunagu_Graph_Error $e ) {
		$ok      = false;
		$lines[] = array( 'ng', 'ファイルを見られません：' . $e->getMessage() . ' サイトへの書き込み許可（手順D）と、サイトID・ドライブID・ファイルIDを確認してください。' );
	}
	$table_auth_ng = false;
	$s   = tsunagu_xl_settings();
	$map = tsunagu_xl_map();
	foreach ( $map['tables'] as $tkey => $t ) {
		try {
			$info = ( new Tsunagu_XL_Writer( $graph, $t['table'] ) )->inspect();
			$fx   = array();
			foreach ( $info['formula_cols'] as $i ) $fx[] = isset( $info['headers'][ $i ] ) ? $info['headers'][ $i ] : '?';
			$lines[] = array( 'ok', 'テーブル「' . $t['table'] . '」（シート「' . $info['addr']['sheet'] . '」）を読めました：列 ' . count( $info['headers'] ) . '、データ ' . $info['count'] . ' 行'
				. ( $info['first_empty'] ? '（空の1行だけ）' : '' )
				. '。数式の列：' . ( $fx ? implode( '、', $fx ) : 'なし（1行目に数式が見つかりません）' ) );
			if ( $info['addr']['sheet'] !== $t['sheet'] ) {
				$lines[] = array( 'warn', 'シート名が想定（' . $t['sheet'] . '）と違います。書き込みはテーブル名で行うので、動作には影響しません。' );
			}
			foreach ( $map['forms'] as $fkey => $form ) {
				if ( $form['table'] !== $tkey ) continue;
				$missing = Tsunagu_XL_Writer::missing_columns( $info['headers'], Tsunagu_XL_Rows::required_columns( $fkey, $s, $map ) );
				if ( $missing ) {
					$ok      = false;
					$lines[] = array( 'ng', '「' . $form['label'] . '」に必要な列がありません：' . implode( '、', $missing ) );
				} else {
					$lines[] = array( 'ok', '「' . $form['label'] . '」に必要な列はすべてあります。' );
				}
				if ( (int) $s['forms'][ $fkey ] <= 0 ) {
					$lines[] = array( 'warn', '「' . $form['label'] . '」に CF7 のフォームが割り当てられていません（設定タブ）。' );
				}
			}
		} catch ( Tsunagu_Graph_Error $e ) {
			$ok      = false;
			$lines[] = array( 'ng', 'テーブル「' . $t['table'] . '」：' . $e->getMessage() );
			if ( in_array( (int) $e->http, array( 401, 403 ), true ) ) $table_auth_ng = true;
		}
	}
	if ( $file_ok && $table_auth_ng ) {
		$lines[] = array( 'warn', 'ファイルは見えるのに、Excel の表の読み取りだけ権限エラーになっています。アプリ専用の権限では Excel を操作できない可能性が高いです（連携専用アカウント方式への切り替えを検討）。' );
	}
	return array( 'ok' => $ok, 'time' => time(), 'lines' => $lines );
}
