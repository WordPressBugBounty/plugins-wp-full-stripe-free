<?php

namespace ThemeIsle\WPFullPay\Exceptions;

use ThemeIsle\WPFullPay\Forms\FormTypes;
use ThemeIsle\WPFullPay\Utils;

/**
 * A one-time or subscription form was saved with a Stripe price that has no fixed amount, such as one the customer
 * chooses the amount of, or one priced in fractions of a cent, which forms can't sell (#848). Such forms were saved
 * before the form editor refused them.
 *
 * Its message is for the site admin. Visitors get the usual shortcode error.
 */
class ProductWithoutFixedPriceException extends \Exception {

	/** @var string Where the admin edits the form. */
	private $editUrl;

	public function __construct( string $productName, string $editUrl ) {
		parent::__construct(
			sprintf(
				/* translators: Shown to the site admin instead of a form selling a Stripe price without a fixed amount. %s: product name */
				__( '“%s” has no fixed price in Stripe (for example, the customer chooses what to pay). Edit the form and choose a price with a fixed amount.', 'wp-full-stripe-free' ),
				$productName
			)
		);

		$this->editUrl = $editUrl;
	}

	/**
	 * @param object $form Form record from the database.
	 * @param string $productName The product or plan without a fixed price.
	 */
	public static function forForm( $form, string $productName ): self {
		$formType = FormTypes::get( Utils::getFormType( $form ) );

		return new self( $productName, Utils::getFormEditUrl( Utils::getFormId( $form ), $formType->type, $formType->layout ) );
	}

	public function getEditUrl(): string {
		return $this->editUrl;
	}
}
