<?php

namespace ThemeIsle\WPFullPay\Webhooks;

use ThemeIsle\WPFullPay\Logging\Logger;
use ThemeIsle\WPFullPay\Main;
use ThemeIsle\WPFullPay\Stripe;

abstract class InvoiceEventProcessor extends EventProcessor
{

	const INVOICE_ITEM_TYPE_SUBSCRIPTION = 'subscription';

	/** Marks a first invoice counted as created when its subscriber was saved, in the subscriber's processed event IDs. */
	const COUNTED_CREATED_MARK = 'invoice-created:';

	/** Marks a first invoice counted as paid when its subscriber was saved, in the subscriber's processed event IDs. */
	const COUNTED_PAID_MARK = 'invoice-paid:';

	protected function findSubscriptionIdInLine($event, $line)
	{
		$stripeSubscriptionId = null;
		$stripeSubscriptionIdSource = null;
		if ($this->isEventApiVersionAtLeast($event, self::STRIPE_API_VERSION_2018_05_21)) {
			if (self::isSubscriptionLine($line)) {
				$stripeSubscriptionId = $line->parent->subscription_item_details->subscription ?? $line->subscription;
				$stripeSubscriptionIdSource = 'subscription';
			}
		} else {
			$stripeSubscriptionId = $line->id;
			$stripeSubscriptionIdSource = 'id';
		}

		$this->logger->debug(__FUNCTION__, "api_version={$event->api_version}, stripe_subscription_id={$stripeSubscriptionId}, stripe_subscription_id_source={$stripeSubscriptionIdSource}");

		return $stripeSubscriptionId;
	}

	/**
	 * Compares the date part only: suffixed versions like 2025-06-30.basil make strtotime() return false.
	 *
	 * @param \StripeWPFS\Stripe\Event $event
	 * @param string $version Y-m-d API version.
	 */
	private function isEventApiVersionAtLeast(\StripeWPFS\Stripe\Event $event, string $version): bool
	{
		return strcmp(substr((string) $event->api_version, 0, 10), $version) >= 0;
	}

	/**
	 * Basil (2025-03-31) moved the line type and subscription under `parent`.
	 *
	 * @param object $line An invoice line, as a webhook or the subscription's creation returned it.
	 */
	private static function isSubscriptionLine(object $line): bool
	{
		return isset($line->parent->subscription_item_details)
			|| self::INVOICE_ITEM_TYPE_SUBSCRIPTION === ($line->type ?? null);
	}

