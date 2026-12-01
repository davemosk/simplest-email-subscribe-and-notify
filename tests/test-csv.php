<?php
/**
 * CSV parse/build tests.
 *
 * @package simplest-email-subscribe-and-notify
 * License: MIT
 */

/**
 * Tests for Sesan_Csv.
 */
class Sesan_Test_Csv extends WP_UnitTestCase {

	/**
	 * Comma file with aliased headers.
	 */
	public function test_parse_comma_with_header_aliases() {
		$r = Sesan_Csv::parse( "E-Mail,First_Name,SURNAME\na@example.com,Ann,Lee\nb@example.com,Bob,\n" );
		$this->assertSame( '', $r['error'] );
		$this->assertSame(
			array(
				array(
					'email'      => 'a@example.com',
					'first_name' => 'Ann',
					'last_name'  => 'Lee',
					'status'     => '',
				),
				array(
					'email'      => 'b@example.com',
					'first_name' => 'Bob',
					'last_name'  => '',
					'status'     => '',
				),
			),
			$r['rows']
		);
	}

	/**
	 * Semicolon, BOM and CRLF.
	 */
	public function test_parse_semicolon_bom_crlf() {
		$r = Sesan_Csv::parse( "\xEF\xBB\xBFemail;fname;lname\r\na@example.com;Ann;Lee\r\n" );
		$this->assertSame( '', $r['error'] );
		$this->assertCount( 1, $r['rows'] );
		$this->assertSame( 'a@example.com', $r['rows'][0]['email'] );
		$this->assertSame( 'Ann', $r['rows'][0]['first_name'] );
		$r = Sesan_Csv::parse( "email\tgiven name\na@example.com\tAnn\n" );
		$this->assertSame( 'Ann', $r['rows'][0]['first_name'] );
	}

	/**
	 * Quoted delimiters and newlines survive.
	 */
	public function test_parse_quoted_delimiter_and_newline() {
		$r = Sesan_Csv::parse( "email,first,last\na@example.com,\"Ann, Jr\",\"Li\nee\"\n" );
		$this->assertCount( 1, $r['rows'] );
		$this->assertSame( 'Ann, Jr', $r['rows'][0]['first_name'] );
		$this->assertSame( "Li\nee", $r['rows'][0]['last_name'] );
	}

	/**
	 * Full name split at the first space.
	 */
	public function test_parse_full_name_split() {
		$r = Sesan_Csv::parse( "email,name\na@example.com,Ann Marie Lee\nb@example.com,Cher\n" );
		$this->assertSame( 'Ann', $r['rows'][0]['first_name'] );
		$this->assertSame( 'Marie Lee', $r['rows'][0]['last_name'] );
		$this->assertSame( 'Cher', $r['rows'][1]['first_name'] );
		$this->assertSame( '', $r['rows'][1]['last_name'] );
	}

	/**
	 * Full name ignored when first/last exist.
	 */
	public function test_parse_full_name_ignored_when_first_last_present() {
		$r = Sesan_Csv::parse( "email,name,first name,last name\na@example.com,Zed Zed,Ann,Lee\n" );
		$this->assertSame( 'Ann', $r['rows'][0]['first_name'] );
		$this->assertSame( 'Lee', $r['rows'][0]['last_name'] );
	}

	/**
	 * Status column aliases, lowercased and trimmed.
	 */
	public function test_parse_status_column() {
		$r = Sesan_Csv::parse( "email,Subscriber Status\na@example.com, Active \nb@example.com,PENDING\nc@example.com,\n" );
		$this->assertSame( array( 'active', 'pending', '' ), array_column( $r['rows'], 'status' ) );
		$r = Sesan_Csv::parse( "email;state\na@example.com;C\n" );
		$this->assertSame( 'c', $r['rows'][0]['status'] );
		$r = Sesan_Csv::parse( "email,status\na@example.com,unsubscribed\n" );
		$this->assertSame( 'unsubscribed', $r['rows'][0]['status'] );
	}

	/**
	 * A full-name column beside a last-name column is the first name, unsplit.
	 */
	public function test_parse_full_name_with_last_is_first_name() {
		$r = Sesan_Csv::parse( "Email;Name;Surname\na@x.com;Aroha;Te Whare\n" );
		$this->assertSame( 'Aroha', $r['rows'][0]['first_name'] );
		$this->assertSame( 'Te Whare', $r['rows'][0]['last_name'] );
		$r = Sesan_Csv::parse( "email,name,surname\na@x.com,Ann Marie,Lee\n" );
		$this->assertSame( 'Ann Marie', $r['rows'][0]['first_name'] );
		$this->assertSame( 'Lee', $r['rows'][0]['last_name'] );
	}

	/**
	 * Windows-1252 files are converted to UTF-8.
	 */
	public function test_parse_converts_windows_1252() {
		$r = Sesan_Csv::parse( "email,first_name\na@example.com,Jos\xE9\n" );
		$this->assertSame( 'José', $r['rows'][0]['first_name'] );
		$r = Sesan_Csv::parse( "email,first_name\na@example.com,\x93Bo\x94\n" );
		$this->assertSame( "\u{201C}Bo\u{201D}", $r['rows'][0]['first_name'] );
	}

