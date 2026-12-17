<?php
/**
 * Microsoft Graph の呼び出し（クライアント資格情報フロー）
 *
 * ・接続情報は wp-config.php の定数から読む（tsunagu_m365_config()）。テーマやDBに秘密情報は書かない。
 * ・アクセストークンは transient に約50分キャッシュ。401 のときは取り直して1回だけ再試行する。
 * ・通信部分（transport）は差し替えられる：フィルター tsunagu_m365_transport に
 *   function( $method, $url, array $headers, $body ) { return [ 'code' => 200, 'body' => '…' ]; } を渡すと、
 *   実際の通信の代わりにそれが呼ばれる（接続なしのテスト用）。
 */
if ( ! defined( 'ABSPATH' ) ) exit;

/** Graph 呼び出しの失敗。retryable＝時間をおけば直る見込みがある（ロック・混雑・一時障害・通信断） */
class Tsunagu_Graph_Error extends Exception {
	public $retryable;
	public $http;
	public $kind;
	public function __construct( $message, $retryable, $http = 0, $kind = '' ) {
		parent::__construct( $message );
		$this->retryable = (bool) $retryable;
		$this->http      = (int) $http;
		$this->kind      = (string) $kind;
	}
}

/**
 * wp-config.php の定数 → 接続情報。1つでも欠けていれば null（連携は無効）
 * 必須：TSUNAGU_M365_TENANT_ID / CLIENT_ID / CLIENT_SECRET / SITE_ID / ITEM_ID
 * 任意：TSUNAGU_M365_DRIVE_ID（ファイルがサイトの既定ではないドキュメントライブラリにある場合）
 *       TSUNAGU_M365_SECRET_EXPIRES（シークレットの有効期限 YYYY-MM-DD。30日前から管理画面で警告）
 */
function tsunagu_m365_config() {
	$keys = array( 'tenant_id' => 'TENANT_ID', 'client_id' => 'CLIENT_ID', 'client_secret' => 'CLIENT_SECRET', 'site_id' => 'SITE_ID', 'item_id' => 'ITEM_ID' );
	$cfg  = array();
	foreach ( $keys as $k => $c ) {
		$name = 'TSUNAGU_M365_' . $c;
		$cfg[ $k ] = defined( $name ) ? trim( (string) constant( $name ) ) : '';
	}
	$cfg['drive_id'] = defined( 'TSUNAGU_M365_DRIVE_ID' ) ? trim( (string) TSUNAGU_M365_DRIVE_ID ) : '';
	$cfg = apply_filters( 'tsunagu_m365_config', $cfg );
	foreach ( array_keys( $keys ) as $k ) {
		if ( empty( $cfg[ $k ] ) ) return null;
	}
	return $cfg;
}

/** 未設定の定数名の一覧（管理画面の表示用） */
function tsunagu_m365_missing_constants() {
	$out = array();
	foreach ( array( 'TENANT_ID', 'CLIENT_ID', 'CLIENT_SECRET', 'SITE_ID', 'ITEM_ID' ) as $c ) {
		$name = 'TSUNAGU_M365_' . $c;
		if ( ! defined( $name ) || trim( (string) constant( $name ) ) === '' ) $out[] = $name;
	}
	return $out;
}

class Tsunagu_Graph {
	const BASE  = 'https://graph.microsoft.com/v1.0';
	const LOGIN = 'https://login.microsoftonline.com/';

	private $cfg;
	private $transport;

	public function __construct( array $cfg, $transport = null ) {
		$this->cfg       = $cfg;
		$this->transport = is_callable( $transport ) ? $transport : array( __CLASS__, 'wp_transport' );
	}

	/** 実際の通信（WordPress の HTTP API） */
	public static function wp_transport( $method, $url, array $headers, $body ) {
		$res = wp_remote_request( $url, array(
			'method'  => $method,
			'headers' => $headers,
			'body'    => $body,
			'timeout' => 10,
		) );
		if ( is_wp_error( $res ) ) return $res;
		return array(
			'code' => (int) wp_remote_retrieve_response_code( $res ),
			'body' => (string) wp_remote_retrieve_body( $res ),
		);
	}

	private function call( $method, $url, array $headers, $body ) {
		$res = call_user_func( $this->transport, $method, $url, $headers, $body );
		if ( is_wp_error( $res ) ) {
			throw new Tsunagu_Graph_Error( '通信できませんでした（' . $res->get_error_message() . '）', true, 0, 'network' );
		}
		return array( 'code' => (int) $res['code'], 'data' => json_decode( (string) $res['body'], true ) );
	}

	/** ID に使えない文字があれば設定ミスとして止める（URL に埋め込むため） */
	private function id( $key ) {
		$v = (string) $this->cfg[ $key ];
		if ( ! preg_match( '/^[A-Za-z0-9!._,\-]+$/', $v ) ) {
			throw new Tsunagu_Graph_Error( '接続情報（' . strtoupper( $key ) . '）の形式が正しくありません。', false, 0, 'config' );
		}
		return $v;
	}

	/** 管理表ファイルの URL。ドライブIDがあってもサイト経由で指定する（Sites.Selected の許可をサイト単位で判定させるため） */
	public function item_url() {
		$drive = ! empty( $this->cfg['drive_id'] )
			? '/drives/' . $this->id( 'drive_id' )
			: '/drive';
		return self::BASE . '/sites/' . $this->id( 'site_id' ) . $drive . '/items/' . $this->id( 'item_id' );
	}

