<?php

namespace ThemeIsle\WPFullPay\Webhooks\Events;

use ThemeIsle\WPFullPay\Webhooks\EventProcessor;
use ThemeIsle\WPFullPay\Webhooks\LiveModeAwareEventProcessorContext;

class CustomerSubscriptionUpdated extends EventProcessor
{

	public function getType()
	{
		return \StripeWPFS\Stripe\Event::CUSTOMER_SUBSCRIPTION_UPDATED;
	}

	protected function processEvent($event, LiveModeAwareEventProcessorContext $context)
	{
		$previousAttributes = $this->getDataPreviousAttributes($event);
		if (!is_null($previousAttributes)) {
			/** @var \StripeWPFS\Stripe\Subscription $stripeSubscription */
			$stripeSubscription = $this->getDataObject($event);
			if (!is_null($stripeSubscription)) {
				$wpfsSubscriber = $this->findSubscriberByStripeSubscriptionId($stripeSubscription->id);
				if (isset($wpfsSubscriber)) {
					if ($previousAttributes->offsetExists('quantity')) {
						$this->db->updateSubscriber(
							$wpfsSubscriber->subscriberID,
							['quantity' => $stripeSubscription->quantity]
						);
					}
					if (isset($previousAttributes['items'])) {
						$this->warnOfInstallmentPlanChange($wpfsSubscriber, $stripeSubscription);
					}
				}
			}
		}
	}

	/**
	 * The portal doesn't change an installment plan's plan, but Stripe's own portal or dashboard can. The plan still
	 * ends after the payments of the plan sold, and the invoices of the change aren't counted as payments. This is
	 * accepted: Stripe's portal switches plans only when the merchant turns it on there, and this logs each change.
	 *
	 * @param object{chargeMaximumCount: int|numeric-string, planID: string} $wpfsSubscriber
	 * @param \StripeWPFS\Stripe\Subscription $stripeSubscription
	 */
	private function warnOfInstallmentPlanChange($wpfsSubscriber, $stripeSubscription): void
	{
		if ((int) $wpfsSubscriber->chargeMaximumCount <= 0) {
			return;
		}
		foreach ($stripeSubscription->items->data ?? [] as $item) {
			if (($item->price->id ?? null) === $wpfsSubscriber->planID) {
				return;
			}
		}

		$this->logger->warning(
			__FUNCTION__,
			sprintf(
				'The plan of subscription %1$s was changed in Stripe. It still ends after %2$d payments, and the invoices of the change are not counted as payments.',
				$stripeSubscription->id,
				(int) $wpfsSubscriber->chargeMaximumCount
			)
		);
	}

}
