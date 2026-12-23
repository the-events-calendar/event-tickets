<?php
/**
 * Converts the PaymentIntents already stored on orders.
 *
 * @since 5.31.4
 *
 * @package TEC\Tickets\Commerce\Gateways\Stripe\Client_Secret_Storage
 */

declare( strict_types=1 );

namespace TEC\Tickets\Commerce\Gateways\Stripe\Client_Secret_Storage;

use RuntimeException;
use stdClass;
use TEC\Common\StellarWP\DB\DB;

/**
 * Replaces the client secret by its digest, and removes the next action, in the rows an earlier version stored.
 *
 * It works one meta key at a time, in meta ID order, so that a cursor of a key and the last meta ID read says where
 * to go on, and a row it already converted is not written again. The cursor names the key rather than its position,
 * so a list of keys that changes between two runs cannot make it skip one.
 *
 * @since 5.31.4
 */
final class Scrubber {
	/**
	 * The storage that reshapes a value.
	 *
	 * @since 5.31.4
	 *
	 * @var Storage
	 */
	private Storage $storage;

	/**
	 * Scrubber constructor.
	 *
	 * @since 5.31.4
	 *
	 * @param Storage $storage The storage that reshapes a value.
	 */
	public function __construct( Storage $storage ) {
		$this->storage = $storage;
	}

	/**
	 * Converts batches of rows from a cursor until the time is up or no row is left.
	 *
	 * @since 5.31.4
	 *
	 * @param string $meta_key      The payload meta key to work on, or an empty string to start from the first.
	 * @param int    $after_meta_id The meta ID of the last row of that key already converted, 0 to start the key.
	 * @param int    $batch_size    How many rows to read at once.
	 * @param float  $deadline      The time, as microtime(), after which no further batch starts.
	 *
	 * @return array{0:string,1:int}|null The cursor to go on from, or null when no row is left.
	 *
	 * @throws RuntimeException If a row could not be written, so the run stops before it and goes through it again.
	 */
	public function scrub( string $meta_key, int $after_meta_id, int $batch_size, float $deadline ): ?array {
		$keys      = $this->storage->payload_meta_keys();
		$key_index = array_search( $meta_key, $keys, true );

		// A key that is not in the list, or none yet, means going from the first key; the row it was at means nothing there.
		if ( false === $key_index ) {
			$key_index     = 0;
			$after_meta_id = 0;
		}

		while ( isset( $keys[ $key_index ] ) ) {
			$rows = (array) DB::get_results(
				DB::prepare(
					'SELECT meta_id, meta_value FROM %i WHERE meta_key = %s AND meta_id > %d ORDER BY meta_id ASC LIMIT %d',
					DB::prefix( 'postmeta' ),
					$keys[ $key_index ],
					$after_meta_id,
					$batch_size
				)
			);

			foreach ( $rows as $row ) {
				$this->convert( $row, $keys[ $key_index ] );

				$after_meta_id = (int) $row->meta_id;
			}

			if ( count( $rows ) < $batch_size ) {
				++$key_index;
				$after_meta_id = 0;
			}

			if ( isset( $keys[ $key_index ] ) && microtime( true ) >= $deadline ) {
				return [ $keys[ $key_index ], $after_meta_id ];
			}
		}

		return null;
	}

	/**
	 * Rewrites a row when it holds a client secret or a next action.
	 *
	 * @since 5.31.4
	 *
	 * @param stdClass $row      The row, with its meta ID and its raw value.
	 * @param string   $meta_key The meta key of the row.
	 *
	 * @return void
	 *
	 * @throws RuntimeException If the row could not be written and still holds a secret or a next action.
	 */
	private function convert( stdClass $row, string $meta_key ): void {
		$raw = (string) $row->meta_value;

		if ( ! $this->needs_work( $raw ) ) {
			return;
		}

		$value     = maybe_unserialize( $raw );
		$converted = $this->storage->for_meta( $value, $meta_key );

		if ( $converted === $value ) {
			return;
		}

		// False is a failed write, but also a row deleted since it was read and a row already holding this value, and
		// neither of those has anything left to convert.
		if ( update_metadata_by_mid( 'post', (int) $row->meta_id, $converted ) || ! $this->needs_work( $this->read_raw( (int) $row->meta_id ) ) ) {
			return;
		}

		throw new RuntimeException( sprintf( 'The Stripe payload stored with meta ID %d could not be converted.', (int) $row->meta_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}

	/**
	 * Tells whether the text of a row holds a client secret or a next action.
	 *
	 * Most rows hold neither, and reading the text costs far less than unserializing a payload. The names are matched
	 * with their serialized length so the key of the digest, which contains the first, does not count.
	 *
	 * @since 5.31.4
	 *
	 * @param string $raw The stored text.
	 *
	 * @return bool
	 */
	private function needs_work( string $raw ): bool {
		return false !== strpos( $raw, 's:13:"client_secret"' ) || false !== strpos( $raw, 's:11:"next_action"' );
	}

	/**
	 * Reads the text of a row as it is stored now.
	 *
	 * @since 5.31.4
	 *
	 * @param int $meta_id The meta ID.
	 *
	 * @return string The text, or an empty string when the row is gone.
	 */
	private function read_raw( int $meta_id ): string {
		return (string) DB::get_var( DB::prepare( 'SELECT meta_value FROM %i WHERE meta_id = %d', DB::prefix( 'postmeta' ), $meta_id ) );
	}
}