	public function workbook_url( $path ) {
		return $this->item_url() . '/workbook/' . ltrim( $path, '/' );
	}

	/** ファイルの情報（名前など）を読む。Excel の機能を使わないので、サイトへの許可だけを確かめられる */
	public function file_info() {
		return $this->send( 'GET', $this->item_url() . '?$select=id,name,webUrl', null );
	}

	private function token_key() {
		return 'tsunagu_m365_token_' . md5( $this->cfg['tenant_id'] . '|' . $this->cfg['client_id'] );
	}

	/** アクセストークン（transient に約50分キャッシュ） */
	public function token( $force = false ) {
		$key = $this->token_key();
		if ( ! $force ) {
			$cached = get_transient( $key );
			if ( is_string( $cached ) && $cached !== '' ) return $cached;
		}
		$tenant = $this->id( 'tenant_id' );
		$r = $this->call( 'POST', self::LOGIN . $tenant . '/oauth2/v2.0/token', array( 'Content-Type' => 'application/x-www-form-urlencoded' ), http_build_query( array(
			'client_id'     => $this->cfg['client_id'],
			'client_secret' => $this->cfg['client_secret'],
			'scope'         => 'https://graph.microsoft.com/.default',
			'grant_type'    => 'client_credentials',
		), '', '&' ) );
		if ( $r['code'] === 200 && ! empty( $r['data']['access_token'] ) ) {
			$ttl = isset( $r['data']['expires_in'] ) ? (int) $r['data']['expires_in'] - 300 : 3000;
			set_transient( $key, $r['data']['access_token'], max( 60, min( 3000, $ttl ) ) );
			return $r['data']['access_token'];
		}
		$retry = ( $r['code'] === 429 || $r['code'] >= 500 );
		$desc  = isset( $r['data']['error_description'] ) ? strtok( (string) $r['data']['error_description'], "\r\n" ) : '';
		$err   = isset( $r['data']['error'] ) ? (string) $r['data']['error'] : 'HTTP ' . $r['code'];
		throw new Tsunagu_Graph_Error( 'アクセストークンを取得できませんでした（' . $err . ( $desc !== '' ? '：' . mb_substr( $desc, 0, 200 ) : '' ) . '）', $retry, $r['code'], $retry ? 'http' : 'auth' );
	}

	public function forget_token() {
		delete_transient( $this->token_key() );
	}

	/**
	 * ブックへのリクエスト。$path は workbook/ 以下（例：tables/T_SellProperty/headerRowRange）
	 * 成功なら応答（配列）、失敗なら Tsunagu_Graph_Error
	 */
	public function request( $method, $path, $body = null, array $query = array() ) {
		$url = $this->workbook_url( $path );
		if ( $query ) {
			$q = array();
			foreach ( $query as $k => $v ) $q[] = $k . '=' . rawurlencode( $v );
			$url .= '?' . implode( '&', $q );
		}
		return $this->send( $method, $url, $body );
	}

	/** 送信（401 ならトークンを取り直して1回だけ再試行） */
	private function send( $method, $url, $body ) {
		for ( $try = 0; $try < 2; $try++ ) {
			$headers = array( 'Authorization' => 'Bearer ' . $this->token( $try > 0 ), 'Accept' => 'application/json' );
			$payload = null;
			if ( $body !== null ) {
				$headers['Content-Type'] = 'application/json';
				$payload = wp_json_encode( $body );
			}
			$r = $this->call( $method, $url, $headers, $payload );
			if ( $r['code'] === 401 && $try === 0 ) continue; // トークン切れ → 取り直して1回だけ再試行
			if ( $r['code'] >= 200 && $r['code'] < 300 ) return is_array( $r['data'] ) ? $r['data'] : array();
			throw self::error_from( $r['code'], $r['data'] );
		}
		throw new Tsunagu_Graph_Error( '認証に失敗しました（トークンを取り直しても 401）。アプリの権限設定を確認してください。', false, 401, 'auth' );
	}

	/** HTTP 応答 → エラー。ロック（423・409）・混雑（429）・一時障害（5xx）は再送対象、それ以外は即失敗 */
	public static function error_from( $code, $data ) {
		$gcode = isset( $data['error']['code'] ) ? (string) $data['error']['code'] : '';
		$gmsg  = isset( $data['error']['message'] ) ? (string) $data['error']['message'] : '';
		$retry = in_array( (int) $code, array( 408, 409, 423, 429, 500, 502, 503, 504 ), true );
		$kind  = $retry ? 'temporary' : ( in_array( (int) $code, array( 401, 403 ), true ) ? 'auth' : ( (int) $code === 404 ? 'not_found' : 'http' ) );
		$hint  = '';
		if ( (int) $code === 423 || (int) $code === 409 ) $hint = 'ファイルが使用中（ロック）の可能性があります。';
		elseif ( (int) $code === 403 ) $hint = 'アプリにこのサイト／ファイルへの書き込み権限がない可能性があります。';
		elseif ( (int) $code === 404 ) $hint = 'サイト・ファイル・テーブル・シートの指定が見つかりません。';
		$text = 'Graph がエラーを返しました（HTTP ' . (int) $code . ( $gcode !== '' ? ' ' . $gcode : '' ) . '）';
		if ( $gmsg !== '' ) $text .= '：' . mb_substr( $gmsg, 0, 200 );
		if ( $hint !== '' ) $text .= ' ' . $hint;
		return new Tsunagu_Graph_Error( $text, $retry, $code, $kind );
	}
}
