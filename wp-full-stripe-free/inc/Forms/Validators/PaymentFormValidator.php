<?php

namespace ThemeIsle\WPFullPay\Forms\Validators;

use ThemeIsle\WPFullPay\Forms\Models\BindingResult;
use ThemeIsle\WPFullPay\Forms\Models\PaymentFormModel;
use ThemeIsle\WPFullPay\Locale\Currencies;
use ThemeIsle\WPFullPay\Utils;

class PaymentFormValidator extends FormValidator {
	public function __construct( $loggerService ) {
		parent::__construct( $loggerService );
	}

	protected function validateFields( $bindingResult, $formModelObject ) {
		parent::validateFields( $bindingResult, $formModelObject );
		if ( $formModelObject instanceof PaymentFormModel ) {
			$this->validateProductPrice( $bindingResult, $formModelObject );

			if ( $formModelObject->isCustomAmountSelected() ) {
				$fieldName = $formModelObject::PARAM_WPFS_CUSTOM_AMOUNT_UNIQUE;
				$fieldId = Utils::generateFormElementId( $fieldName, $formModelObject->getFormHash() );
				$minimumAmount = Currencies::getMinimumCustomAmount( $formModelObject->getForm()->currency, (int) $formModelObject->getForm()->minimumPaymentAmount );
				if ( $this->isCustomAmountEmpty( $formModelObject->getCustomAmountUniqueValue() ) ) {
					$error =
						/* translators: Form field validation error message when custom amount is empty */
						__( 'Please enter an amount', 'wp-full-stripe-free' );
					$bindingResult->addFieldError( $fieldName, $fieldId, $error );
				} elseif ( is_null( $formModelObject->getAmount() ) || $formModelObject->getAmount() <= 0 ) {
					$error = $this->getInvalidCustomAmountMessage( $formModelObject->getForm() );
					$bindingResult->addFieldError( $fieldName, $fieldId, $error );
				} elseif ( $formModelObject->getAmount() < $minimumAmount ) {
					$error =
						/* translators: Form field validation error message when custom amount is less than the minimum payment amount */
						sprintf( __( 'The minimum payment amount is %s', 'wp-full-stripe-free' ), Currencies::formatByForm( $formModelObject->getForm(), $formModelObject->getForm()->currency, $minimumAmount, false, true ) );
					$bindingResult->addFieldError( $fieldName, $fieldId, $error );
				}
			}
		}
	}

	/**
	 * A form saved before #848 may sell a product without a fixed amount, which it can't charge. A global error, so the
	 * inline form creates no PaymentIntent for it either. Checkout completion doesn't check its result, so a session
	 * Stripe already charged is still recorded.
	 */
	private function validateProductPrice( BindingResult $bindingResult, PaymentFormModel $formModelObject ): void {
		if ( PaymentFormModel::sellsProduct( $formModelObject->getForm(), $formModelObject->getCustomAmountValue() ) && ! is_int( $formModelObject->getAmount() ) ) {
			$bindingResult->addGlobalError(
				/* translators: Error when the product chosen on a payment form has no fixed price */
				__( 'This product is not available. Please choose another product.', 'wp-full-stripe-free' )
			);
		}
	}
}
