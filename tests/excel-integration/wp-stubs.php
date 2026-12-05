<?php
/**
 * テスト用：WordPress の関数を最小限まねる（メモリ上で動く）
 * テーマの inc/integrations を WordPress なしで動かすためのもの。本番では使わない。
 */
define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
date_default_timezone_set( 'Asia/Tokyo' );

class WP_Error {
	private $m;
	public function __construct( $code = '', $message = '' ) { $this->m = $message; }
	public function get_error_message() { return $this->m; }
}

function tw_reset() {
	$GLOBALS['__options']   = array();
	$GLOBALS['__transient'] = array();
	$GLOBALS['__posts']     = array();
	$GLOBALS['__meta']      = array();
	$GLOBALS['__cron']      = array();
	$GLOBALS['__mail']      = array();
	if ( ! isset( $GLOBALS['__actions'] ) ) $GLOBALS['__actions'] = array(); // テーマ読み込み時に登録された処理は残す
	if ( ! isset( $GLOBALS['__filters'] ) ) $GLOBALS['__filters'] = array();
	unset( $GLOBALS['__filters']['tsunagu_m365_transport'], $GLOBALS['__filters']['tsunagu_m365_config'] );
	$GLOBALS['__now']       = null;
	$GLOBALS['__user']      = (object) array( 'ID' => 7, 'display_name' => '株式会社テスト不動産', 'user_email' => 'info@test-fudosan.example' );
	$GLOBALS['tsunagu_xl_queue'] = array();
}
tw_reset();

/* 時刻（テストで進められるように） */
function tw_time() { return $GLOBALS['__now'] !== null ? $GLOBALS['__now'] : time(); }

/* フック */
function add_action( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['__actions'][ $hook ][] = $cb; return true; }
function has_action( $hook, $cb = false ) { return ! empty( $GLOBALS['__actions'][ $hook ] ) && ( $cb === false || in_array( $cb, $GLOBALS['__actions'][ $hook ], true ) ); }
function do_action( $hook, ...$args ) { foreach ( isset( $GLOBALS['__actions'][ $hook ] ) ? $GLOBALS['__actions'][ $hook ] : array() as $cb ) call_user_func_array( $cb, $args ); }
function add_filter( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['__filters'][ $hook ][] = $cb; return true; }
function remove_all_filters( $hook ) { unset( $GLOBALS['__filters'][ $hook ] ); }
function apply_filters( $hook, $value, ...$args ) {
	foreach ( isset( $GLOBALS['__filters'][ $hook ] ) ? $GLOBALS['__filters'][ $hook ] : array() as $cb ) $value = call_user_func_array( $cb, array_merge( array( $value ), $args ) );
	return $value;
}

