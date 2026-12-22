<?php

namespace ThemeIsle\WPFullPay\Customer;

use ThemeIsle\WPFullPay\Logging\Logger;
use ThemeIsle\WPFullPay\Stripe;
use ThemeIsle\WPFullPay\Utils;

/**
 * The paid invoice of a charged PaymentIntent. It is created with idempotency keys of the PaymentIntent, marked paid out
 * of band, and named on the PaymentIntent: a request or a webhook delivery finishing the charge again, also after
 * Stripe forgot the keys a day later, gets the same invoice.
 */
class PaymentIntentInvoice {

	/** Statuses of an invoice that can still be marked paid. */
	const PAYABLE_INVOICE_STATUSES = [ 'draft', 'open' ];

	/** @var Stripe */
	private $stripe;

	/** @var Logger */
	private $logger;

	/**
	 * @param Stripe $stripe
	 * @param Logger $logger
	 */
	public function __construct( $stripe, $logger ) {
		$this->stripe = $stripe;
		$this->logger = $logger;
	}

	/**
	 * Creates the invoice of a charged PaymentIntent and marks it paid. A request sent again for the same
	 * PaymentIntent, such as the final request of the form, gets the invoice the first one created back.
	 *
	 * @param CreateOneTimeInvoiceContext $ctx What the PaymentIntent charged.
	 * @param CreateOneTimeInvoiceOptions $options
	 * @param string|null $paymentIntentId
	 *
	 * @return \stdClass The paid invoice, decoded from Stripe's JSON.
	 * @throws \Exception
	 */
	public function createPaid( $ctx, $options, $paymentIntentId ) {
		$stripeInvoice = $this->create( $ctx, $options, $paymentIntentId );

		return $this->pay( $stripeInvoice->id, empty( $paymentIntentId ) ? null : self::payIdempotencyKey( $paymentIntentId ) );
	}

	/**
	 * The invoice named on the PaymentIntent, or a new one it then names, marked paid. Stripe charged the PaymentIntent,
	 * so a failure is logged and leaves the charge as it is.
	 *
	 * The invoice is named before it is paid: when naming it fails, it stays a draft, and a request sent after Stripe
	 * forgot the keys pays a new one, so a PaymentIntent never gets two paid invoices.
	 *
	 * @param CreateOneTimeInvoiceContext $ctx What the PaymentIntent charged.
	 * @param CreateOneTimeInvoiceOptions $options
	 * @param \StripeWPFS\Stripe\PaymentIntent|object $paymentIntent
	 * @param array<string,mixed> $metadata The PaymentIntent's metadata as Stripe returned it.
	 *
	 * @return \stdClass|null The paid invoice, null when it could not be created.
	 */
	public function findOrCreate( $ctx, $options, $paymentIntent, array $metadata ) {
		$namedInvoiceId = empty( $metadata[ Customer::METADATA_KEY_INVOICE_ID ] ) ? null : (string) $metadata[ Customer::METADATA_KEY_INVOICE_ID ];
		try {
			if ( is_null( $namedInvoiceId ) ) {
				$stripeInvoice = $this->create( $ctx, $options, $paymentIntent->id );
				$this->nameOnPaymentIntent( $paymentIntent, $stripeInvoice->id );
				$payIdempotencyKey = self::payIdempotencyKey( $paymentIntent->id );
			} else {
				$stripeInvoice = $this->stripe->retrieveInvoice( $namedInvoiceId );
				// Without the key: Stripe answers a key sent again with what it answered first for a day, a failed
				// payment included. Paying an invoice Stripe reads as unpaid can't pay it twice.
				$payIdempotencyKey = null;
			}

			// One named before a failed payment is paid now; one paid already, or voided in the dashboard, is kept.
			$paidStripeInvoice = in_array( $stripeInvoice->status ?? null, self::PAYABLE_INVOICE_STATUSES, true ) ?
				$this->pay( $stripeInvoice->id, $payIdempotencyKey ) :
				$stripeInvoice;
		} catch ( \Exception $ex ) {
			$this->logger->error( __FUNCTION__, sprintf( 'Cannot create the invoice of PaymentIntent %s.', $paymentIntent->id ), $ex );

			return null;
		}

		if ( isset( $paidStripeInvoice->total ) && (int) $paidStripeInvoice->total !== (int) $paymentIntent->amount ) {
			$this->logger->error(
				__FUNCTION__,
				sprintf( 'Invoice %1$s of PaymentIntent %2$s totals %3$d, but Stripe charged %4$d.', $paidStripeInvoice->id, $paymentIntent->id, (int) $paidStripeInvoice->total, (int) $paymentIntent->amount )
			);
		}

		return $paidStripeInvoice;
	}

