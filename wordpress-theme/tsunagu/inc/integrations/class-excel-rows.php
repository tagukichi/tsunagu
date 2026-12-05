<?php
/**
 * Excel連携：送信内容 → Excelに書く行（列名 => 値）を組み立てる
 *
 * WordPress の関数にほぼ依存しないので、接続なしでテストできる（tests/excel-integration）。
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class Tsunagu_XL_Rows {

	/** 見出しの比較用：空白・改行を除き、半角のかっこ・％を全角にそろえる */
	public static function norm( $name ) {
		$s = preg_replace( '/[\s\x{3000}]+/u', '', (string) $name );
		return strtr( $s, array( '(' => '（', ')' => '）', '%' => '％' ) );
	}

	/** 文字：複数選択（配列）は「、」区切り。前後の空白は除く */
	public static function text( $v ) {
		if ( is_array( $v ) ) {
			$parts = array();
			foreach ( $v as $one ) {
				$one = trim( (string) $one );
				if ( $one !== '' ) $parts[] = $one;
			}
			return implode( '、', $parts );
		}
		return trim( (string) $v );
	}

	/** 先頭が = + - @ の文字は、Excelが数式として読まないよう先頭に ' を付ける（' は表示されない） */
	public static function safe_text( $s ) {
		$s = (string) $s;
		if ( $s !== '' && strpos( '=+-@', $s[0] ) !== false ) return "'" . $s;
		return $s;
	}

	/** 数値：全角数字・カンマを直して数値にする。数値にできなければ文字のまま */
	public static function number( $v ) {
		$s = self::text( $v );
		if ( $s === '' ) return '';
		$t = function_exists( 'mb_convert_kana' ) ? mb_convert_kana( $s, 'n', 'UTF-8' ) : $s;
		$t = strtr( $t, array( '．' => '.', '－' => '-', '−' => '-', '，' => ',' ) );
		$t = str_replace( array( ',', ' ', '　' ), '', $t );
		if ( preg_match( '/^-?\d+(\.\d+)?$/', $t ) ) {
			return ( strpos( $t, '.' ) !== false ) ? (float) $t : (int) $t;
		}
		return self::safe_text( $s );
	}

	/** エリア：区切り（カンマ・スラッシュ・改行・「、」）を「、」にそろえる。市区町村名は変えない */
	public static function area( $v ) {
		$s = self::text( $v );
		$s = preg_replace( '/\s*[,，、\/／\r\n]+\s*/u', '、', $s );
		return trim( $s, "、 \t" );
	}

	/** 添付：複数の項目のファイル名を「 / 」区切りに（フォルダ名・URLの ? 以降は除く） */
	public static function files( array $from, array $rec ) {
		$names = array();
		foreach ( $from as $field ) {
			$sources = array(
				isset( $rec['files'][ $field ] ) ? $rec['files'][ $field ] : array(),
				isset( $rec['fields'][ $field ] ) ? $rec['fields'][ $field ] : array(),
			);
			foreach ( $sources as $src ) {
				foreach ( (array) $src as $item ) {
					foreach ( preg_split( '/[\r\n]+/', (string) $item ) as $one ) {
						$one = trim( preg_replace( '/[?#].*$/', '', trim( $one ) ) );
						if ( $one === '' ) continue;
						$one  = str_replace( '\\', '/', $one );
						$base = rawurldecode( ( false !== ( $p = strrpos( $one, '/' ) ) ) ? substr( $one, $p + 1 ) : $one );
						if ( $base !== '' ) $names[ $base ] = true;
					}
				}
			}
		}
		return self::safe_text( implode( ' / ', array_keys( $names ) ) );
	}

	/** 受付日：text＝「2026/12/05」の文字（Excelが日付として読む想定）／serial＝Excelの日付シリアル値 */
	public static function date_value( $ts, $format ) {
		$ymd = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d', $ts ) : date( 'Y-m-d', $ts );
		list( $y, $m, $d ) = array_map( 'intval', explode( '-', $ymd ) );
		if ( $format === 'serial' ) {
			return (int) ( gmmktime( 0, 0, 0, $m, $d, $y ) / 86400 ) + 25569;
		}
		return sprintf( '%04d/%02d/%02d', $y, $m, $d );
	}

	public static function column_name( $col, array $settings ) {
		if ( $col === '{gross_yield_column}' ) return trim( (string) ( isset( $settings['gross_yield_column'] ) ? $settings['gross_yield_column'] : '' ) );
		return $col;
	}

	private static function prefix( array $defs, $p ) {
		foreach ( $defs as &$d ) $d['from'] = str_replace( '{p}', $p, $d['from'] );
		unset( $d );
		return $defs;
	}

	private static function map_fields( array $defs, array $rec, array $settings ) {
		$out = array();
		foreach ( $defs as $d ) {
			$col = self::column_name( $d['col'], $settings );
			if ( $col === '' ) continue;
			$type = isset( $d['type'] ) ? $d['type'] : 'text';
			if ( $type === 'files' ) {
				$out[ $col ] = self::files( (array) $d['from'], $rec );
				continue;
			}
			$raw = isset( $rec['fields'][ $d['from'] ] ) ? $rec['fields'][ $d['from'] ] : '';
			if ( $type === 'number' )   $out[ $col ] = self::number( $raw );
			elseif ( $type === 'area' ) $out[ $col ] = self::safe_text( self::area( $raw ) );
			else                        $out[ $col ] = self::safe_text( self::text( $raw ) );
		}
		return $out;
	}

	private static function common_values( array $form, array $t, array $rec, array $s ) {
		$v = array(
			$t['source_column']  => '依頼サイト',
			$t['date_column']    => self::date_value( $rec['ts'], isset( $s['date_format'] ) ? $s['date_format'] : 'text' ),
			$t['form_column']    => $form['form_value'],
			$t['company_column'] => self::safe_text( trim( (string) $rec['company'] ) ),
			$t['email_column']   => trim( (string) $rec['email'] ),
		);
		if ( ! empty( $t['status_column'] ) ) $v[ $t['status_column'] ] = $t['status_value'];
		if ( ! empty( $t['progress_column'] ) && isset( $s['progress_initial'] ) && $s['progress_initial'] !== '' ) {
			$v[ $t['progress_column'] ] = self::safe_text( $s['progress_initial'] );
		}
		return $v;
	}

	/** そのフォームの書き込みに必要な列名（見出しに無ければ書き込まずに失敗とする） */
	public static function required_columns( $form_key, array $settings, array $map = null ) {
		$map = $map ? $map : tsunagu_xl_map();
		if ( empty( $map['forms'][ $form_key ] ) ) return array();
		$form = $map['forms'][ $form_key ];
		$t    = $map['tables'][ $form['table'] ];
		$cols = array( $t['sid_column'], $t['source_column'], $t['date_column'], $t['form_column'], $t['company_column'], $t['email_column'] );
		if ( ! empty( $t['status_column'] ) )   $cols[] = $t['status_column'];
		if ( ! empty( $t['category_column'] ) && ( $form['type'] === 'buy_own' || ! empty( $form['category'] ) ) ) $cols[] = $t['category_column'];
		if ( isset( $settings[ 'id_mode_' . $form['table'] ] ) && $settings[ 'id_mode_' . $form['table'] ] === 'site' ) $cols[] = $t['id_column'];
		if ( ! empty( $t['progress_column'] ) && isset( $settings['progress_initial'] ) && $settings['progress_initial'] !== '' ) $cols[] = $t['progress_column'];

		$defs = ( $form['type'] === 'buy_own' )
			? array_merge( $form['row_fields'], $form['shared'], array( array( 'col' => $form['other']['col'] ) ) )
			: $form['fields'];
		foreach ( $defs as $d ) {
			$c = self::column_name( $d['col'], $settings );
			if ( $c !== '' ) $cols[] = $c;
		}
		return array_values( array_unique( $cols ) );
	}

	/**
	 * 送信1件 → 書き込む行
	 * $rec = [ 'sid' => 'TSG-…', 'ts' => UNIX時刻, 'fields' => CF7の送信内容, 'files' => [項目 => [ファイル名]], 'company' => 表示名, 'email' => メール ]
	 * 返り値 = [ 'rows' => [ [ 'sid' => 送信ID（複数行は枝番）, 'values' => [列名 => 値] ] … ], 'required' => [列名…], 'note' => 行が無い理由など, 'table' => 'sell'|'buy' ]
	 */
	public static function build( $form_key, array $rec, array $settings, array $map = null ) {
		$map = $map ? $map : tsunagu_xl_map();
		if ( empty( $map['forms'][ $form_key ] ) ) {
			return array( 'rows' => array(), 'required' => array(), 'note' => '対応表にないフォームです。', 'table' => '' );
		}
		$rec += array( 'fields' => array(), 'files' => array(), 'company' => '', 'email' => '', 'ts' => time(), 'sid' => '' );
		$form   = $map['forms'][ $form_key ];
		$t      = $map['tables'][ $form['table'] ];
		$common = self::common_values( $form, $t, $rec, $settings );
		$rows   = array();
		$note   = '';

		if ( $form['type'] === 'buy_own' ) {
			$shared = self::map_fields( $form['shared'], $rec, $settings );
			foreach ( $form['categories'] as $p => $category ) {
				$intent = self::text( isset( $rec['fields'][ $p . '-intent' ] ) ? $rec['fields'][ $p . '-intent' ] : '' );
				if ( $intent !== $form['intent_value'] ) continue;
				$row = $common;
				$row[ $t['category_column'] ] = $category;
				$rows[] = $row + self::map_fields( self::prefix( $form['row_fields'], $p ), $rec, $settings ) + $shared;
			}
			$o      = $form['other'];
			$assets = self::text( isset( $rec['fields'][ $o['from'] ] ) ? $rec['fields'][ $o['from'] ] : '' );
			if ( $assets !== '' ) {
				$row = $common;
				$row[ $t['category_column'] ] = $o['category'];
				$vals = self::map_fields( self::prefix( $form['row_fields'], $o['prefix'] ), $rec, $settings );
				$vals[ $o['col'] ] = self::safe_text( $assets );
				$rows[] = $row + $vals + $shared;
			}
			if ( ! $rows ) $note = '「購入希望」の区分も、その他アセットの選択もないため、Excelに書き込む行はありません。';
		} else {
			$row = $common;
			if ( ! empty( $form['category'] ) ) $row[ $t['category_column'] ] = $form['category'];
			$rows[] = $row + self::map_fields( $form['fields'], $rec, $settings );
		}

		$out = array();
		$n   = count( $rows );
		foreach ( $rows as $i => $vals ) {
			$sid = ( $n > 1 ) ? $rec['sid'] . '-' . ( $i + 1 ) : $rec['sid'];
			$vals[ $t['sid_column'] ] = $sid;
			$out[] = array( 'sid' => $sid, 'values' => $vals );
		}
		return array(
			'rows'     => $out,
			'required' => self::required_columns( $form_key, $settings, $map ),
			'note'     => $note,
			'table'    => $form['table'],
		);
	}
}
