<?php

namespace ThemeIsle\WPFullPay\Webhooks\Events;

use ThemeIsle\WPFullPay\Webhooks\InvoiceEventProcessor;
use ThemeIsle\WPFullPay\Webhooks\LiveModeAwareEventProcessorContext;

class InvoiceCreated extends InvoiceEventProcessor
{

	public function getType()
	{
		return \StripeWPFS\Stripe\Event::INVOICE_CREATED;
	}

	protected function processEvent($event, LiveModeAwareEventProcessorContext $context)
	{
		// Counted by the same rule as the payments, or a trial's invoice puts this count one ahead and a last
		// installment paid before it's created ends the period it paid for.
		$installment = self::isInstallmentInvoice($event->data->object);
		$this->processSubscribersOfInvoice($event, $event->data->object->lines->data, function ($wpfsSubscriber) use ($event, $context, $installment) {
			if ($installment && !$this->wasCountedWhenSaved($wpfsSubscriber, self::COUNTED_CREATED_MARK, $event->data->object)) {
				$this->updateSubscriberWithInvoiceAndEvent($wpfsSubscriber, $event);
				// Read again for the count just updated.
				$wpfsSubscriber = $this->findSubscriberByStripeSubscriptionId($wpfsSubscriber->stripeSubscriptionID);
			}
			// The end is checked on every delivery, so a redelivery retries an end that failed.

			// An invoice created after the last charge ends the subscription at once. Subscribers saved before #842 keep
			// the counts they had, a counted $0 invoice included: by decision, they aren't recounted from Stripe.
			if (
				$wpfsSubscriber->chargeMaximumCount > 0
				&& $wpfsSubscriber->chargeCurrentCount >= $wpfsSubscriber->chargeMaximumCount
				&& $wpfsSubscriber->invoiceCreatedCount > $wpfsSubscriber->chargeMaximumCount
			) {
				$this->endSubscription($wpfsSubscriber, $context, $this->getSubscriptionMetadataOfInvoice($event->data->object));
			}
		});
	}
}
