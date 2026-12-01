<?php
/**
 * CSV parsing and building for subscriber import/export.
 *
 * Licensed under the MIT License. See LICENSE for details.
 *
 * @package simplest-email-subscribe-and-notify
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure CSV helpers.
 */
class Sesan_Csv {

	/**
	 * Header aliases, compared after lowercasing and removing spaces, "_" and "-".
	 *
	 * @var array<string,string[]>
	 */
	private const ALIASES = array(
		'email'  => array( 'email', 'emailaddress', 'mail', 'subscriberemail' ),
		'first'  => array( 'firstname', 'first', 'givenname', 'fname' ),
		'last'   => array( 'lastname', 'last', 'surname', 'familyname', 'lname' ),
		'full'   => array( 'name', 'fullname', 'subscribername' ),
		'status' => array( 'status', 'subscriberstatus', 'state' ),
	);

	/**
	 * Normalize a header cell for alias comparison.
	 *
	 * @param string $header Raw header.
	 * @return string
	 */
	private static function norm_header( string $header ): string {
		$header = preg_replace( '/^\xEF\xBB\xBF/', '', $header );
		return str_replace( array( ' ', '_', '-' ), '', strtolower( trim( (string) $header ) ) );
	}

	/**
	 * Parse CSV contents into subscriber rows.
	 *
	 * @param string $contents Raw file contents.
	 * @return array{rows:array<int,array{email:string,first_name:string,last_name:string,status:string}>,error:string}
	 */
	public static function parse( string $contents ): array {
		$no_email = array(
			'rows'  => array(),
			'error' => __( 'No email column found. Add a header row with a column named "email".', 'simplest-email-subscribe-and-notify' ),
		);
		$contents = preg_replace( '/^\xEF\xBB\xBF/', '', $contents );
		$contents = (string) $contents;
		// Excel on Windows saves CSV as Windows-1252; convert anything that is not UTF-8.
		if ( function_exists( 'mb_check_encoding' ) && ! mb_check_encoding( $contents, 'UTF-8' ) ) {
			$contents = (string) mb_convert_encoding( $contents, 'UTF-8', 'Windows-1252' );
		}
		if ( '' === trim( $contents ) ) {
			return $no_email;
		}

		// strtok() skips leading blank lines, so this is the first non-blank line.
		$header_line = (string) strtok( $contents, "\r\n" );
		$counts      = array(
			','  => substr_count( $header_line, ',' ),
			';'  => substr_count( $header_line, ';' ),
			"\t" => substr_count( $header_line, "\t" ),
		);
		arsort( $counts );
		$delimiter = ',';
		if ( reset( $counts ) > 0 ) {
			$delimiter = (string) key( $counts );
		}
		// On a tie, prefer the comma.
		if ( $counts[ $delimiter ] === $counts[','] ) {
			$delimiter = ',';
		}

		$stream = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $stream ) {
			return $no_email;
		}
		fwrite( $stream, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		rewind( $stream );

		$map  = null;
		$rows = array();
		while ( true ) {
			$record = fgetcsv( $stream, 0, $delimiter, '"', '' );
			if ( false === $record ) {
				break;
			}
			if ( 1 === count( $record ) && null === $record[0] ) {
				continue;
			}
			if ( null === $map ) {
				$map = array();
				foreach ( $record as $i => $cell ) {
					$name = self::norm_header( (string) $cell );
					foreach ( self::ALIASES as $field => $aliases ) {
						if ( ! isset( $map[ $field ] ) && in_array( $name, $aliases, true ) ) {
							$map[ $field ] = $i;
						}
					}
				}
				if ( ! isset( $map['email'] ) ) {
					fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions
					return $no_email;
				}
				continue;
			}
			$get   = static function ( string $field ) use ( $map, $record ): string {
				return isset( $map[ $field ] ) && isset( $record[ $map[ $field ] ] ) ? trim( self::undefuse( (string) $record[ $map[ $field ] ] ) ) : '';
			};
			$email = $get( 'email' );
			$first = $get( 'first' );
			$last  = $get( 'last' );
			if ( ! isset( $map['first'] ) && isset( $map['full'] ) ) {
				if ( isset( $map['last'] ) ) {
					// "Name" beside "Surname" holds the first name.
					$first = $get( 'full' );
				} else {
					$parts = preg_split( '/\s+/', $get( 'full' ), 2 );
					$first = (string) ( $parts[0] ?? '' );
					$last  = (string) ( $parts[1] ?? '' );
				}
			}
			if ( '' === $email && '' === $first && '' === $last ) {
				continue;
			}
			$rows[] = array(
				'email'      => $email,
				'first_name' => $first,
				'last_name'  => $last,
				'status'     => strtolower( $get( 'status' ) ),
			);
		}
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return array(
			'rows'  => $rows,
			'error' => '',
		);
	}

	/**
	 * Undo cell(): strip one leading "'" when a formula character follows.
	 *
	 * @param string $value Cell value.
	 * @return string
	 */
	private static function undefuse( string $value ): string {
		if ( strlen( $value ) > 1 && "'" === $value[0] && false !== strpos( "=+-@\t\r", $value[1] ) ) {
			return substr( $value, 1 );
		}
		return $value;
	}

	/**
	 * Defuse spreadsheet formula injection in one cell.
	 *
	 * @param string $value Cell value.
	 * @return string
	 */
	public static function cell( string $value ): string {
		if ( '' !== $value && false !== strpos( "=+-@\t\r\n", $value[0] ) ) {
			return "'" . $value;
		}
		return $value;
	}

	/**
	 * Build the export file.
	 *
	 * @param object[] $subscribers Subscriber rows.
	 * @return string UTF-8 CSV with BOM.
	 */
	public static function build( array $subscribers ): string {
		$stream = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $stream ) {
			return '';
		}
		fputcsv( $stream, array( 'email', 'first_name', 'last_name', 'status', 'subscribed', 'confirmed' ), ',', '"', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		foreach ( $subscribers as $s ) {
			fputcsv( // phpcs:ignore WordPress.WP.AlternativeFunctions
				$stream,
				array_map(
					array( __CLASS__, 'cell' ),
					array(
						(string) $s->email,
						(string) $s->first_name,
						(string) $s->last_name,
						(string) $s->status,
						(string) $s->created_at,
						(string) $s->confirmed_at,
					)
				),
				',',
				'"',
				''
			);
		}
		rewind( $stream );
		$out = (string) stream_get_contents( $stream );
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return "\xEF\xBB\xBF" . $out;
	}
}
