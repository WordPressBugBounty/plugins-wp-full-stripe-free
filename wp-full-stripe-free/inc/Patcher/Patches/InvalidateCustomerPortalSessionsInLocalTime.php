<?php

namespace ThemeIsle\WPFullPay\Patcher\Patches;

use ThemeIsle\WPFullPay\CustomerPortal\CustomerPortalService;
use ThemeIsle\WPFullPay\Database;
use ThemeIsle\WPFullPay\Logging\LoggerService;
use ThemeIsle\WPFullPay\Patcher\Patch;

/**
 * Customer portal sessions saved their start in the site's local time before this version, and in UTC since, so the
 * portal can check their age on every request. An old start can't be told from a new one, so the sessions open at the
 * update end, and their customers sign in again (#841).
 */
class InvalidateCustomerPortalSessionsInLocalTime extends Patch {
	/**
	 * @param LoggerService $loggerService
	 */
	public function __construct( $loggerService ) {
		parent::__construct( $loggerService );

		$this->id             = 'invalidate_customer_portal_sessions_in_local_time';
		$this->plugin_version = '8.6.3';
		$this->description    = 'A patch for ending the customer portal sessions started in local time.';
		$this->repeatable     = false;
	}

	/**
	 * @return bool
	 * @throws \Exception
	 */
	public function apply() {
		global $wpdb;

		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}fullstripe_card_update_session SET status = %s",
				CustomerPortalService::SESSION_STATUS_INVALIDATED
			)
		);
		Database::handleDbError( $result, __FUNCTION__ . '(): an error occurred while ending the customer portal sessions!' );

		return true;
	}
}
