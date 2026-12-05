<?php
/**
 * つなぐ依頼ページ テーマ functions
 */
if ( ! defined( 'ABSPATH' ) ) exit;

define( 'TSUNAGU_VER', '1.6.1' );

require_once get_theme_file_path( 'inc/helpers.php' );
require_once get_theme_file_path( 'inc/defaults.php' );
require_once get_theme_file_path( 'inc/acf-fields.php' );
require_once get_theme_file_path( 'inc/ads.php' );
require_once get_theme_file_path( 'inc/integrations/integrations.php' );

/* テーマ基本設定 */
add_action( 'after_setup_theme', function () {
	add_theme_support( 'title-tag' );
	add_theme_support( 'post-thumbnails' );
	add_theme_support( 'automatic-feed-links' );
	add_theme_support( 'html5', array( 'search-form', 'gallery', 'caption', 'style', 'script' ) );
} );

/* CSS / JS / フォント読み込み */
add_action( 'wp_enqueue_scripts', function () {
	wp_enqueue_style(
		'tsunagu-fonts',
		'https://fonts.googleapis.com/css2?family=Noto+Sans+JP:wght@400;500;700;900&display=swap',
		array(),
		null
	);
	wp_enqueue_style( 'tsunagu-main', tsunagu_asset( 'css/style.css' ), array(), TSUNAGU_VER );
	wp_enqueue_script( 'tsunagu-main', tsunagu_asset( 'js/main.js' ), array(), TSUNAGU_VER, true );
} );

/* ログインページに body クラスを付与 */
add_filter( 'body_class', function ( $classes ) {
	if ( is_page_template( 'template-login.php' ) ) {
		$classes[] = 'login-page';
	}
	return $classes;
} );

/* 会員（記事編集権限のないユーザー＝購買者など）にはフロントの WP管理バーを非表示。
   管理者・編集者には従来どおり表示。 */
add_filter( 'show_admin_bar', function ( $show ) {
	if ( ! current_user_can( 'edit_posts' ) ) {
		return false;
	}
	return $show;
} );

/* =========================================================================
   会員限定アクセス：未ログインの訪問者はログインページへリダイレクト
   ========================================================================= */
add_action( 'template_redirect', function () {
	if ( is_user_logged_in() ) return;

	// ログインページ自身は除外
	if ( is_page_template( 'template-login.php' ) ) return;

	// 管理画面・ログイン・REST・AJAX・XML/robots などは除外
	$uri = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/';
	$allow = array( 'wp-login.php', 'wp-register.php', '/wp-admin', '/wp-json', 'admin-ajax.php', 'wp-cron.php', '.xml', 'robots.txt', 'favicon.ico' );
	foreach ( $allow as $a ) {
		if ( strpos( $uri, $a ) !== false ) return;
	}

	$login  = tsunagu_login_page_url();
	$target = add_query_arg( 'redirect_to', rawurlencode( home_url( $uri ) ), $login );
	wp_safe_redirect( $target );
	exit;
}, 1 );

/* ログアウト後は全ユーザー共通でログインページへ */
add_action( 'wp_logout', function () {
	wp_safe_redirect( add_query_arg( 'loggedout', 'true', tsunagu_login_page_url() ) );
	exit;
}, 1 );

/* wp_logout_url() の戻り先もログインページに統一 */
add_filter( 'logout_url', function ( $logout_url ) {
	$url = remove_query_arg( 'redirect_to', $logout_url );
	return add_query_arg( 'redirect_to', rawurlencode( tsunagu_login_page_url() ), $url );
}, 10, 1 );

/* ログイン失敗時、カスタムログインページへエラー付きで戻す */
add_action( 'wp_login_failed', function ( $username ) {
	$referrer = wp_get_referer();
	if ( $referrer && strpos( $referrer, 'wp-login.php' ) === false && strpos( $referrer, 'wp-admin' ) === false ) {
		wp_safe_redirect( add_query_arg( 'login', 'failed', tsunagu_login_page_url() ) );
		exit;
	}
}, 10, 1 );

/* CF7：フォーム内の利用規約リンク <a href="#terms"> を、フォームページのACF「利用規約（PDF / URL）」に差し替える */
add_filter( 'wpcf7_form_elements', function ( $html ) {
	if ( strpos( $html, '#terms' ) === false || ! function_exists( 'get_field' ) ) return $html;
	$page_id = get_queried_object_id();
	if ( ! $page_id ) return $html;
	$url = tsunagu_extract_file_url( get_field( 'form_terms_file', $page_id ) );
	if ( $url === '' ) $url = (string) get_field( 'form_terms_url', $page_id );
	if ( $url === '' ) return $html;
	return str_replace( array( 'href="#terms"', "href='#terms'" ), 'href="' . esc_url( $url ) . '"', $html );
} );

