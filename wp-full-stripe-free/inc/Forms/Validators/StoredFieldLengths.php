<?php

namespace ThemeIsle\WPFullPay\Forms\Validators;

use ThemeIsle\WPFullPay\Database;
use ThemeIsle\WPFullPay\Forms\Models\BindingResult;
use ThemeIsle\WPFullPay\Forms\Models\FormModel;
use ThemeIsle\WPFullPay\Utils;

/**
 * The customer's values the transaction rows store, which may not be longer than their columns: the row's insert would
 * fail once Stripe charged (#845). Counted in characters, as the columns are. Checked whether the form shows the field
 * or not, as a value posted anyway is stored too.
 */
class StoredFieldLengths {

	/**
	 * Adds an error for each value longer than its column, unless its field has one already.
	 *
	 * @param BindingResult $bindingResult
	 * @param FormModel $formModel
	 * @return bool Whether a value was too long.
	 */
	public static function addErrors( $bindingResult, $formModel ): bool {
		$isTooLong = false;
		foreach ( self::getStoredValues( $formModel ) as $fieldName => list( $value, $column ) ) {
			$maxLength = Database::CUSTOMER_TEXT_COLUMN_WIDTHS[ $column ];
			if ( mb_strlen( (string) $value ) <= $maxLength ) {
				continue;
			}

			$isTooLong = true;
			if ( ! $bindingResult->hasFieldErrors( $fieldName ) ) {
				$fieldId = Utils::generateFormElementId( $fieldName, $formModel->getFormHash() );
				/* translators: Form field validation error message when a value is too long. %d: the most characters allowed */
				$error = sprintf( __( 'Please enter at most %d characters', 'wp-full-stripe-free' ), $maxLength );
				$bindingResult->addFieldError( $fieldName, $fieldId, $error );
			}
		}

		return $isTooLong;
	}

	/**
	 * @param FormModel $formModel
	 * @return array<string,array{0:mixed,1:string}> The posted value of each field, and the column that stores it.
	 */
	private static function getStoredValues( $formModel ): array {
		return [
			FormModel::PARAM_WPFS_CARD_HOLDER_NAME => [ $formModel->getCardHolderName(), 'name' ],
			FormModel::PARAM_WPFS_CARD_HOLDER_PHONE => [ $formModel->getCardHolderPhone(), 'phoneNumber' ],
			FormModel::PARAM_WPFS_BILLING_NAME => [ $formModel->getBillingName(), 'billingName' ],
			FormModel::PARAM_WPFS_BILLING_ADDRESS_LINE_1 => [ $formModel->getBillingAddressLine1(), 'addressLine1' ],
			FormModel::PARAM_WPFS_BILLING_ADDRESS_LINE_2 => [ $formModel->getBillingAddressLine2(), 'addressLine2' ],
			FormModel::PARAM_WPFS_BILLING_ADDRESS_CITY => [ $formModel->getBillingAddressCity(), 'addressCity' ],
			FormModel::PARAM_WPFS_BILLING_ADDRESS_STATE => [ $formModel->getBillingAddressState(), 'addressState' ],
			FormModel::PARAM_WPFS_BILLING_ADDRESS_ZIP => [ $formModel->getBillingAddressZip(), 'addressZip' ],
			FormModel::PARAM_WPFS_SHIPPING_NAME => [ $formModel->getShippingName(), 'shippingName' ],
			FormModel::PARAM_WPFS_SHIPPING_ADDRESS_LINE_1 => [ $formModel->getShippingAddressLine1(), 'shippingAddressLine1' ],
			FormModel::PARAM_WPFS_SHIPPING_ADDRESS_LINE_2 => [ $formModel->getShippingAddress( false )[ FormModel::ARRAY_KEY_ADDRESS_LINE_2 ] ?? null, 'shippingAddressLine2' ],
			FormModel::PARAM_WPFS_SHIPPING_ADDRESS_CITY => [ $formModel->getShippingAddressCity(), 'shippingAddressCity' ],
			FormModel::PARAM_WPFS_SHIPPING_ADDRESS_STATE => [ $formModel->getShippingAddressState(), 'shippingAddressState' ],
			FormModel::PARAM_WPFS_SHIPPING_ADDRESS_ZIP => [ $formModel->getShippingAddressZip(), 'shippingAddressZip' ],
		];
	}
}
