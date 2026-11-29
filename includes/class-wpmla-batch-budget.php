<?php
/**
 * Shared batch budget helpers (time and memory guards).
 *
 * @package WPMLA
 */

defined( 'ABSPATH' ) || exit;

/**
 * Gives every scan batch a soft time/memory budget so AJAX requests
 * return before hitting server limits.
 */
trait WPMLA_Batch_Budget {

	/**
	 * Batch soft deadline in seconds.
	 *
	 * @var float|null
	 */
	private $wpmla_deadline = null;

	/**
	 * Starts a new batch budget.
	 *
	 * @return void
	 */
	protected function start_budget() {
		$seconds = (float) apply_filters( 'wpmla_batch_seconds', 8 );
		$this->wpmla_deadline = microtime( true ) + max( 1, min( 25, $seconds ) );
	}

	/**
	 * Whether the batch should stop (time or memory pressure).
	 *
	 * @return bool
	 */
	protected function budget_exceeded() {
		if ( null === $this->wpmla_deadline ) {
			$this->start_budget();
		}

		if ( microtime( true ) >= $this->wpmla_deadline ) {
			return true;
		}

		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $limit && memory_get_usage( true ) > ( $limit * 0.8 ) ) {
			return true;
		}

		return false;
	}
}
