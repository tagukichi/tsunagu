<?php
/**
 * 外部連携（フォーム送信 → SharePoint 上の Excel）
 *
 * 構成：
 *   class-graph.php        … Microsoft Graph の呼び出し（認証・再試行・エラーの分類）と接続情報（wp-config.php の定数）
 *   excel-map.php          … フォーム → テーブルの対応表（CF7 の項目名 → Excel の列名）
 *   class-excel-rows.php   … 送信内容 → 書き込む行の組み立て（値の整え方・複数行・枝番）
 *   class-excel-writer.php … テーブルへの書き込み（見出し照合・数式の列・二重登録の防止・採番）
 *   submissions.php        … 送信の控え・配信・再送（WP-Cron）・通知・接続テスト
 *   admin.php              … 管理画面「フォーム連携」
 * 手順書：リポジトリの docs/integration/
 */
if ( ! defined( 'ABSPATH' ) ) exit;

require_once __DIR__ . '/class-graph.php';
require_once __DIR__ . '/excel-map.php';
require_once __DIR__ . '/class-excel-rows.php';
require_once __DIR__ . '/class-excel-writer.php';
require_once __DIR__ . '/submissions.php';
if ( is_admin() ) {
	require_once __DIR__ . '/admin.php';
}
