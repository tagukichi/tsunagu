<?php
/**
 * Excel連携：フォーム → テーブルの対応表
 *
 * ・左が Contact Form 7 の項目名、右が Excel のテーブルの列名（見出し）。
 * ・列は「見出しの文字」で探すので、先方が列を足したり並べ替えたりしても、列名が同じなら動く。
 *   見出しの比較では、空白・改行の有無、半角／全角のかっこ・％の違いは同じものとみなす。
 * ・type：text＝文字（既定）／number＝数値にできれば数値／area＝区切りを「、」にそろえる／files＝ファイル名を「 / 」区切り
 * ・{gross_yield_column} は管理画面の設定（gross-yield の書き込み先）に置き換わる。
 * ・対応を変えたいときは、このファイルを直すか、フィルター tsunagu_xl_map で上書きする。
 */
if ( ! defined( 'ABSPATH' ) ) exit;

function tsunagu_xl_map() {
	$f = function ( $from, $col, $type = 'text' ) {
		return array( 'from' => $from, 'col' => $col, 'type' => $type );
	};

	// 売り物件台帳：自社物件・仲介物件で共通の項目
	$sell_common = array(
		$f( 'property-address', '住所' ),
		$f( 'property-type', '種別' ),
		$f( 'property-status', '現況' ),
		$f( 'land-area', '土地面積（㎡）', 'number' ),
		$f( 'building-area', '建物面積（㎡）', 'number' ),
		$f( 'full-yield', '満室利回り', 'number' ),
		$f( 'gross-yield', '{gross_yield_column}', 'number' ),
		$f( 'sell-price-min', '希望売却価格（万円）', 'number' ),
		$f( 'key-viewing', '鍵の保管・内見対応' ),
		$f( array( 'upload-file-751', 'site-photos' ), '添付資料', 'files' ),
	);

	$map = array(
		'tables' => array(
			'sell' => array(
				'table'          => 'T_SellProperty',
				'sheet'          => '売り物件台帳',
				'sid_column'     => '送信ID',
				'source_column'  => '登録元',
				'date_column'    => '受付日',
				'form_column'    => '依頼フォーム',
				'company_column' => '依頼会社',
				'email_column'   => '依頼会社メール',
				'id_column'      => '物件ID',
				'id_prefix'      => 'P',
				'id_digits'      => 5,
				'progress_column' => '進捗',
			),
			'buy' => array(
				'table'          => 'T_BuyNeeds',
				'sheet'          => '買いニーズ',
				'sid_column'     => '送信ID',
				'source_column'  => '登録元',
				'date_column'    => '受付日',
				'form_column'    => '依頼フォーム',
				'company_column' => '会社名',
				'email_column'   => '会社メール',
				'id_column'      => 'ニーズID',
				'id_prefix'      => 'N',
				'id_digits'      => 4,
				'status_column'  => '状態',
				'status_value'   => '有効',
				'category_column' => '区分',
			),
		),

		'forms' => array(
			'sell_own' => array(
				'label'      => '自社物件の売却依頼',
				'table'      => 'sell',
				'form_value' => '自社物件',
				'type'       => 'single',
				'fields'     => array_merge( $sell_common, array(
					$f( 'holding-period', '保有期間' ),
					$f( 'contract-status', '契約状況' ),
					$f( 'broker-fee', '仲介会社への協力条件' ),
					$f( 'broker-fee-other', '協力のその他条件' ),
					$f( 'web-status', 'WEB掲載状況' ),
					$f( 'web-price', '掲載価格（万円）', 'number' ),
					$f( 'web-permit', '仲介業者のWEB掲載可否' ),
					$f( 'remarks', 'その他ご要望・条件' ),
				) ),
			),

			'sell_broker' => array(
				'label'      => '仲介物件の売却依頼',
				'table'      => 'sell',
				'form_value' => '仲介物件',
				'type'       => 'single',
				'fields'     => array_merge( $sell_common, array(
					$f( 'distribution', '本物件の商流' ),
					$f( 'seller-type', '売主属性' ),
					$f( 'seller-bg', '売主の背景' ),
					$f( 'seller-bg-other', '売主の背景（その他）' ),
					$f( 'ownership', '名義・共有状況' ),
					$f( 'priority', '売主が重視している点' ),
					$f( 'stop-possibility', '売却停止の可能性' ),
					$f( 'stop-reason', '売却停止の理由' ),
					$f( 'decision', '意思決定状況' ),
					$f( 'agreement-period', '合意形成の想定期間' ),
					$f( 'corp-approval', '法人の決裁' ),
					$f( 'corp-approval-detail', '決裁権者・想定日数' ),
				) ),
			),

			// 自社購入：「購入希望」の区分ごとに1行。{p} は land / house / apt / condo（その他アセットの行は other）
			'buy_own' => array(
				'label'        => '（自社購入用）購入依頼',
				'table'        => 'buy',
				'form_value'   => '自社購入',
				'type'         => 'buy_own',
				'intent_value' => '購入希望',
				'categories'   => array(
					'land'  => '土地分譲',
					'house' => '中古戸建',
					'apt'   => 'アパート',
					'condo' => '区分マンション',
				),
				'row_fields'   => array(
					$f( '{p}-intent', '購入意向' ),
					$f( '{p}-lots', '希望区画数', 'number' ),
					$f( '{p}-age', '築年数帯' ),
					$f( '{p}-budget', '予算帯' ),
					$f( '{p}-yield', '表面利回りの最低（%）', 'number' ),
					$f( '{p}-occupancy', '稼働状況' ),
					$f( '{p}-quake', '旧耐震の可否' ),
					$f( '{p}-purpose', '目的（区分マンション）' ),
					$f( '{p}-comment', '特記事項' ),
				),
				'other'        => array(
					'prefix'   => 'other',
					'from'     => 'other-asset',
					'col'      => 'その他アセットの対象',
					'category' => 'その他アセット',
				),
				'shared'       => array(
					$f( 'buy-area', 'エリア', 'area' ),
					$f( 'defect-ok', '許容できる瑕疵' ),
					$f( 'defect-consult', '要相談の項目' ),
					$f( 'remarks', 'その他ご要望' ),
				),
			),

			'buy_broker' => array(
				'label'      => '（仲介用）購入依頼',
				'table'      => 'buy',
				'form_value' => '仲介購入',
				'type'       => 'single',
				'category'   => '仲介購入',
				'fields'     => array(
					$f( 'distribution', '本物件の商流' ),
					$f( 'buyer-type', '買主属性' ),
					$f( 'purchase-purpose', '購入目的' ),
					$f( 'purchase-purpose-etc', 'その他の目的' ),
					$f( 'purchase-purpose-other', '自由記入' ),
					$f( 'funding', '資金状況' ),
					$f( 'own-fund', '自己資金額（万円）', 'number' ),
					$f( 'loan-amount', '融資希望額（万円）', 'number' ),
					$f( 'existing-loan', '既存借入（万円）', 'number' ),
					$f( 'decision', '意思決定・決裁状況' ),
					$f( 'want-area', 'エリア', 'area' ),
					$f( 'want-price', '金額（万円）', 'number' ),
					$f( 'want-size', '面積', 'number' ),
					$f( 'want-other1', 'その他①' ),
					$f( 'want-other2', 'その他②' ),
					$f( 'temperature', '温度感' ),
					$f( 'decision-deadline', '検討期限' ),
					$f( 'timing', '購入希望時期' ),
					$f( 'remarks', 'その他ご要望' ),
				),
			),
		),
	);

	return apply_filters( 'tsunagu_xl_map', $map );
}
