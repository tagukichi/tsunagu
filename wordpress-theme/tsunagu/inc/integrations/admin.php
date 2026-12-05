<?php
/**
 * 管理画面「フォーム連携」：送信の一覧・詳細・手動再送／設定（フォームの割り当て等）／接続テスト
 */
if ( ! defined( 'ABSPATH' ) ) exit;

define( 'TSUNAGU_XL_PAGE', 'tsunagu-xl' );

add_action( 'admin_menu', function () {
	add_menu_page( 'フォーム連携', 'フォーム連携', 'manage_options', TSUNAGU_XL_PAGE, 'tsunagu_xl_admin_page', 'dashicons-media-spreadsheet', 27 );
} );

function tsunagu_xl_admin_url( array $args = array() ) {
	return add_query_arg( $args, admin_url( 'admin.php?page=' . TSUNAGU_XL_PAGE ) );
}

function tsunagu_xl_flash( $type = null, $message = null ) {
	$key = 'tsunagu_xl_flash_' . get_current_user_id();
	if ( $type !== null ) {
		set_transient( $key, array( 'type' => $type, 'message' => $message ), 5 * MINUTE_IN_SECONDS );
		return null;
	}
	$f = get_transient( $key );
	delete_transient( $key );
	return $f;
}

function tsunagu_xl_form_label( $key, $fallback = '' ) {
	$map = tsunagu_xl_map();
	return isset( $map['forms'][ $key ]['label'] ) ? $map['forms'][ $key ]['label'] : ( $fallback !== '' ? $fallback : $key );
}

/* ---------- 操作（admin-post） ---------- */

add_action( 'admin_post_tsunagu_xl_resend', function () {
	$id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
	if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'tsunagu_xl_resend_' . $id ) ) wp_die( '権限がありません。' );
	$r = tsunagu_xl_deliver( $id, 'manual' );
	tsunagu_xl_flash( $r['ok'] ? 'success' : 'error', ( $r['ok'] ? '再送しました：' : '再送できませんでした：' ) . $r['message'] );
	$back = isset( $_POST['back'] ) && $_POST['back'] === 'view' ? array( 'view' => $id ) : array();
	wp_safe_redirect( tsunagu_xl_admin_url( $back ) );
	exit;
} );

add_action( 'admin_post_tsunagu_xl_test', function () {
	if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'tsunagu_xl_test' ) ) wp_die( '権限がありません。' );
	set_transient( 'tsunagu_xl_test_' . get_current_user_id(), tsunagu_xl_connection_test(), 10 * MINUTE_IN_SECONDS );
	wp_safe_redirect( tsunagu_xl_admin_url( array( 'tab' => 'connection' ) ) );
	exit;
} );

