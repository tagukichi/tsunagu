<?php
/**
 * テスト用：Microsoft Graph（Excel のテーブル）をメモリ上でまねる
 *
 * テーマのフィルター tsunagu_m365_transport に渡すと、実際の通信の代わりにこれが呼ばれる。
 * テーブルは見出し＋データ行。各セルは [ 'v' => 値, 'f' => 数式（R1C1）または null ]。
 * autofill = true なら、行を足したときに数式の列へ数式が自動で入る（Excel の「集計列」のふるまいを想定）。
 */
class Mock_Excel {
	public $tables      = array();
	public $calls       = array();
	public $token_calls = 0;
	public $revoked     = array();  // ここに入っているトークンは 401 を返す
	public $fail        = array();  // [ [ 'method' => 'POST', 'path' => 'rows', 'code' => 423, 'apply' => false, 'times' => 1 ] ]

	/** テーブルを用意。$formulas = [ 列名 => R1C1 の数式 ]、$rows = [ [列名 => 値] ]（省略で空の1行） */
	public function add_table( $name, $sheet, array $headers, array $formulas = array(), array $rows = null, $autofill = true ) {
		$t = array( 'sheet' => $sheet, 'headers' => $headers, 'formulas' => array(), 'rows' => array(), 'autofill' => $autofill );
		foreach ( $formulas as $col => $fx ) $t['formulas'][ array_search( $col, $headers, true ) ] = $fx;
		$this->tables[ $name ] = $t;
		if ( $rows === null ) {
			$this->append( $name, array_fill( 0, count( $headers ), null ) ); // 空の1行
		} else {
			foreach ( $rows as $r ) {
				$line = array();
				foreach ( $headers as $h ) $line[] = isset( $r[ $h ] ) ? $r[ $h ] : null;
				$this->append( $name, $line );
			}
		}
	}

	private function append( $name, array $values ) {
		$t   = &$this->tables[ $name ];
		$row = array();
		foreach ( $t['headers'] as $i => $h ) {
			$fx = ( isset( $t['formulas'][ $i ] ) && $t['autofill'] && $values[ $i ] === null ) ? $t['formulas'][ $i ] : null;
			$row[] = array( 'v' => $fx ? '(計算値)' : ( $values[ $i ] === null ? '' : $values[ $i ] ), 'f' => $fx );
		}
		$t['rows'][] = $row;
		return count( $t['rows'] ) - 1;
	}

	/** 列名で行の値を取り出す（テストの確認用） */
	public function row( $name, $index ) {
		$t   = $this->tables[ $name ];
		$out = array();
		foreach ( $t['headers'] as $i => $h ) $out[ $h ] = $t['rows'][ $index ][ $i ]['v'];
		return $out;
	}
	public function formula( $name, $index, $col ) {
		$t = $this->tables[ $name ];
		return $t['rows'][ $index ][ array_search( $col, $t['headers'], true ) ]['f'];
	}
	public function count_rows( $name ) { return count( $this->tables[ $name ]['rows'] ); }

	public function fail_next( $method, $path, $code, $times = 1, $apply = false ) {
		$this->fail[] = compact( 'method', 'path', 'code', 'times', 'apply' );
	}

	private static function col( $letters ) { $n = 0; foreach ( str_split( $letters ) as $c ) $n = $n * 26 + ord( $c ) - 64; return $n; }
	private static function letters( $n ) { $s = ''; while ( $n > 0 ) { $m = ( $n - 1 ) % 26; $s = chr( 65 + $m ) . $s; $n = intdiv( $n - $m - 1, 26 ); } return $s; }

	private function table_by_sheet( $sheet ) {
		foreach ( $this->tables as $name => $t ) if ( $t['sheet'] === $sheet ) return $name;
		return null;
	}

	private function json( $code, $data ) { return array( 'code' => $code, 'body' => json_encode( $data ) ); }