/* オプション・transient */
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['__options'] ) ? $GLOBALS['__options'][ $k ] : $d; }
function update_option( $k, $v, $autoload = null ) { $GLOBALS['__options'][ $k ] = $v; return true; }
function add_option( $k, $v = '', $dep = '', $autoload = 'yes' ) { if ( array_key_exists( $k, $GLOBALS['__options'] ) ) return false; $GLOBALS['__options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['__options'][ $k ] ); return true; }
function get_transient( $k ) { return isset( $GLOBALS['__transient'][ $k ] ) ? $GLOBALS['__transient'][ $k ] : false; }
function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['__transient'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['__transient'][ $k ] ); return true; }
function wp_cache_delete( $k, $g = '' ) { return true; }

/* 文字・その他 */
function wp_json_encode( $v ) { return json_encode( $v ); }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function wp_slash( $v ) { return $v; }
function wp_unslash( $v ) { return $v; }
function wp_basename( $p ) { $p = str_replace( '\\', '/', $p ); $i = strrpos( $p, '/' ); return $i === false ? $p : substr( $p, $i + 1 ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function is_email( $s ) { return (bool) filter_var( $s, FILTER_VALIDATE_EMAIL ); }
function get_bloginfo( $k ) { return 'つなぐ'; }
function admin_url( $p = '' ) { return 'https://example.com/wp-admin/' . $p; }
function wp_date( $fmt, $ts = null ) { return date( $fmt, $ts === null ? tw_time() : $ts ); }
function register_post_type( $t, $a = array() ) {}
function is_admin() { return false; }
function wp_get_current_user() { return $GLOBALS['__user']; }
function wp_mail( $to, $subject, $body ) { $GLOBALS['__mail'][] = compact( 'to', 'subject', 'body' ); return true; }
function wp_remote_request() { throw new Exception( 'テストで実際の通信をしようとしました' ); }

/* 投稿・メタ */
function wp_insert_post( $a, $wp_error = false ) {
	$id = count( $GLOBALS['__posts'] ) + 101;
	$GLOBALS['__posts'][ $id ] = (object) array( 'ID' => $id, 'post_type' => $a['post_type'], 'post_title' => $a['post_title'], 'post_status' => $a['post_status'], 'ts' => tw_time() );
	return $id;
}
function get_post( $id ) { return isset( $GLOBALS['__posts'][ $id ] ) ? $GLOBALS['__posts'][ $id ] : null; }
function wp_delete_post( $id, $force = false ) { unset( $GLOBALS['__posts'][ $id ], $GLOBALS['__meta'][ $id ] ); return true; }
function update_post_meta( $id, $k, $v ) { $GLOBALS['__meta'][ $id ][ $k ] = $v; return true; }
function get_post_meta( $id, $k, $single = false ) { return isset( $GLOBALS['__meta'][ $id ][ $k ] ) ? $GLOBALS['__meta'][ $id ][ $k ] : ''; }
function delete_post_meta( $id, $k ) { unset( $GLOBALS['__meta'][ $id ][ $k ] ); return true; }
function get_posts( $a ) {
	$out = array();
	foreach ( $GLOBALS['__posts'] as $id => $p ) {
		if ( $p->post_type !== $a['post_type'] ) continue;
		if ( ! empty( $a['meta_query'] ) ) {
			$ok = true;
			foreach ( $a['meta_query'] as $k => $q ) {
				if ( $k === 'relation' ) continue;
				$v = get_post_meta( $id, $q['key'], true );
				if ( $q['compare'] === 'IN' && ! in_array( $v, $q['value'], true ) ) $ok = false;
				if ( $q['compare'] === '<=' && ! ( $v !== '' && (int) $v <= (int) $q['value'] ) ) $ok = false;
			}
			if ( ! $ok ) continue;
		}
		if ( ! empty( $a['date_query'] ) ) {
			$before = strtotime( $a['date_query'][0]['before'], tw_time() );
			if ( $p->ts >= $before ) continue;
		}
		$out[] = $id;
	}
	return $out;
}

/* Cron */
function wp_schedule_single_event( $ts, $hook, $args = array() ) { $GLOBALS['__cron'][] = array( 'ts' => $ts, 'hook' => $hook, 'args' => $args ); return true; }
function wp_schedule_event( $ts, $rec, $hook, $args = array() ) { return true; }
function wp_next_scheduled( $hook, $args = array() ) {
	foreach ( $GLOBALS['__cron'] as $e ) if ( $e['hook'] === $hook && $e['args'] == $args ) return $e['ts'];
	return false;
}
function wp_clear_scheduled_hook( $hook, $args = array() ) {
	$GLOBALS['__cron'] = array_values( array_filter( $GLOBALS['__cron'], function ( $e ) use ( $hook, $args ) { return ! ( $e['hook'] === $hook && $e['args'] == $args ); } ) );
	return true;
}
/** 予定時刻を過ぎた Cron を実行（時刻を $ts まで進める） */
function tw_run_cron_until( $ts ) {
	$GLOBALS['__now'] = $ts;
	$due = array_values( array_filter( $GLOBALS['__cron'], function ( $e ) use ( $ts ) { return $e['ts'] <= $ts; } ) );
	$GLOBALS['__cron'] = array_values( array_filter( $GLOBALS['__cron'], function ( $e ) use ( $ts ) { return $e['ts'] > $ts; } ) );
	foreach ( $due as $e ) do_action( $e['hook'], ...$e['args'] );
	return count( $due );
}

/* $wpdb（送信IDの連番で使う SQL だけ） */
class TW_DB {
	public $options = 'wp_options';
	public function prepare( $sql, ...$args ) {
		foreach ( $args as $a ) $sql = preg_replace( '/%s/', "'" . addslashes( $a ) . "'", $sql, 1 );
		return $sql;
	}
	public function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
	public function query( $sql ) {
		if ( preg_match( "/SET option_value = option_value \\+ 1 WHERE option_name = '([^']+)'/", $sql, $m ) ) {
			$GLOBALS['__options'][ $m[1] ] = (string) ( (int) get_option( $m[1], 0 ) + 1 );
		}
		return 1;
	}
	public function get_var( $sql ) {
		if ( preg_match( "/WHERE option_name = '([^']+)'/", $sql, $m ) ) return get_option( $m[1], null );
		return null;
	}
}
$GLOBALS['wpdb'] = new TW_DB();

/* CF7 のまね */
class TW_Form {
	public $i; public $t;
	public function __construct( $id, $title ) { $this->i = $id; $this->t = $title; }
	public function id() { return $this->i; }
	public function title() { return $this->t; }
}
class TW_Submission {
	public $data; public $files;
	public function __construct( $data, $files = array() ) { $this->data = $data; $this->files = $files; }
	public function get_posted_data() { return $this->data; }
	public function uploaded_files() { return $this->files; }
}