add_action( 'admin_post_tsunagu_xl_save', function () {
	if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'tsunagu_xl_save' ) ) wp_die( '権限がありません。' );
	$in  = isset( $_POST['xl'] ) && is_array( $_POST['xl'] ) ? wp_unslash( $_POST['xl'] ) : array();
	$d   = tsunagu_xl_default_settings();
	$out = $d;
	foreach ( array_keys( $d['forms'] ) as $k ) {
		$out['forms'][ $k ] = isset( $in['forms'][ $k ] ) ? absint( $in['forms'][ $k ] ) : 0;
	}
	$out['id_mode_sell']       = ( isset( $in['id_mode_sell'] ) && $in['id_mode_sell'] === 'site' ) ? 'site' : 'blank';
	$out['id_mode_buy']        = ( isset( $in['id_mode_buy'] ) && $in['id_mode_buy'] === 'site' ) ? 'site' : 'blank';
	$out['progress_initial']   = isset( $in['progress_initial'] ) ? sanitize_text_field( $in['progress_initial'] ) : '';
	$out['gross_yield_column'] = isset( $in['gross_yield_column'] ) ? sanitize_text_field( $in['gross_yield_column'] ) : $d['gross_yield_column'];
	$out['date_format']        = ( isset( $in['date_format'] ) && $in['date_format'] === 'serial' ) ? 'serial' : 'text';
	$out['use_empty_row']      = empty( $in['use_empty_row'] ) ? 0 : 1;
	$out['fill_formulas']      = empty( $in['fill_formulas'] ) ? 0 : 1;
	$out['notify_email']       = isset( $in['notify_email'] ) && is_email( trim( $in['notify_email'] ) ) ? sanitize_email( $in['notify_email'] ) : '';
	$out['retention_days']     = isset( $in['retention_days'] ) ? min( 3650, absint( $in['retention_days'] ) ) : $d['retention_days'];

	// 同じ CF7 フォームを2つに割り当てていないか
	$used = array_filter( $out['forms'] );
	if ( count( $used ) !== count( array_unique( $used ) ) ) {
		tsunagu_xl_flash( 'error', '同じ CF7 フォームを2つの依頼に割り当てています。保存していません。' );
	} else {
		update_option( 'tsunagu_xl_settings', $out, false );
		tsunagu_xl_flash( 'success', '設定を保存しました。' );
	}
	wp_safe_redirect( tsunagu_xl_admin_url( array( 'tab' => 'settings' ) ) );
	exit;
} );

/* ---------- 画面 ---------- */

