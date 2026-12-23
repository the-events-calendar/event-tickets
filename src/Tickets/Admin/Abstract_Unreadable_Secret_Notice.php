<?php
/**
 * The admin error notice shown while a stored secret cannot be decrypted.
 *
 * @since 5.31.4
 *
 * @package TEC\Tickets\Admin
 */

declare( strict_types=1 );

namespace TEC\Tickets\Admin;

use TEC\Common\StellarWP\AdminNotices\AdminNotices;

/**
 * Shows an error notice, to administrators only and not dismissible, while a stored secret cannot be decrypted.
 *
 * @since 5.31.4
 */
abstract class Abstract_Unreadable_Secret_Notice {
	/**
	 * Registers the notice.
	 *
	 * @since 5.31.4
	 *
	 * @return void
	 */
	public function register(): void {
		$id = $this->get_id();

		// `admin_init` can fire more than once in a process: replace the notice rather than collide with it.
		AdminNotices::removeNotice( $id );

		AdminNotices::show( $id, fn(): string => $this->get_message() )
			->when( fn(): bool => $this->should_show() )
			->ifUserCan( 'manage_options' )
			->asError()
			->notDismissible()
			->withoutAutoParagraph();
	}

	/**
	 * Returns the notice ID.
	 *
	 * @since 5.31.4
	 *
	 * @return string
	 */
	abstract protected function get_id(): string;

	/**
	 * Returns whether the notice shows on the current request.
	 *
	 * @since 5.31.4
	 *
	 * @return bool
	 */
	abstract protected function should_show(): bool;

	/**
	 * Returns the notice message, escaped.
	 *
	 * @since 5.31.4
	 *
	 * @return string
	 */
	abstract protected function get_message(): string;
}
