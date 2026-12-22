<?php

namespace ThemeIsle\WPFullPay\Customer;

class CreateCustomerOptions {
	public $addMetadata;
	/** Save the PaymentMethod on the Customer as its default for future charges. */
	public bool $attachPaymentMethod = true;
	/** The customer a SetupIntent set the PaymentMethod up for, when it names one: no other may get the PaymentMethod. */
	public ?string $setUpForCustomerId = null;
	/** The SetupIntent of the card being saved: a retry of the save may use the customer the save created for the card. */
	public ?string $setupIntentId = null;
}