/* CF7：入力チェックの追加
   ・選んだ内容で隠れた欄（<div class="cf7-if">）の必須チェックを外す。隠れた欄の名前は JS が _cf7_hidden_fields（カンマ区切り）で送ってくる
   ・class:cf7-must を付けた欄（隠れることのある同意欄など）は、表示中なら必須として確認する
   ・class:cf7-area（市区町村を選ぶ欄）は、選んだ数が上限（既定5、class:cf7-max-3 などで変更）を超えていないか確認する */
add_filter( 'wpcf7_validate', function ( $result, $tags ) {
	if ( ! class_exists( 'WPCF7_Validation' ) ) return $result;
	$hidden = array();
	if ( isset( $_POST['_cf7_hidden_fields'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		$hidden = array_filter( array_map( 'trim', explode( ',', sanitize_text_field( wp_unslash( $_POST['_cf7_hidden_fields'] ) ) ) ) ); // phpcs:ignore
	}
	$by_name = array();
	$must    = array();
	$over    = array();
	foreach ( (array) $tags as $tag ) {
		if ( empty( $tag->name ) ) continue;
		if ( ! isset( $by_name[ $tag->name ] ) ) $by_name[ $tag->name ] = $tag;
		if ( in_array( $tag->name, $hidden, true ) ) continue;
		$cls = ' ' . (string) $tag->get_class_option() . ' ';
		if ( strpos( $cls, ' cf7-must ' ) !== false && empty( $_POST[ $tag->name ] ) ) { // phpcs:ignore
			$must[] = $tag;
		}
		if ( strpos( $cls, ' cf7-area ' ) !== false ) {
			$max = preg_match( '/ cf7-max-(\d+) /', $cls, $mm ) ? (int) $mm[1] : 5;
			$val = isset( $_POST[ $tag->name ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $tag->name ] ) ) : ''; // phpcs:ignore
			$num = count( array_filter( array_map( 'trim', preg_split( '/[、,]/u', $val ) ) ) );
			if ( $num > $max ) $over[] = array( $tag, $max );
		}
	}
	if ( ! $hidden && ! $must && ! $over ) return $result;

	$new = new WPCF7_Validation();
	foreach ( $result->get_invalid_fields() as $name => $field ) {
		if ( in_array( $name, $hidden, true ) ) continue;
		$new->invalidate( isset( $by_name[ $name ] ) ? $by_name[ $name ] : $name, isset( $field['reason'] ) ? $field['reason'] : '' );
	}
	foreach ( $must as $tag ) {
		if ( $new->is_valid( $tag->name ) ) $new->invalidate( $tag, 'チェックを入れてください。' );
	}
	foreach ( $over as $o ) {
		if ( $new->is_valid( $o[0]->name ) ) $new->invalidate( $o[0], '選べるのは' . $o[1] . 'つまでです。' );
	}
	return $new;
}, 20, 2 );

/* CF7メール：[if 項目名=値] … [/if] で囲んだ行は、その値を選んだときだけ残す（題名・本文） */
add_filter( 'wpcf7_mail_components', function ( $components ) {
	if ( ! class_exists( 'WPCF7_Submission' ) ) return $components;
	$sub = WPCF7_Submission::get_instance();
	if ( ! $sub ) return $components;
	foreach ( array( 'subject', 'body' ) as $key ) {
		if ( empty( $components[ $key ] ) || strpos( $components[ $key ], '[if ' ) === false ) continue;
		$components[ $key ] = preg_replace_callback(
			'/^[ \t]*\[if[ \t]+([A-Za-z0-9_-]+)[ \t]*=[ \t]*([^\]\r\n]+?)[ \t]*\][ \t]*\R(.*?)^[ \t]*\[\/if\][ \t]*(?:\R|\z)/msu',
			function ( $m ) use ( $sub ) {
				$vals = array_map( 'trim', (array) $sub->get_posted_data( $m[1] ) );
				return in_array( trim( $m[2] ), $vals, true ) ? $m[3] : '';
			},
			$components[ $key ]
		);
	}
	return $components;
}, 10, 1 );

/* ACF 未導入時に管理画面で案内 */
add_action( 'admin_notices', function () {
	if ( ! class_exists( 'ACF' ) ) {
		echo '<div class="notice notice-warning"><p><strong>つなぐテーマ：</strong> プラグイン「Advanced Custom Fields（ACF）」を有効化すると、各種文言・リンク・PDF・ポップアップ・TOPICを管理画面から編集できます。未導入でも初期内容で表示されます。</p></div>';
	}
} );