	/**
	 * Gives a one-time donation its paid invoice once its bank debit settled. Its charge request found the debit still
	 * processing, and named the invoice's product on the PaymentIntent instead of invoicing it (#840). Both that request,
	 * after naming the product, and charge.succeeded call this, so the donation is invoiced whichever comes last. Both
	 * create the invoice from the PaymentIntent alone, with its idempotency keys, so the two get the same one. An invoice
	 * named already is read again, and paid when its payment failed before.
	 *
	 * @param string $paymentIntentId
	 * @return void
	 * @throws \Exception When the PaymentIntent cannot be read.
	 */
	public function invoiceDonationChargedAfterItsRequest( string $paymentIntentId ): void {
		$paymentIntent = $this->stripe->retrievePaymentIntent( $paymentIntentId );
		$metadata = Utils::getMetadataArray( $paymentIntent );
		$productName = (string) ( $metadata[ Customer::METADATA_KEY_INVOICE_WHEN_CHARGED ] ?? '' );
		if (
			'' === $productName
			|| ! isset( $metadata[ Customer::METADATA_KEY_DONATION_AMOUNT ] )
			|| \StripeWPFS\Stripe\PaymentIntent::STATUS_SUCCEEDED !== $paymentIntent->status
		) {
			return;
		}

		// What the request would have invoiced: the donation its save request set, and the rest as the fee.
		$invoiceContext = new CreateOneTimeInvoiceContext();
		$invoiceContext->stripeCustomerId = is_object( $paymentIntent->customer ) ? $paymentIntent->customer->id : $paymentIntent->customer;
		$invoiceContext->currency = $paymentIntent->currency;
		$invoiceContext->amount = (int) $metadata[ Customer::METADATA_KEY_DONATION_AMOUNT ];
		$invoiceContext->recoveryFee = max( 0, (int) $paymentIntent->amount - $invoiceContext->amount );
		$invoiceContext->productName = $productName;
		$invoiceContext->isStripeTax = false;

		$createInvoiceOptions = new CreateOneTimeInvoiceOptions();
		// Marked paid at once. Advanced automatically, Stripe would finalize it later and try to collect it.
		$createInvoiceOptions->autoAdvance = false;

		$this->findOrCreate( $invoiceContext, $createInvoiceOptions, $paymentIntent, $metadata );
	}

	/**
	 * Creates the invoice and its lines with keys of the PaymentIntent, so a request sent again doesn't create a second
	 * invoice. Accepted limitation, kept since #758: Stripe answers a key sent again with its first answer for a day, so
	 * when Stripe itself fails one of these writes, a retry that day fails too, and the charged payment stays recorded
	 * without an invoice. A key per attempt would risk a second invoice instead.
	 *
	 * @param CreateOneTimeInvoiceContext $ctx
	 * @param CreateOneTimeInvoiceOptions $options
	 * @param string|null $paymentIntentId
	 * @return \StripeWPFS\Stripe\Invoice The draft invoice.
	 * @throws \Exception
	 */
	private function create( $ctx, $options, $paymentIntentId ) {
		$options->idempotencyKey = empty( $paymentIntentId ) ? null : 'wpfs-invoice-' . $paymentIntentId;

		return $this->stripe->createInvoiceForOneTimePayment( $ctx, $options );
	}

	/**
	 * @param string $stripeInvoiceId
	 * @param string|null $idempotencyKey
	 * @return \stdClass The paid invoice.
	 * @throws \Exception
	 */
	private function pay( $stripeInvoiceId, $idempotencyKey ) {
		return $this->stripe->payInvoiceOutOfBand( $stripeInvoiceId, $idempotencyKey );
	}

	/**
	 * @param string $paymentIntentId
	 * @return string The idempotency key of the first payment of the PaymentIntent's invoice.
	 */
	private static function payIdempotencyKey( $paymentIntentId ): string {
		return 'wpfs-invoice-pay-' . $paymentIntentId;
	}

	/**
	 * Names the invoice on the PaymentIntent, writing only that key: Stripe merges metadata. Sent again, it writes the
	 * same value.
	 *
	 * @param \StripeWPFS\Stripe\PaymentIntent|object $paymentIntent
	 * @param string $invoiceId
	 * @return void
	 * @throws \Exception
	 */
	private function nameOnPaymentIntent( $paymentIntent, string $invoiceId ): void {
		$paymentIntentUpdate = new \stdClass();
		$paymentIntentUpdate->id = $paymentIntent->id;
		$paymentIntentUpdate->description = isset( $paymentIntent->description ) ? $paymentIntent->description : null;
		$paymentIntentUpdate->metadata = [ Customer::METADATA_KEY_INVOICE_ID => $invoiceId ];

		$this->stripe->updatePaymentIntent( $paymentIntentUpdate );
	}
}
