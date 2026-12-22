<?php

namespace ThemeIsle\WPFullPay\Exceptions;

/**
 * An id that can't be a Stripe object's, refused before any request is made for it.
 */
class InvalidStripeIdException extends \InvalidArgumentException {
}