	/**
	 * Import undoes export's formula defusing.
	 */
	public function test_build_parse_round_trips_defused_cells() {
		$out = Sesan_Csv::build(
			array(
				(object) array(
					'email'        => '-joe@example.com',
					'first_name'   => '=Bob',
					'last_name'    => '@Lee',
					'status'       => 'active',
					'created_at'   => '2026-01-02 03:04:05',
					'confirmed_at' => '',
				),
			)
		);
		$this->assertStringContainsString( "'-joe@example.com", $out );
		$r = Sesan_Csv::parse( $out );
		$this->assertSame( '-joe@example.com', $r['rows'][0]['email'] );
		$this->assertSame( '=Bob', $r['rows'][0]['first_name'] );
		$this->assertSame( '@Lee', $r['rows'][0]['last_name'] );
		$this->assertNotFalse( is_email( $r['rows'][0]['email'] ) );
	}

	/**
	 * A leading quote not followed by a formula character is kept.
	 */
	public function test_parse_keeps_plain_leading_quote() {
		$r = Sesan_Csv::parse( "email,first_name\na@example.com,'quoted\n" );
		$this->assertSame( "'quoted", $r['rows'][0]['first_name'] );
	}

	/**
	 * Blank lines before the header are skipped and the delimiter comes from the header.
	 */
	public function test_parse_skips_leading_blank_lines() {
		$r = Sesan_Csv::parse( "\xEF\xBB\xBF\r\n\nemail;first_name\na@example.com;Ann, Jr\n" );
		$this->assertSame( '', $r['error'] );
		$this->assertSame( 'a@example.com', $r['rows'][0]['email'] );
		$this->assertSame( 'Ann, Jr', $r['rows'][0]['first_name'] );
	}

	/**
	 * Missing email column.
	 */
	public function test_parse_no_email_column_error() {
		$r = Sesan_Csv::parse( "name,city\nAnn,X\n" );
		$this->assertSame( array(), $r['rows'] );
		$this->assertSame( 'No email column found. Add a header row with a column named "email".', $r['error'] );
		$r = Sesan_Csv::parse( '' );
		$this->assertNotSame( '', $r['error'] );
	}

	/**
	 * Blank lines are skipped.
	 */
	public function test_parse_skips_blank_lines() {
		$r = Sesan_Csv::parse( "email\n\na@example.com\n\r\n,\nb@example.com\n\n" );
		$this->assertSame( array( 'a@example.com', 'b@example.com' ), array_column( $r['rows'], 'email' ) );
	}

	/**
	 * Non-ASCII names.
	 */
	public function test_parse_non_ascii_names() {
		$r = Sesan_Csv::parse( "email,first_name\na@example.com,Märtä\nb@example.com,Hēmi\n" );
		$this->assertSame( 'Märtä', $r['rows'][0]['first_name'] );
		$this->assertSame( 'Hēmi', $r['rows'][1]['first_name'] );
	}

	/**
	 * Data provider for cell().
	 *
	 * @return array
	 */
	public function cell_provider(): array {
		return array(
			'equals' => array( '=1+1', "'=1+1" ),
			'plus'   => array( '+1', "'+1" ),
			'minus'  => array( '-1', "'-1" ),
			'at'     => array( '@SUM(A1)', "'@SUM(A1)" ),
			'tab'    => array( "\tx", "'\tx" ),
			'cr'     => array( "\rx", "'\rx" ),
			'lf'     => array( "\nx", "'\nx" ),
			'normal' => array( 'Ann', 'Ann' ),
			'empty'  => array( '', '' ),
		);
	}

	/**
	 * Formula prefixes defused.
	 *
	 * @dataProvider cell_provider
	 * @param string $in  Input.
	 * @param string $out Expected.
	 */
	public function test_cell_defuses_formula_prefixes( string $in, string $out ) {
		$this->assertSame( $out, Sesan_Csv::cell( $in ) );
	}

	/**
	 * Header, BOM and quoting.
	 */
	public function test_build_header_bom_and_quoting() {
		$out = Sesan_Csv::build(
			array(
				(object) array(
					'email'        => 'a@example.com',
					'first_name'   => 'Ann, "A"',
					'last_name'    => '=evil',
					'status'       => 'active',
					'created_at'   => '2026-01-02 03:04:05',
					'confirmed_at' => null,
				),
			)
		);
		$this->assertSame( "\xEF\xBB\xBF", substr( $out, 0, 3 ) );
		$lines = explode( "\n", substr( $out, 3 ) );
		$this->assertSame( 'email,first_name,last_name,status,subscribed,confirmed', $lines[0] );
		$this->assertSame( 'a@example.com,"Ann, ""A""",\'=evil,active,"2026-01-02 03:04:05",', $lines[1] );
	}
}