function tsunagu_xl_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) return;
	$tab  = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'list';
	$view = isset( $_GET['view'] ) ? absint( $_GET['view'] ) : 0;
	?>
	<div class="wrap tsg-xl">
		<h1>フォーム連携（Excel）</h1>
		<style>
			.tsg-xl .tsg-badge { display:inline-block; padding:2px 9px; border-radius:10px; font-size:12px; font-weight:600; background:#f0f0f1; color:#50575e; white-space:nowrap; }
			.tsg-xl .tsg-success { background:#e7f5ea; color:#1e6b32; }
			.tsg-xl .tsg-retry, .tsg-xl .tsg-pending { background:#fff4d6; color:#7a5a00; }
			.tsg-xl .tsg-failed { background:#fce8e8; color:#a12020; }
			.tsg-xl .tsg-disabled { background:#eef1f6; color:#3d4b63; }
			.tsg-xl .tsg-lines li { margin:.35em 0; }
			.tsg-xl .tsg-ok::before { content:'✓ '; color:#1e6b32; font-weight:700; }
			.tsg-xl .tsg-ng::before { content:'✕ '; color:#a12020; font-weight:700; }
			.tsg-xl .tsg-warn::before { content:'！ '; color:#996800; font-weight:700; }
			.tsg-xl table.tsg-kv th { width:220px; text-align:left; vertical-align:top; }
			.tsg-xl .tsg-pre { white-space:pre-wrap; word-break:break-word; }
			.tsg-xl .tsg-inline { display:inline; margin:0; }
			.tsg-xl .tsg-muted { color:#646970; }
		</style>
		<?php tsunagu_xl_admin_notices(); ?>
		<nav class="nav-tab-wrapper">
			<a href="<?php echo esc_url( tsunagu_xl_admin_url() ); ?>" class="nav-tab<?php echo ( $tab === 'list' || $view ) ? ' nav-tab-active' : ''; ?>">送信一覧</a>
			<a href="<?php echo esc_url( tsunagu_xl_admin_url( array( 'tab' => 'settings' ) ) ); ?>" class="nav-tab<?php echo ( $tab === 'settings' && ! $view ) ? ' nav-tab-active' : ''; ?>">設定</a>
			<a href="<?php echo esc_url( tsunagu_xl_admin_url( array( 'tab' => 'connection' ) ) ); ?>" class="nav-tab<?php echo ( $tab === 'connection' && ! $view ) ? ' nav-tab-active' : ''; ?>">接続</a>
		</nav>
		<?php
		if ( $view )                      tsunagu_xl_admin_detail( $view );
		elseif ( $tab === 'settings' )    tsunagu_xl_admin_settings();
		elseif ( $tab === 'connection' )  tsunagu_xl_admin_connection();
		else                              tsunagu_xl_admin_list();
		?>
	</div>
	<?php
}

function tsunagu_xl_admin_notices() {
	$flash = tsunagu_xl_flash();
	if ( $flash ) {
		printf( '<div class="notice notice-%s"><p>%s</p></div>', $flash['type'] === 'success' ? 'success' : 'error', esc_html( $flash['message'] ) );
	}
	$missing = tsunagu_m365_missing_constants();
	if ( $missing && ! tsunagu_m365_config() ) {
		echo '<div class="notice notice-warning"><p><strong>Excel連携は無効です。</strong> wp-config.php に次の定数を設定すると有効になります：<code>' . implode( '</code> <code>', array_map( 'esc_html', $missing ) ) . '</code><br>'
			. '無効のあいだもサイト・フォーム・メールは通常どおり動きます。割り当てたフォームの送信は控えとして保存され、設定後に「再送」で書き込めます。</p></div>';
	}
	if ( defined( 'TSUNAGU_M365_SECRET_EXPIRES' ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) TSUNAGU_M365_SECRET_EXPIRES ) ) {
		$days = (int) floor( ( strtotime( TSUNAGU_M365_SECRET_EXPIRES . ' 23:59:59' ) - time() ) / DAY_IN_SECONDS );
		if ( $days < 0 ) {
			echo '<div class="notice notice-error"><p>クライアントシークレットの有効期限（' . esc_html( TSUNAGU_M365_SECRET_EXPIRES ) . '）が切れています。新しいシークレットを発行して wp-config.php を差し替えてください。</p></div>';
		} elseif ( $days <= 30 ) {
			echo '<div class="notice notice-warning"><p>クライアントシークレットの有効期限（' . esc_html( TSUNAGU_M365_SECRET_EXPIRES ) . '）まであと ' . (int) $days . ' 日です。期限までに新しいシークレットを発行し、wp-config.php を差し替えてください。</p></div>';
		}
	}
	$forms = tsunagu_xl_settings()['forms'];
	if ( ! array_filter( $forms ) ) {
		echo '<div class="notice notice-info"><p>まだフォームが割り当てられていません。「設定」タブで、4つの依頼フォームそれぞれに CF7 のフォームを選んでください。</p></div>';
	}
}

function tsunagu_xl_status_badge( $status, $next = 0 ) {
	$labels = tsunagu_xl_status_labels();
	$label  = isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	$extra  = ( $status === 'retry' && $next ) ? '（' . wp_date( 'n/j H:i', $next ) . '）' : '';
	return '<span class="tsg-badge tsg-' . esc_attr( $status ) . '">' . esc_html( $label . $extra ) . '</span>';
}

function tsunagu_xl_resend_button( $post_id, $back = '' ) {
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="tsg-inline">
		<input type="hidden" name="action" value="tsunagu_xl_resend">
		<input type="hidden" name="post_id" value="<?php echo (int) $post_id; ?>">
		<input type="hidden" name="back" value="<?php echo esc_attr( $back ); ?>">
		<?php wp_nonce_field( 'tsunagu_xl_resend_' . (int) $post_id ); ?>
		<button type="submit" class="button button-small">再送</button>
	</form>
	<?php
}

function tsunagu_xl_count( $status ) {
	$q = new WP_Query( array(
		'post_type'      => TSUNAGU_XL_CPT,
		'post_status'    => 'private',
		'fields'         => 'ids',
		'posts_per_page' => 1,
		'no_found_rows'  => false,
		'meta_key'       => '_tsg_status',
		'meta_value'     => $status,
	) );
	return (int) $q->found_posts;
}

function tsunagu_xl_admin_list() {
	$status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '';
	$paged  = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 );
	$labels = tsunagu_xl_status_labels();
	$args   = array(
		'post_type'      => TSUNAGU_XL_CPT,
		'post_status'    => 'private',
		'posts_per_page' => 30,
		'paged'          => $paged,
		'orderby'        => 'date',
		'order'          => 'DESC',
	);
	if ( $status !== '' && isset( $labels[ $status ] ) ) {
		$args['meta_key']   = '_tsg_status';
		$args['meta_value'] = $status;
	}
	$q    = new WP_Query( $args );
	$last = (int) get_option( 'tsunagu_xl_last_success', 0 );
	$undelivered = tsunagu_xl_count( 'retry' ) + tsunagu_xl_count( 'failed' ) + tsunagu_xl_count( 'disabled' ) + tsunagu_xl_count( 'pending' );
	?>
	<p>未配信（配信待ち・再送待ち・失敗・保留）：<strong><?php echo (int) $undelivered; ?> 件</strong>　／　最後に書き込めた日時：<?php echo $last ? esc_html( wp_date( 'Y/m/d H:i', $last ) ) : '—'; ?></p>
	<ul class="subsubsub">
		<li><a href="<?php echo esc_url( tsunagu_xl_admin_url() ); ?>"<?php echo $status === '' ? ' class="current"' : ''; ?>>すべて</a> |</li>
		<?php $i = 0; foreach ( $labels as $key => $label ) : $i++; ?>
			<li><a href="<?php echo esc_url( tsunagu_xl_admin_url( array( 'status' => $key ) ) ); ?>"<?php echo $status === $key ? ' class="current"' : ''; ?>><?php echo esc_html( $label ); ?> <span class="count">(<?php echo (int) tsunagu_xl_count( $key ); ?>)</span></a><?php echo $i < count( $labels ) ? ' |' : ''; ?></li>
		<?php endforeach; ?>
	</ul>
	<table class="widefat striped" style="clear:both">
		<thead><tr><th>受付日時</th><th>送信ID</th><th>フォーム</th><th>会社名</th><th>状態</th><th>試行</th><th>操作</th></tr></thead>
		<tbody>
		<?php if ( ! $q->have_posts() ) : ?>
			<tr><td colspan="7">送信はまだありません。</td></tr>
		<?php else : foreach ( $q->posts as $p ) : $r = tsunagu_xl_record( $p->ID ); if ( ! $r ) continue; ?>
			<tr>
				<td><?php echo esc_html( wp_date( 'Y/m/d H:i', $r['ts'] ) ); ?></td>
				<td><a href="<?php echo esc_url( tsunagu_xl_admin_url( array( 'view' => $r['post_id'] ) ) ); ?>"><?php echo esc_html( $r['sid'] ); ?></a></td>
				<td><?php echo esc_html( tsunagu_xl_form_label( $r['form_key'], $r['form_title'] ) ); ?></td>
				<td><?php echo esc_html( $r['company'] ); ?></td>
				<td><?php echo tsunagu_xl_status_badge( $r['status'], $r['next'] ); // phpcs:ignore ?></td>
				<td><?php echo (int) $r['attempts']; ?></td>
				<td>
					<a class="button button-small" href="<?php echo esc_url( tsunagu_xl_admin_url( array( 'view' => $r['post_id'] ) ) ); ?>">詳細</a>
					<?php if ( ! in_array( $r['status'], array( 'success', 'skipped' ), true ) ) tsunagu_xl_resend_button( $r['post_id'] ); ?>
				</td>
			</tr>
		<?php endforeach; endif; ?>
		</tbody>
	</table>
	<?php
	if ( $q->max_num_pages > 1 ) {
		echo '<p>' . paginate_links( array( // phpcs:ignore
			'base'    => add_query_arg( 'paged', '%#%' ),
			'format'  => '',
			'current' => $paged,
			'total'   => $q->max_num_pages,
		) ) . '</p>';
	}
}

function tsunagu_xl_admin_value( $v ) {
	if ( is_array( $v ) ) $v = Tsunagu_XL_Rows::text( $v );
	if ( $v === null ) return '<span class="tsg-muted">（触らない）</span>';
	if ( $v === '' ) return '<span class="tsg-muted">（空欄）</span>';
	return '<span class="tsg-pre">' . esc_html( is_bool( $v ) ? ( $v ? 'TRUE' : 'FALSE' ) : (string) $v ) . '</span>' . ( is_int( $v ) || is_float( $v ) ? ' <span class="tsg-muted">（数値）</span>' : '' );
}

function tsunagu_xl_admin_detail( $post_id ) {
	$r = tsunagu_xl_record( $post_id );
	if ( ! $r ) {
		echo '<p>控えが見つかりません。</p>';
		return;
	}
	$s     = tsunagu_xl_settings();
	$map   = tsunagu_xl_map();
	$built = Tsunagu_XL_Rows::build( $r['form_key'], $r, $s, $map );
	$t     = isset( $map['tables'][ $built['table'] ] ) ? $map['tables'][ $built['table'] ] : null;
	?>
	<p><a href="<?php echo esc_url( tsunagu_xl_admin_url() ); ?>">← 一覧へ戻る</a></p>
	<h2><?php echo esc_html( $r['sid'] ); ?>　<?php echo tsunagu_xl_status_badge( $r['status'], $r['next'] ); // phpcs:ignore ?></h2>
	<table class="widefat tsg-kv">
		<tr><th>受付日時</th><td><?php echo esc_html( wp_date( 'Y/m/d H:i:s', $r['ts'] ) ); ?></td></tr>
		<tr><th>フォーム</th><td><?php echo esc_html( tsunagu_xl_form_label( $r['form_key'] ) . '（CF7：' . $r['form_title'] . ' / ID ' . $r['form_id'] . '）' ); ?></td></tr>
		<tr><th>会社名（表示名）</th><td><?php echo esc_html( $r['company'] ); ?></td></tr>
		<tr><th>メール</th><td><?php echo esc_html( $r['email'] ); ?></td></tr>
		<tr><th>試行回数</th><td><?php echo (int) $r['attempts']; ?>（うち自動 <?php echo (int) $r['auto']; ?>）</td></tr>
		<?php if ( $t ) : ?><tr><th>書き込み先</th><td><?php echo esc_html( 'テーブル「' . $t['table'] . '」（シート「' . $t['sheet'] . '」）' ); ?></td></tr><?php endif; ?>
	</table>
	<p><?php tsunagu_xl_resend_button( $r['post_id'], 'view' ); ?> <span class="tsg-muted">再送前にExcelの送信ID列を確認するので、すでに書き込まれた行は二重に書きません。</span></p>

	<h3>配信ログ</h3>
	<table class="widefat striped">
		<thead><tr><th style="width:140px">日時</th><th style="width:80px">結果</th><th>内容</th></tr></thead>
		<tbody>
		<?php foreach ( array_reverse( $r['log'] ) as $l ) : ?>
			<tr><td><?php echo esc_html( wp_date( 'Y/m/d H:i:s', (int) $l['t'] ) ); ?></td><td><?php echo esc_html( $l['r'] ); ?></td><td class="tsg-pre"><?php echo esc_html( $l['m'] ); ?></td></tr>
		<?php endforeach; ?>
		</tbody>
	</table>

	<h3>Excelに書き込む内容（今の設定で組み立てた場合）</h3>
	<?php if ( ! $built['rows'] ) : ?>
		<p><?php echo esc_html( $built['note'] ); ?></p>
	<?php else : foreach ( $built['rows'] as $i => $row ) : ?>
		<h4><?php echo esc_html( ( count( $built['rows'] ) > 1 ? ( $i + 1 ) . '行目：' : '' ) . $row['sid'] ); ?></h4>
		<table class="widefat striped tsg-kv">
			<?php foreach ( $row['values'] as $col => $val ) : ?>
				<tr><th><?php echo esc_html( $col ); ?></th><td><?php echo tsunagu_xl_admin_value( $val ); // phpcs:ignore ?></td></tr>
			<?php endforeach; ?>
			<?php if ( $t && $s[ 'id_mode_' . $built['table'] ] === 'site' ) : ?>
				<tr><th><?php echo esc_html( $t['id_column'] ); ?></th><td><span class="tsg-muted">（書き込み時に既存の最大＋1 を採番）</span></td></tr>
			<?php endif; ?>
		</table>
	<?php endforeach; endif; ?>
	<p class="tsg-muted">ここにない列は書き込みません（数式の列も含め、そのまま）。</p>

	<h3>送信内容（フォームの全項目）</h3>
	<table class="widefat striped tsg-kv">
		<?php foreach ( $r['fields'] as $k => $v ) : ?>
			<tr><th><?php echo esc_html( $k ); ?></th><td><?php echo tsunagu_xl_admin_value( $v ); // phpcs:ignore ?></td></tr>
		<?php endforeach; ?>
		<?php foreach ( $r['files'] as $k => $names ) : ?>
			<tr><th><?php echo esc_html( $k ); ?>（ファイル）</th><td><?php echo esc_html( implode( ' / ', (array) $names ) ); ?></td></tr>
		<?php endforeach; ?>
	</table>
	<?php
}

function tsunagu_xl_admin_settings() {
	$s     = tsunagu_xl_settings();
	$map   = tsunagu_xl_map();
	$cf7   = post_type_exists( 'wpcf7_contact_form' ) ? get_posts( array( 'post_type' => 'wpcf7_contact_form', 'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC' ) ) : array();
	$field = function ( $name ) { return 'xl[' . $name . ']'; };
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="tsunagu_xl_save">
		<?php wp_nonce_field( 'tsunagu_xl_save' ); ?>

		<h2>フォームの割り当て</h2>
		<?php if ( ! post_type_exists( 'wpcf7_contact_form' ) ) : ?>
			<p class="notice notice-warning inline">Contact Form 7 が有効になっていません。</p>
		<?php endif; ?>
		<table class="form-table">
			<?php foreach ( $map['forms'] as $key => $form ) : $t = $map['tables'][ $form['table'] ]; ?>
				<tr>
					<th scope="row"><?php echo esc_html( $form['label'] ); ?></th>
					<td>
						<select name="<?php echo esc_attr( 'xl[forms][' . $key . ']' ); ?>">
							<option value="0">（割り当てない＝Excelに書かない）</option>
							<?php foreach ( $cf7 as $p ) : ?>
								<option value="<?php echo (int) $p->ID; ?>"<?php selected( (int) $s['forms'][ $key ], (int) $p->ID ); ?>><?php echo esc_html( $p->post_title . '（ID ' . $p->ID . '）' ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php echo esc_html( '→ テーブル「' . $t['table'] . '」（シート「' . $t['sheet'] . '」）、依頼フォーム列＝「' . $form['form_value'] . '」' ); ?></p>
					</td>
				</tr>
			<?php endforeach; ?>
		</table>

		<h2>書き込む値</h2>
		<table class="form-table">
			<tr>
				<th scope="row">物件ID（売り物件台帳）</th>
				<td>
					<label><input type="radio" name="<?php echo esc_attr( $field( 'id_mode_sell' ) ); ?>" value="blank"<?php checked( $s['id_mode_sell'], 'blank' ); ?>> 空欄（先方が入力）</label><br>
					<label><input type="radio" name="<?php echo esc_attr( $field( 'id_mode_sell' ) ); ?>" value="site"<?php checked( $s['id_mode_sell'], 'site' ); ?>> サイトが採番（既存の最大＋1、P00001 形式）</label>
				</td>
			</tr>
			<tr>
				<th scope="row">ニーズID（買いニーズ）</th>
				<td>
					<label><input type="radio" name="<?php echo esc_attr( $field( 'id_mode_buy' ) ); ?>" value="blank"<?php checked( $s['id_mode_buy'], 'blank' ); ?>> 空欄（先方が入力）</label><br>
					<label><input type="radio" name="<?php echo esc_attr( $field( 'id_mode_buy' ) ); ?>" value="site"<?php checked( $s['id_mode_buy'], 'site' ); ?>> サイトが採番（既存の最大＋1、N0001 形式）</label>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="xl-progress">進捗の初期値（売り物件台帳）</label></th>
				<td><input type="text" id="xl-progress" class="regular-text" name="<?php echo esc_attr( $field( 'progress_initial' ) ); ?>" value="<?php echo esc_attr( $s['progress_initial'] ); ?>">
					<p class="description">空欄なら「進捗」列には何も書きません。</p></td>
			</tr>
			<tr>
				<th scope="row"><label for="xl-gy">gross-yield の書き込み先の列名</label></th>
				<td><input type="text" id="xl-gy" class="regular-text" name="<?php echo esc_attr( $field( 'gross_yield_column' ) ); ?>" value="<?php echo esc_attr( $s['gross_yield_column'] ); ?>">
					<p class="description">売却依頼フォームの「表面利回り」（gross-yield）を書く列。既定は「現状利回り」。空欄にすると書きません。</p></td>
			</tr>
			<tr>
				<th scope="row">受付日の形式</th>
				<td>
					<label><input type="radio" name="<?php echo esc_attr( $field( 'date_format' ) ); ?>" value="text"<?php checked( $s['date_format'], 'text' ); ?>> 日付の文字（2026/12/05）</label><br>
					<label><input type="radio" name="<?php echo esc_attr( $field( 'date_format' ) ); ?>" value="serial"<?php checked( $s['date_format'], 'serial' ); ?>> Excelの日付シリアル値（列の表示形式を日付にしておく）</label>
					<p class="description">どちらが日付として扱われるかは、テスト用のExcelで確認してください。</p>
				</td>
			</tr>
			<tr>
				<th scope="row">空の行</th>
				<td><label><input type="checkbox" name="<?php echo esc_attr( $field( 'use_empty_row' ) ); ?>" value="1"<?php checked( $s['use_empty_row'], 1 ); ?>> テーブルが空の1行だけのときは、その行に書き込む</label></td>
			</tr>
			<tr>
				<th scope="row">数式の列</th>
				<td><label><input type="checkbox" name="<?php echo esc_attr( $field( 'fill_formulas' ) ); ?>" value="1"<?php checked( $s['fill_formulas'], 1 ); ?>> 追加した行に、1行目の数式を書き込む</label>
					<p class="description">行を足しても数式が自動で入らなかった場合だけ有効にしてください（数式の列にはもともと値を書きません）。</p></td>
			</tr>
		</table>

		<h2>通知・保存</h2>
		<table class="form-table">
			<tr>
				<th scope="row"><label for="xl-mail">失敗の通知先</label></th>
				<td><input type="email" id="xl-mail" class="regular-text" name="<?php echo esc_attr( $field( 'notify_email' ) ); ?>" value="<?php echo esc_attr( $s['notify_email'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>">
					<p class="description">空欄ならサイト管理者のメールアドレスへ送ります。</p></td>
			</tr>
			<tr>
				<th scope="row"><label for="xl-ret">控えの保存期間</label></th>
				<td><input type="number" id="xl-ret" min="0" max="3650" class="small-text" name="<?php echo esc_attr( $field( 'retention_days' ) ); ?>" value="<?php echo (int) $s['retention_days']; ?>"> 日
					<p class="description">個人情報を含むため、期間を過ぎた控えは自動で削除します。0 にすると削除しません。</p></td>
			</tr>
		</table>
		<?php submit_button( '保存' ); ?>
	</form>
	<?php
}

function tsunagu_xl_mask( $v ) {
	$v = (string) $v;
	if ( $v === '' ) return '';
	return mb_substr( $v, 0, 8 ) . ( mb_strlen( $v ) > 8 ? '…' : '' );
}

function tsunagu_xl_admin_connection() {
	$rows = array(
		'TSUNAGU_M365_TENANT_ID'      => array( 'テナントID', true ),
		'TSUNAGU_M365_CLIENT_ID'      => array( 'クライアントID（アプリID）', true ),
		'TSUNAGU_M365_CLIENT_SECRET'  => array( 'クライアントシークレット', false ),
		'TSUNAGU_M365_SITE_ID'        => array( 'サイトID', true ),
		'TSUNAGU_M365_ITEM_ID'        => array( 'ファイル（アイテム）ID', true ),
		'TSUNAGU_M365_DRIVE_ID'       => array( 'ドライブID（任意）', true ),
		'TSUNAGU_M365_SECRET_EXPIRES' => array( 'シークレットの有効期限（任意）', true ),
	);
	$result = get_transient( 'tsunagu_xl_test_' . get_current_user_id() );
	$next   = wp_next_scheduled( 'tsunagu_xl_maintenance' );
	?>
	<h2>接続情報（wp-config.php の定数）</h2>
	<table class="widefat striped tsg-kv">
		<?php foreach ( $rows as $name => $info ) : $set = defined( $name ) && trim( (string) constant( $name ) ) !== ''; ?>
			<tr>
				<th><code><?php echo esc_html( $name ); ?></code><br><span class="tsg-muted"><?php echo esc_html( $info[0] ); ?></span></th>
				<td><?php
					if ( ! $set ) echo '<span class="tsg-badge">未設定</span>';
					elseif ( ! $info[1] ) echo '<span class="tsg-badge tsg-success">設定済み</span> <span class="tsg-muted">（値は表示しません）</span>';
					else echo '<span class="tsg-badge tsg-success">設定済み</span> <code>' . esc_html( tsunagu_xl_mask( constant( $name ) ) ) . '</code>';
				?></td>
			</tr>
		<?php endforeach; ?>
	</table>

	<h2>接続テスト</h2>
	<p>トークンの取得、2つのテーブルの見出し・数式の列・行数の読み取り、必要な列がそろっているかを確認します。<strong>読み取りだけで、書き込みはしません。</strong></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="tsunagu_xl_test">
		<?php wp_nonce_field( 'tsunagu_xl_test' ); ?>
		<?php submit_button( '接続テストを実行', 'secondary', 'submit', false, tsunagu_m365_config() ? array() : array( 'disabled' => 'disabled' ) ); ?>
	</form>
	<?php if ( is_array( $result ) ) : ?>
		<h3><?php echo esc_html( wp_date( 'Y/m/d H:i:s', (int) $result['time'] ) ); ?> の結果：<?php echo $result['ok'] ? '問題なし' : '要確認'; ?></h3>
		<ul class="tsg-lines">
			<?php foreach ( $result['lines'] as $l ) : ?>
				<li class="tsg-<?php echo esc_attr( $l[0] ); ?>"><?php echo esc_html( $l[1] ); ?></li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>

	<h2>自動の再送</h2>
	<p>再送は WP-Cron で動きます（5分／30分／2時間／12時間後）。次の見回り：<?php echo $next ? esc_html( wp_date( 'Y/m/d H:i', $next ) ) : '—'; ?><br>
	<span class="tsg-muted">アクセスの少ないサイトでは WP-Cron が遅れるため、サーバーの Cron で5分ごとに wp-cron.php を実行する設定をおすすめします（docs/integration の手順書を参照）。</span></p>
	<?php
}
