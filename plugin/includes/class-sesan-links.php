<?php
/**
 * HMAC-signed subscriber links.
 *
 * @package simplest-email-subscribe-and-notify
 *
 * Licensed under the MIT License. See LICENSE for details.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds and verifies signed URLs.
 */
class Sesan_Links {

	const ACTIONS = array( 'confirm', 'change', 'manage', 'unsubscribe' );

	/**
	 * Compute a signature.
	 *
	 * @param string $action  Action.
	 * @param int    $sid     Subscriber ID.
	 * @param string $payload Payload.
	 * @param int    $exp     Expiry timestamp or 0.
	 * @param string $secret  Subscriber secret.
	 * @return string
	 */
	private static function sign( string $action, int $sid, string $payload, int $exp, string $secret ): string {
		return hash_hmac( 'sha256', "$action|$sid|$payload|$exp", wp_salt( 'auth' ) . $secret );
	}

	/**
	 * Build a signed URL.
	 *
	 * @param string $action  confirm|change|manage|unsubscribe.
	 * @param object $sub     Subscriber.
	 * @param string $payload Optional payload (raw).
	 * @return string
	 */
	public static function url( string $action, object $sub, string $payload = '' ): string {
		$expires = in_array( $action, array( 'confirm', 'change' ), true );
		$exp     = $expires ? time() + 48 * HOUR_IN_SECONDS : 0;
		$sid     = (int) $sub->id;

		return add_query_arg(
			array(
				'sesan_action' => $action,
				'sesan_sid'    => $sid,
				'sesan_p'      => rawurlencode( $payload ),
				'sesan_exp'    => $exp,
				'sesan_sig'    => self::sign( $action, $sid, $payload, $exp, $sub->secret ),
			),
			home_url( '/' )
		);
	}

	/**
	 * Verify link arguments.
	 *
	 * @param array $args Keys sesan_action, sesan_sid, sesan_p, sesan_exp, sesan_sig.
	 * @return object|null The subscriber, or null if invalid.
	 */
	public static function verify( array $args ): ?object {
		foreach ( array( 'sesan_action', 'sesan_sid', 'sesan_exp', 'sesan_sig' ) as $key ) {
			if ( ! isset( $args[ $key ] ) || ! is_scalar( $args[ $key ] ) ) {
				return null;
			}
		}
		$payload = isset( $args['sesan_p'] ) && is_scalar( $args['sesan_p'] ) ? (string) $args['sesan_p'] : '';
		$action  = (string) $args['sesan_action'];
		$sid     = (int) $args['sesan_sid'];
		$exp     = (int) $args['sesan_exp'];

		if ( ! in_array( $action, self::ACTIONS, true ) ) {
			return null;
		}
		$sub = Sesan_Subscribers::find( $sid );
		if ( ! $sub ) {
			return null;
		}
		if ( ! hash_equals( self::sign( $action, $sid, $payload, $exp, $sub->secret ), (string) $args['sesan_sig'] ) ) {
			return null;
		}
		if ( in_array( $action, array( 'confirm', 'change' ), true ) ) {
			if ( 0 === $exp || $exp < time() ) {
				return null;
			}
		} elseif ( 0 !== $exp ) {
			return null;
		}
		return $sub;
	}
}
