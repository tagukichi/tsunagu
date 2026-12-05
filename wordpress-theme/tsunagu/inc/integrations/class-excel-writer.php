<?php
/**
 * Excel連携：テーブルへの書き込み
 *
 * 1) 見出し行を読み、列名で書き込み先を決める（列の位置は決め打ちしない）。必要な列が無ければ書かずに失敗。
 * 2) 1行目の数式を読み、数式の列には値を入れない（null＝セルに触らない）。
 * 3) 再送のときは送信ID列を読み、すでにある行は書かない（二重登録の防止）。
 * 4) 物件ID・ニーズIDを「サイトが採番」にしている場合は、既存の最大＋1 を振る。
 * 5) テーブルが空の1行だけなら、その行に書く（設定で切り替え）。残りは tables/{名前}/rows に POST で追加。
 * 6) 設定で「数式を補う」を有効にすると、追加した行の数式の列に、1行目の数式（R1C1形式）を書き込む。
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class Tsunagu_XL_Writer {
	private $g;
	private $table;

	public function __construct( Tsunagu_Graph $graph, $table ) {
		$this->g     = $graph;
		$this->table = (string) $table;
	}

	/* ---------- アドレスの扱い（例：'売り物件台帳'!A2:BH10） ---------- */

	public static function col_to_num( $letters ) {
		$n = 0;
		foreach ( str_split( strtoupper( $letters ) ) as $ch ) $n = $n * 26 + ( ord( $ch ) - 64 );
		return $n;
	}

	public static function num_to_col( $n ) {
		$s = '';
		while ( $n > 0 ) {
			$m = ( $n - 1 ) % 26;
			$s = chr( 65 + $m ) . $s;
			$n = (int) ( ( $n - $m - 1 ) / 26 );
		}
		return $s;
	}

	public static function parse_address( $address ) {
		$address = (string) $address;
		$pos     = strrpos( $address, '!' );
		$sheet   = ( $pos === false ) ? '' : substr( $address, 0, $pos );
		$ref     = ( $pos === false ) ? $address : substr( $address, $pos + 1 );
		if ( strlen( $sheet ) >= 2 && $sheet[0] === "'" && substr( $sheet, -1 ) === "'" ) {
			$sheet = str_replace( "''", "'", substr( $sheet, 1, -1 ) );
		}
		if ( ! preg_match( '/^\$?([A-Z]+)\$?(\d+)(?::\$?([A-Z]+)\$?(\d+))?$/i', $ref, $m ) ) {
			throw new Tsunagu_Graph_Error( 'テーブルの範囲を読み取れませんでした（' . $address . '）。', false, 0, 'columns' );
		}
		$c1 = self::col_to_num( $m[1] );
		$r1 = (int) $m[2];
		return array(
			'sheet' => $sheet,
			'c1'    => $c1,
			'r1'    => $r1,
			'c2'    => ! empty( $m[3] ) ? self::col_to_num( $m[3] ) : $c1,
			'r2'    => ! empty( $m[4] ) ? (int) $m[4] : $r1,
		);
	}

	private function t( $rest = '' ) {
		return 'tables/' . rawurlencode( $this->table ) . ( $rest !== '' ? '/' . $rest : '' );
	}

	private function ws( $sheet, $address ) {
		return 'worksheets/' . rawurlencode( $sheet ) . "/range(address='" . $address . "')";
	}

	/** 本体の n 行目（0始まり）から m 行分のアドレス */
	private static function rows_address( array $addr, $from, $count, $col = null ) {
		$c1 = ( $col === null ) ? $addr['c1'] : $addr['c1'] + $col;
		$c2 = ( $col === null ) ? $addr['c2'] : $addr['c1'] + $col;
		$r1 = $addr['r1'] + $from;
		$r2 = $r1 + max( 1, $count ) - 1;
		return self::num_to_col( $c1 ) . $r1 . ':' . self::num_to_col( $c2 ) . $r2;
	}

	/* ---------- 読み取り ---------- */

	/** テーブルの状態：見出し・本体の範囲と行数・1行目（値と数式）・数式の列・先頭が空の1行だけか */
	public function inspect() {
		$h       = $this->g->request( 'GET', $this->t( 'headerRowRange' ), null, array( '$select' => 'values' ) );
		$headers = isset( $h['values'][0] ) ? array_map( 'strval', $h['values'][0] ) : array();
		$b       = $this->g->request( 'GET', $this->t( 'dataBodyRange' ), null, array( '$select' => 'address,rowCount' ) );
		$addr    = self::parse_address( isset( $b['address'] ) ? $b['address'] : '' );
		$count   = isset( $b['rowCount'] ) ? (int) $b['rowCount'] : ( $addr['r2'] - $addr['r1'] + 1 );

		$first = array( 'values' => array(), 'formulas' => array() );
		if ( $count > 0 ) {
			$fr = $this->g->request( 'GET', $this->ws( $addr['sheet'], self::rows_address( $addr, 0, 1 ) ), null, array( '$select' => 'values,formulasR1C1' ) );
			$first['values']   = isset( $fr['values'][0] ) ? $fr['values'][0] : array();
			$first['formulas'] = isset( $fr['formulasR1C1'][0] ) ? $fr['formulasR1C1'][0] : array();
		}
		$formula_cols = array();
		foreach ( $first['formulas'] as $i => $fx ) {
			if ( is_string( $fx ) && strpos( $fx, '=' ) === 0 ) $formula_cols[] = (int) $i;
		}
		$first_empty = false;
		if ( $count === 1 ) {
			$first_empty = true;
			foreach ( $first['values'] as $i => $v ) {
				if ( in_array( (int) $i, $formula_cols, true ) ) continue;
				if ( $v !== '' && $v !== null ) { $first_empty = false; break; }
			}
		}
		return array(
			'headers'      => $headers,
			'addr'         => $addr,
			'count'        => $count,
			'first'        => $first,
			'formula_cols' => $formula_cols,
			'first_empty'  => $first_empty,
		);
	}

	/** 列名（正規化）→ 列の位置。同じ名前が2つあれば左側 */
	public static function header_index( array $headers ) {
		$index = array();
		foreach ( $headers as $i => $h ) {
			$k = Tsunagu_XL_Rows::norm( $h );
			if ( $k !== '' && ! isset( $index[ $k ] ) ) $index[ $k ] = (int) $i;
		}
		return $index;
	}

	public static function missing_columns( array $headers, array $required ) {
		$index   = self::header_index( $headers );
		$missing = array();
		foreach ( $required as $c ) {
			if ( ! isset( $index[ Tsunagu_XL_Rows::norm( $c ) ] ) ) $missing[] = $c;
		}
		return $missing;
	}

	/** 1列分の値（本体のみ） */
	private function column_values( array $info, $col ) {
		if ( $info['count'] < 1 ) return array();
		$r   = $this->g->request( 'GET', $this->ws( $info['addr']['sheet'], self::rows_address( $info['addr'], 0, $info['count'], $col ) ), null, array( '$select' => 'values' ) );
		$out = array();
		foreach ( isset( $r['values'] ) ? $r['values'] : array() as $row ) $out[] = isset( $row[0] ) ? trim( (string) $row[0] ) : '';
		return $out;
	}

	/* ---------- 書き込み ---------- */

	/**
	 * $rows = Tsunagu_XL_Rows::build() の rows
	 * $o = [ 'required' => [列名], 'sid_column' => '送信ID', 'dedupe' => bool,
	 *        'id_mode' => 'site'|'blank', 'id_column' => '物件ID', 'id_prefix' => 'P', 'id_digits' => 5,
	 *        'use_empty_row' => bool, 'fill_formulas' => bool ]
	 */
	public function write( array $rows, array $o ) {
		$o += array( 'required' => array(), 'sid_column' => '送信ID', 'dedupe' => false, 'id_mode' => 'blank', 'id_column' => '', 'id_prefix' => '', 'id_digits' => 4, 'use_empty_row' => true, 'fill_formulas' => false );
		$info    = $this->inspect();
		$missing = self::missing_columns( $info['headers'], $o['required'] );
		if ( $missing ) {
			throw new Tsunagu_Graph_Error( 'テーブル「' . $this->table . '」に必要な列が見つかりません：' . implode( '、', $missing ) . '（列名を変えた場合は、管理表かテーマの対応表を合わせてください）', false, 0, 'columns' );
		}
		$index   = self::header_index( $info['headers'] );
		$width   = count( $info['headers'] );
		$fx_cols = $info['formula_cols'];
		$skipped = 0;

		// 二重登録の防止：送信ID列にすでにある行は書かない
		if ( $o['dedupe'] ) {
			$existing = array_flip( $this->column_values( $info, $index[ Tsunagu_XL_Rows::norm( $o['sid_column'] ) ] ) );
			$todo = array();
			foreach ( $rows as $r ) {
				if ( isset( $existing[ $r['sid'] ] ) ) $skipped++;
				else $todo[] = $r;
			}
			$rows = $todo;
			if ( ! $rows ) return array( 'written' => 0, 'skipped' => $skipped, 'ids' => array(), 'rows' => array(), 'formula_cols' => count( $fx_cols ), 'used_empty_row' => false );
		}

		// 物件ID・ニーズID：既存の最大＋1
		$id_note  = '';
		$assigned = array();
		if ( $o['id_mode'] === 'site' && $o['id_column'] !== '' ) {
			$col = $index[ Tsunagu_XL_Rows::norm( $o['id_column'] ) ];
			if ( in_array( $col, $fx_cols, true ) ) {
				$id_note = '「' . $o['id_column'] . '」は数式の列のため、サイトでは採番していません。';
			} else {
				$max = 0;
				foreach ( $this->column_values( $info, $col ) as $v ) {
					if ( preg_match( '/^' . preg_quote( $o['id_prefix'], '/' ) . '(\d+)$/u', $v, $m ) ) $max = max( $max, (int) $m[1] );
				}
				foreach ( $rows as &$r ) {
					$max++;
					$r['values'][ $o['id_column'] ] = $o['id_prefix'] . str_pad( (string) $max, (int) $o['id_digits'], '0', STR_PAD_LEFT );
					$assigned[] = $r['values'][ $o['id_column'] ];
				}
				unset( $r );
			}
		}

		// 見出しの並びに合わせた2次元配列（数式の列・対応のない列は null＝触らない）
		$matrix = array();
		foreach ( $rows as $r ) {
			$line = array_fill( 0, $width, null );
			foreach ( $r['values'] as $col_name => $val ) {
				$k = Tsunagu_XL_Rows::norm( $col_name );
				if ( ! isset( $index[ $k ] ) || in_array( $index[ $k ], $fx_cols, true ) ) continue;
				$line[ $index[ $k ] ] = $val;
			}
			$matrix[] = $line;
		}

		$written_at = array();
		$used_empty = false;
		// テーブルが空の1行だけなら、その行に書く
		if ( $o['use_empty_row'] && $info['first_empty'] && $matrix ) {
			$this->g->request( 'PATCH', $this->ws( $info['addr']['sheet'], self::rows_address( $info['addr'], 0, 1 ) ), array( 'values' => array( array_shift( $matrix ) ) ) );
			$written_at[] = 0;
			$used_empty   = true;
		}

		$start = null;
		if ( $matrix ) {
			$res   = $this->g->request( 'POST', $this->t( 'rows' ), array( 'values' => $matrix ) );
			$start = isset( $res['index'] ) ? (int) $res['index'] : $info['count'];
			for ( $i = 0; $i < count( $matrix ); $i++ ) $written_at[] = $start + $i;

			// 数式を補う（設定で有効にした場合）：1行目の数式（R1C1形式）を、追加した行の数式の列に書く
			if ( $o['fill_formulas'] && $fx_cols ) {
				$fx = array_fill( 0, $width, null );
				foreach ( $fx_cols as $i ) $fx[ $i ] = $info['first']['formulas'][ $i ];
				$this->g->request( 'PATCH', $this->ws( $info['addr']['sheet'], self::rows_address( $info['addr'], $start, count( $matrix ) ) ), array( 'formulasR1C1' => array_fill( 0, count( $matrix ), $fx ) ) );
			}
		}

		$ids = array();
		foreach ( $rows as $r ) $ids[] = $r['sid'];
		return array(
			'written'        => count( $rows ),
			'skipped'        => $skipped,
			'ids'            => $ids,
			'rows'           => $written_at,
			'formula_cols'   => count( $fx_cols ),
			'used_empty_row' => $used_empty,
			'assigned'       => $assigned,
			'note'           => $id_note,
		);
	}
}