	public function __invoke( $method, $url, array $headers, $body ) {
		// トークン
		if ( strpos( $url, 'login.microsoftonline.com' ) !== false ) {
			$this->token_calls++;
			$this->calls[] = 'TOKEN';
			return $this->json( 200, array( 'access_token' => 'tok' . $this->token_calls, 'expires_in' => 3599 ) );
		}
		$auth = isset( $headers['Authorization'] ) ? substr( $headers['Authorization'], 7 ) : '';
		if ( in_array( $auth, $this->revoked, true ) ) return $this->json( 401, array( 'error' => array( 'code' => 'InvalidAuthenticationToken', 'message' => 'Access token has expired.' ) ) );

		$p     = parse_url( $url );
		// ファイルの情報（Excel の機能を使わない読み取り）
		if ( strpos( $p['path'], '/workbook/' ) === false ) {
			$this->calls[] = $method . ' ITEM ' . $p['path'];
			return $this->json( 200, array( 'id' => 'item', 'name' => 'test.xlsx' ) );
		}
		$path  = rawurldecode( substr( $p['path'], strpos( $p['path'], '/workbook/' ) + 10 ) );
		$query = array();
		if ( ! empty( $p['query'] ) ) parse_str( str_replace( '$', '__', $p['query'] ), $query );
		$this->calls[] = $method . ' ' . $path;
		$data = $body !== null ? json_decode( $body, true ) : null;

		// 失敗の差し込み（apply=true なら処理はしてから失敗を返す＝「書けたのに応答が失敗」）
		foreach ( $this->fail as $k => &$f ) {
			if ( $f['times'] > 0 && $f['method'] === $method && strpos( $path, $f['path'] ) !== false ) {
				$f['times']--;
				if ( $f['apply'] ) $this->handle( $method, $path, $data, $query );
				return $this->json( $f['code'], array( 'error' => array( 'code' => 'Mock' . $f['code'], 'message' => 'mock failure' ) ) );
			}
		}
		unset( $f );
		return $this->handle( $method, $path, $data, $query );
	}

	private function handle( $method, $path, $data, $query ) {
		if ( preg_match( '#^tables/([^/]+)/headerRowRange$#', $path, $m ) && $method === 'GET' ) {
			if ( ! isset( $this->tables[ $m[1] ] ) ) return $this->json( 404, array( 'error' => array( 'code' => 'ItemNotFound', 'message' => 'table not found' ) ) );
			return $this->json( 200, array( 'values' => array( $this->tables[ $m[1] ]['headers'] ) ) );
		}
		if ( preg_match( '#^tables/([^/]+)/dataBodyRange$#', $path, $m ) && $method === 'GET' ) {
			$t = $this->tables[ $m[1] ];
			$n = count( $t['rows'] );
			return $this->json( 200, array( 'address' => "'" . $t['sheet'] . "'!A2:" . self::letters( count( $t['headers'] ) ) . ( 1 + $n ), 'rowCount' => $n ) );
		}
		if ( preg_match( '#^tables/([^/]+)/rows$#', $path, $m ) && $method === 'POST' ) {
			$start = null;
			foreach ( $data['values'] as $line ) {
				if ( count( $line ) !== count( $this->tables[ $m[1] ]['headers'] ) ) return $this->json( 400, array( 'error' => array( 'code' => 'InvalidArgument', 'message' => 'width mismatch' ) ) );
				$i = $this->append( $m[1], $line );
				if ( $start === null ) $start = $i;
			}
			return $this->json( 201, array( 'index' => $start, 'values' => $data['values'] ) );
		}
		if ( preg_match( "#^worksheets/([^/]+)/range\\(address='([A-Z]+)(\\d+):([A-Z]+)(\\d+)'\\)$#", $path, $m ) ) {
			$name = $this->table_by_sheet( $m[1] );
			if ( ! $name ) return $this->json( 404, array( 'error' => array( 'code' => 'ItemNotFound', 'message' => 'sheet not found' ) ) );
			$t  = &$this->tables[ $name ];
			$c1 = self::col( $m[2] ) - 1; $r1 = (int) $m[3] - 2; $c2 = self::col( $m[4] ) - 1; $r2 = (int) $m[5] - 2;
			if ( $method === 'GET' ) {
				$values = array(); $fx = array();
				for ( $r = $r1; $r <= $r2; $r++ ) {
					$lv = array(); $lf = array();
					for ( $c = $c1; $c <= $c2; $c++ ) {
						$cell = $t['rows'][ $r ][ $c ];
						$lv[] = $cell['v'];
						$lf[] = $cell['f'] !== null ? $cell['f'] : $cell['v'];
					}
					$values[] = $lv; $fx[] = $lf;
				}
				return $this->json( 200, array( 'values' => $values, 'formulasR1C1' => $fx ) );
			}
			if ( $method === 'PATCH' ) {
				foreach ( array( 'values', 'formulasR1C1' ) as $prop ) {
					if ( ! isset( $data[ $prop ] ) ) continue;
					foreach ( $data[ $prop ] as $ri => $line ) {
						foreach ( $line as $ci => $v ) {
							if ( $v === null ) continue; // null＝触らない
							$cell = &$t['rows'][ $r1 + $ri ][ $c1 + $ci ];
							if ( $prop === 'values' ) { $cell['v'] = $v; $cell['f'] = null; }
							else { $cell['f'] = $v; $cell['v'] = '(計算値)'; }
							unset( $cell );
						}
					}
				}
				return $this->json( 200, array( 'address' => $m[0] ) );
			}
		}
		return $this->json( 400, array( 'error' => array( 'code' => 'Unsupported', 'message' => 'mock does not support ' . $method . ' ' . $path ) ) );
	}
}
