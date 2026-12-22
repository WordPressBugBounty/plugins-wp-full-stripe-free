<?php

namespace ThemeIsle\WPFullPay;

/**
 * The format of the ids Stripe generates: a prefix naming the object, an underscore, then letters, digits and
 * underscores. Live, test, test clock and connected account objects share it.
 */
final class StripeId {

	/** The longest id Stripe gives. */
	const MAX_LENGTH = 255;

	/**
	 * Whether a value is an id Stripe generated for one of the given kinds of object.
	 *
	 * @param mixed  $id          The value to check.
	 * @param string ...$prefixes The object prefixes the id may have, without the underscore, such as 'pi' or 'evt'.
	 * @return bool
	 * @phpstan-assert-if-true non-empty-string $id
	 */
	public static function matches( $id, string ...$prefixes ): bool {
		if ( ! is_string( $id ) || '' === $id || strlen( $id ) > self::MAX_LENGTH || empty( $prefixes ) ) {
			return false;
		}

		$alternatives = implode(
			'|',
			array_map(
				static function ( string $prefix ): string {
					return preg_quote( $prefix, '/' );
				},
				$prefixes
			)
		);

		return 1 === preg_match( '/^(?:' . $alternatives . ')_[A-Za-z0-9_]+$/D', $id );
	}
}