	/**
	 * Whether the invoice bills one of its subscription's periods, which the subscriber's counts and charge limit
	 * count. A renewal does. A first invoice does when it charges for the period: a trial, or a billing anchor
	 * without proration, bills it $0. An invoice for a change of plan, sent by hand or at a usage threshold bills
	 * none. Invoices without a billing reason, of API versions before 2018-05-21, count as they always did, as do those
	 * with the legacy `subscription` reason, which Stripe no longer uses since May 2018.
	 *
	 * @param object $invoice An invoice, as a webhook or the subscription's creation returned it.
	 */
	public static function isInstallmentInvoice(object $invoice): bool
	{
		$billingReason = $invoice->billing_reason ?? null;
		if (
			is_null($billingReason)
			|| \StripeWPFS\Stripe\Invoice::BILLING_REASON_SUBSCRIPTION === $billingReason
			|| \StripeWPFS\Stripe\Invoice::BILLING_REASON_SUBSCRIPTION_CYCLE === $billingReason
		) {
			return true;
		}
		if (\StripeWPFS\Stripe\Invoice::BILLING_REASON_SUBSCRIPTION_CREATE !== $billingReason) {
			return false;
		}

		foreach ($invoice->lines->data ?? [] as $line) {
			// A line's amount is before its discounts and the customer's credit, so a free coupon still bills the period.
			if (self::isSubscriptionLine($line) && 0 !== (int) ($line->amount ?? 0)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The counts a subscriber is saved with. Stripe charges a saved card while it creates the subscription, and the
	 * first invoice's webhooks can come before the subscriber is saved and find none, so it's counted here instead.
	 * Its marks keep a later delivery from counting it again.
	 *
	 * @param object|null $invoice The subscription's first invoice, as creating the subscription returned it.
	 * @param bool $paidSince Whether its payment succeeded since $invoice was read.
	 *
	 * @return array{invoiceCreatedCount?: int, chargeCurrentCount?: int, processedStripeEventIDs?: string} None for
	 *         an invoice that bills no installment.
	 */
	public static function countsOfFirstInvoice(?object $invoice, bool $paidSince = false): array
	{
		if (is_null($invoice) || empty($invoice->id) || !self::isInstallmentInvoice($invoice)) {
			return [];
		}

		$counts = ['invoiceCreatedCount' => 1];
		$marks = [self::COUNTED_CREATED_MARK . $invoice->id];
		if ($paidSince || \StripeWPFS\Stripe\Invoice::STATUS_PAID === ($invoice->status ?? null)) {
			$counts['chargeCurrentCount'] = 1;
			$marks[] = self::COUNTED_PAID_MARK . $invoice->id;
		}

		return $counts + ['processedStripeEventIDs' => (string) wp_json_encode($marks)];
	}

	/**
	 * Whether the subscriber was saved with the invoice counted already, by countsOfFirstInvoice().
	 *
	 * @param object{processedStripeEventIDs: string|null} $wpfsSubscriber
	 * @param self::COUNTED_CREATED_MARK|self::COUNTED_PAID_MARK $mark
	 * @param object $invoice The event's invoice.
	 */
	protected function wasCountedWhenSaved($wpfsSubscriber, string $mark, object $invoice): bool
	{
		$processedStripeEventIDs = json_decode((string) ($wpfsSubscriber->processedStripeEventIDs ?? ''));

		return is_array($processedStripeEventIDs) && in_array($mark . $invoice->id, $processedStripeEventIDs, true);
	}

	/**
	 * Hands the subscriber of each subscription line to $process, unless its subscription has ended or been
	 * cancelled. A line of a subscription not recorded yet records the event on its Checkout submission instead.
	 *
	 * @param \StripeWPFS\Stripe\Event $event
	 * @param iterable<\StripeWPFS\Stripe\InvoiceLineItem> $lines The lines of the event's invoice.
	 * @param callable(object): void $process Receives the subscriber.
	 */
	protected function processSubscribersOfInvoice(\StripeWPFS\Stripe\Event $event, iterable $lines, callable $process): void
	{
		foreach ($lines as $line) {
			$stripeSubscriptionId = $this->findSubscriptionIdInLine($event, $line);
			$this->logger->debug(__FUNCTION__, "stripeSubscriptionId=$stripeSubscriptionId");
			if (is_null($stripeSubscriptionId)) {
				continue;
			}

			$wpfsSubscriber = $this->findSubscriberByStripeSubscriptionId($stripeSubscriptionId);
			if (!isset($wpfsSubscriber)) {
				$this->updatePopupFormSubmitOfLine($event, $line);
			} elseif (Main::SUBSCRIBER_STATUS_ENDED === $wpfsSubscriber->status || Main::SUBSCRIBER_STATUS_CANCELLED === $wpfsSubscriber->status) {
				$this->logger->debug(__FUNCTION__, "subscription status is 'ended' or 'cancelled', skip");
			} else {
				$process($wpfsSubscriber);
			}
		}
	}

	/**
	 * @param \StripeWPFS\Stripe\Event $event
	 * @param \StripeWPFS\Stripe\InvoiceLineItem $line
	 */
	private function updatePopupFormSubmitOfLine(\StripeWPFS\Stripe\Event $event, $line): void
	{
		$submitHash = $this->findSubmitHashInLine($event, $line);
		$this->logger->debug(__FUNCTION__, "subscription not found, submitHash=$submitHash");

		$popupFormSubmit = is_null($submitHash) ? null : $this->findPopupFormSubmitByHash($submitHash);
		if (!is_null($popupFormSubmit)) {
			$this->updatePopupFormSubmitWithEvent($popupFormSubmit, $event);
		}
	}

	/**
	 * @param \StripeWPFS\Stripe\Event $event
	 * @param \StripeWPFS\Stripe\InvoiceLineItem $line
	 *
	 * @return string|null
	 */
	protected function findSubmitHashInLine($event, $line)
	{
		$submitHash = null;
		if ($this->isEventApiVersionAtLeast($event, self::STRIPE_API_VERSION_2018_05_21)) {
			if (self::isSubscriptionLine($line)) {
				if (isset($line->metadata) && isset($line->metadata->client_reference_id)) {
					$submitHash = $line->metadata->client_reference_id;
				}
			}
		}

		return $submitHash;
	}

	/**
	 * @param $submitHash
	 *
	 * @return array|null|object|void
	 */
	protected function findPopupFormSubmitByHash($submitHash)
	{
		return $this->db->findPopupFormSubmitByHash($submitHash);
	}

	/**
	 * @param $popupFormSubmit
	 * @param \StripeWPFS\Stripe\Event $stripeEvent
	 *
	 * @return bool|int
	 */
	protected function updatePopupFormSubmitWithEvent($popupFormSubmit, \StripeWPFS\Stripe\Event $stripeEvent)
	{
		$hash = $popupFormSubmit->hash;

		// The subscriber counts these events once it's recorded.
		return $this->addEventID(
			$popupFormSubmit->relatedStripeEventIDs ?? '',
			$stripeEvent,
			function ($relatedStripeEventIDs, $readStripeEventIDs) use ($hash, $stripeEvent) {
				$this->logger->debug('updatePopupFormSubmitWithEvent', sprintf('Updating PopupFormSubmit \'%s\' with event ID \'%s\'', $hash, $stripeEvent->id));

				return $this->db->updatePopupFormSubmitWithEvent($hash, $relatedStripeEventIDs, $readStripeEventIDs);
			},
			function () use ($hash) {
				$popupFormSubmit = $this->findPopupFormSubmitByHash($hash);

				return is_null($popupFormSubmit) ? null : ($popupFormSubmit->relatedStripeEventIDs ?? '');
			}
		);
	}

	/**
	 * The snapshot of its subscription's metadata an invoice carries: under parent since API version
	 * 2025-03-31.basil, at the top level before.
	 *
	 * @param object $invoice
	 * @return object|null
	 */
	protected function getSubscriptionMetadataOfInvoice($invoice)
	{
		if (isset($invoice->parent->subscription_details->metadata)) {
			return $invoice->parent->subscription_details->metadata;
		}

		return isset($invoice->subscription_details->metadata) ? $invoice->subscription_details->metadata : null;
	}

	/**
	 * @param $wpfsSubscriber
	 * @param LiveModeAwareEventProcessorContext $context
	 * @param object|array<string,mixed>|null $subscriptionMetadata Metadata of the ended subscription, when the event carries it.
	 *
	 * @throws \Exception
	 */
	protected function endSubscription($wpfsSubscriber, LiveModeAwareEventProcessorContext $context, $subscriptionMetadata = null)
	{
		// Cancelled first, so that it isn't billed again while a Stripe failure, here or in the receipt, fails the
		// delivery before the subscription is ended. The retry finds it cancelled and finishes the rest.
		$stripeSubscription = $context->getStripe()->retrieveSubscription($wpfsSubscriber->stripeSubscriptionID);
		if (
			(!isset($stripeSubscription->status) || \StripeWPFS\Stripe\Subscription::STATUS_CANCELED !== $stripeSubscription->status)
			&& !$context->getStripe()->cancelSubscription($wpfsSubscriber->stripeCustomerID, $wpfsSubscriber->stripeSubscriptionID, false, $stripeSubscription)
		) {
			throw new \Exception("Cannot cancel subscription '{$wpfsSubscriber->stripeSubscriptionID}'.");
		}

		$receipt = $this->createSubscriptionEndedReceipt($wpfsSubscriber, $context, $subscriptionMetadata, $stripeSubscription);
		// Another delivery that ended it meanwhile sends the email.
		if ($this->db->endSubscription($wpfsSubscriber->stripeSubscriptionID)) {
			$this->sendSubscriptionEndedReceipt($receipt);
		}
	}

	/**
	 * Lets the customer keep the period they just paid for: Stripe cancels the
	 * subscription when the current period ends, and the resulting
	 * customer.subscription.deleted event marks the local record as ended.
	 * A subscription Stripe already cancels is left as it is, so a redelivery can retry a scheduling that failed.
	 *
	 * @param object $wpfsSubscriber
	 * @param LiveModeAwareEventProcessorContext $context
	 *
	 * @throws \Exception
	 */
	protected function scheduleSubscriptionEnd(object $wpfsSubscriber, LiveModeAwareEventProcessorContext $context): void
	{
		$stripeSubscription = $context->getStripe()->retrieveSubscription($wpfsSubscriber->stripeSubscriptionID);
		self::cancelAtPeriodEnd($context->getStripe(), $wpfsSubscriber->stripeCustomerID, $wpfsSubscriber->stripeSubscriptionID, $stripeSubscription, $this->logger);
	}

	/**
	 * Schedules the end of a subscription saved with the payment that reaches its limit counted, as a counted payment
	 * does: that payment's webhook came before the subscriber was saved and found none, so nothing else schedules it
	 * (#842). A failure is logged, not thrown: the payment is taken, and the next invoice's webhook still ends the
	 * subscription. A refused end isn't retried: Stripe keeps the next invoice a draft until its invoice.created is
	 * answered, for up to 72 hours, so a second payment also needs every delivery of that webhook to fail.
	 *
	 * @param Stripe $stripe
	 * @param string $stripeCustomerId
	 * @param object $stripeSubscription The subscription, as read before the subscriber was saved.
	 * @param int|numeric-string|null $chargeMaximumCount The plan's number of payments, 0 when it has no limit.
	 * @param array{chargeCurrentCount?: int} $firstInvoiceCounts The counts the subscriber was saved with, from
	 *        countsOfFirstInvoice().
	 */
	public static function scheduleEndIfSavedAtLimit($stripe, $stripeCustomerId, object $stripeSubscription, $chargeMaximumCount, array $firstInvoiceCounts, Logger $logger): void
	{
		$chargeMaximumCount = (int) $chargeMaximumCount;
		if ($chargeMaximumCount <= 0 || ($firstInvoiceCounts['chargeCurrentCount'] ?? 0) < $chargeMaximumCount) {
			return;
		}

		try {
			self::cancelAtPeriodEnd($stripe, $stripeCustomerId, $stripeSubscription->id, $stripeSubscription, $logger);
		} catch (\Exception $ex) {
			$logger->error(__FUNCTION__, "Cannot schedule the end of subscription '{$stripeSubscription->id}'.", $ex);
		}
	}

	/**
	 * @param Stripe $stripe
	 * @param string $stripeCustomerId
	 * @param string $stripeSubscriptionId
	 * @param object|null $stripeSubscription
	 *
	 * @throws \Exception
	 */
	private static function cancelAtPeriodEnd($stripe, $stripeCustomerId, $stripeSubscriptionId, $stripeSubscription, Logger $logger): void
	{
		if (
			!empty($stripeSubscription->cancel_at_period_end)
			|| (isset($stripeSubscription->status) && \StripeWPFS\Stripe\Subscription::STATUS_CANCELED === $stripeSubscription->status)
		) {
			$logger->debug(__FUNCTION__, "subscription '{$stripeSubscriptionId}' already ends");

			return;
		}

		$logger->debug(__FUNCTION__, "maximum charge count reached, cancelling subscription '{$stripeSubscriptionId}' at period end");
		$stripe->cancelSubscription($stripeCustomerId, $stripeSubscriptionId, true, $stripeSubscription);
	}

	/**
	 * @param $wpfsSubscriber
	 * @param \StripeWPFS\Stripe\Event $stripeEvent
	 *
	 * @return bool|int
	 */
	protected function updateSubscriberWithPaymentAndEvent($wpfsSubscriber, \StripeWPFS\Stripe\Event $stripeEvent)
	{
		return $this->addEventToSubscriber(
			$wpfsSubscriber,
			$stripeEvent,
			function ($processedStripeEventIDs, $readStripeEventIDs) use ($wpfsSubscriber, $stripeEvent) {
				return $this->db->updateSubscriberWithPaymentAndEvent($wpfsSubscriber->stripeSubscriptionID, $processedStripeEventIDs, $stripeEvent->id, $readStripeEventIDs);
			}
		);
	}

	/**
	 * @param $wpfsSubscriber
	 * @param \StripeWPFS\Stripe\Event $stripeEvent
	 *
	 * @return bool|int
	 */
	protected function updateSubscriberWithInvoiceAndEvent($wpfsSubscriber, \StripeWPFS\Stripe\Event $stripeEvent)
	{
		return $this->addEventToSubscriber(
			$wpfsSubscriber,
			$stripeEvent,
			function ($processedStripeEventIDs, $readStripeEventIDs) use ($wpfsSubscriber, $stripeEvent) {
				return $this->db->updateSubscriberWithInvoiceAndEvent($wpfsSubscriber->stripeSubscriptionID, $processedStripeEventIDs, $stripeEvent->id, $readStripeEventIDs);
			}
		);
	}

}
