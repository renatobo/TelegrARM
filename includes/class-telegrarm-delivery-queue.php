<?php
/**
 * Bounded background Telegram delivery queue.
 *
 * @package TelegrARM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Queue, rate-limit, and retry bounded Telegram deliveries. */
final class TelegrARM_Delivery_Queue {
	const HOOK              = 'telegrarm_process_delivery';
	const GC_HOOK           = 'telegrarm_cleanup_deliveries';
	const MAX_ATTEMPTS      = 3;
	const MIN_SEND_INTERVAL = 4;
	const TICKET_PREFIX     = 'telegrarm_job_';
	// Generous, because WP-Cron only fires on visitor requests: a quiet site can
	// leave a scheduled delivery waiting for a long time, and a late notification
	// is better than a reaped one.
	const TICKET_TTL = 3 * DAY_IN_SECONDS;

	/**
	 * Register queue processing and expired-payload cleanup.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( self::HOOK, array( __CLASS__, 'process' ), 10, 1 );
		add_action( self::GC_HOOK, array( __CLASS__, 'collect_garbage' ) );
	}

	/**
	 * Ensure the daily expired-payload cleanup is scheduled.
	 *
	 * Called on activation and after version changes, not on every request.
	 *
	 * @return void
	 */
	public static function schedule_cleanup() {
		if ( false === wp_next_scheduled( self::GC_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::GC_HOOK );
		}
	}

	/**
	 * Stop all queue events and discard stored payloads on deactivation.
	 *
	 * Pending deliveries would otherwise fire with no handler and leave their
	 * member data behind in the options table.
	 *
	 * @return void
	 */
	public static function deactivate() {
		global $wpdb;

		wp_clear_scheduled_hook( self::GC_HOOK );
		wp_unschedule_hook( self::HOOK );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Randomized ticket names cannot be resolved through the options API.
		$tickets = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( self::TICKET_PREFIX ) . '%'
			)
		);

		foreach ( (array) $tickets as $ticket ) {
			self::forget( (string) $ticket );
		}
	}

	/**
	 * Add a bounded delivery payload to WP-Cron.
	 *
	 * @param string $method Bot API method.
	 * @param string $target Configuration target.
	 * @param array  $body   Request body without credentials or chat ID.
	 * @return bool
	 */
	public static function enqueue( $method, $target, array $body ) {
		$payload = self::sanitize_payload(
			array(
				'method'  => $method,
				'target'  => $target,
				'body'    => $body,
				'attempt' => 0,
			)
		);

		if ( empty( $payload ) ) {
			return false;
		}

		/**
		 * Filter whether a Telegram delivery is queued.
		 *
		 * @param bool   $should_enqueue Whether to queue the delivery.
		 * @param string $method         Bot API method.
		 * @param string $target         Configuration target: 'new-user' or 'profile'.
		 * @param array  $body           Sanitized request body, without chat ID.
		 */
		if ( ! apply_filters( 'telegrarm_should_enqueue', true, $payload['method'], $payload['target'], $payload['body'] ) ) {
			return false;
		}

		$channel = TelegrARM_Config::get_channel_id( $payload['target'] );
		if ( '' === $channel ) {
			return false;
		}
		$payload['destination'] = wp_hash( $channel );

		$dedupe_key = 'telegrarm_delivery_' . md5( http_build_query( $payload, '', '&', PHP_QUERY_RFC3986 ) );

		if ( get_transient( $dedupe_key ) ) {
			return true;
		}

		set_transient( $dedupe_key, 1, MINUTE_IN_SECONDS );

		TelegrARM_Debug_Logger::log(
			'Telegram delivery queued.',
			array(
				'method' => $payload['method'],
				'target' => $payload['target'],
			)
		);

		$scheduled = self::schedule( $payload, time() + 1 );

		if ( ! $scheduled ) {
			// Release the marker so an identical retry is not suppressed.
			delete_transient( $dedupe_key );
		}

		return $scheduled;
	}

	/**
	 * Store a payload behind an opaque ticket and schedule its delivery.
	 *
	 * Member data is kept out of the autoloaded `cron` option: only the ticket
	 * is passed as a cron argument. The payload itself lives in a
	 * non-autoloaded option rather than a transient, so it survives an object
	 * cache flush between scheduling and delivery.
	 *
	 * @param array  $payload   Queue payload.
	 * @param int    $timestamp Scheduled timestamp.
	 * @param string $ticket    Existing ticket to reuse, or empty to mint one.
	 * @return bool
	 */
	private static function schedule( array $payload, $timestamp, $ticket = '' ) {
		$is_new_ticket = ! is_string( $ticket ) || '' === $ticket;

		if ( $is_new_ticket ) {
			$ticket = self::TICKET_PREFIX . wp_generate_password( 20, false, false );
		}

		self::remember( $ticket, $payload );

		if ( true === wp_schedule_single_event( (int) $timestamp, self::HOOK, array( $ticket ) ) ) {
			return true;
		}

		if ( ! $is_new_ticket && false !== wp_next_scheduled( self::HOOK, array( $ticket ) ) ) {
			return true;
		}

		TelegrARM_Debug_Logger::log( 'Scheduling failed without a pending delivery.' );
		self::forget( $ticket );
		self::abandoned( $payload, array( 'reason' => 'schedule_failed' ) );
		return false;
	}

	/**
	 * Persist a payload against its ticket with a bounded lifetime.
	 *
	 * @param string $ticket  Ticket identifier.
	 * @param array  $payload Queue payload.
	 * @return void
	 */
	private static function remember( $ticket, array $payload ) {
		$record = array(
			'payload' => $payload,
			'expires' => time() + self::TICKET_TTL,
		);

		if ( false === add_option( $ticket, $record, '', false ) ) {
			update_option( $ticket, $record, false );
		}
	}

	/**
	 * Read a stored payload, discarding it once it has expired.
	 *
	 * @param string $ticket Ticket identifier.
	 * @return array<string, mixed>
	 */
	private static function recall( $ticket ) {
		$record = get_option( $ticket, false );

		if ( ! is_array( $record ) || ! isset( $record['payload'] ) || ! is_array( $record['payload'] ) ) {
			// Tickets queued before 1.1.2 stored the payload in a transient.
			$legacy = get_transient( $ticket );

			return is_array( $legacy ) ? $legacy : array();
		}

		// A record without a usable expiry is a partial write; reap it rather than keep it forever.
		if ( ! isset( $record['expires'] ) || ! is_scalar( $record['expires'] ) || (int) $record['expires'] < time() ) {
			self::forget( $ticket );
			return array();
		}

		return $record['payload'];
	}

	/**
	 * Discard a stored payload once it is delivered or abandoned.
	 *
	 * @param string $ticket Ticket identifier.
	 * @return void
	 */
	private static function forget( $ticket ) {
		if ( is_string( $ticket ) && '' !== $ticket ) {
			delete_option( $ticket );
			delete_transient( $ticket );
		}
	}

	/**
	 * Remove payloads whose cron event never ran before they expired.
	 *
	 * Stored payloads are options now, so nothing removes them automatically.
	 *
	 * @return void
	 */
	public static function collect_garbage() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Randomized ticket names cannot be resolved through the options API.
		$tickets = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( self::TICKET_PREFIX ) . '%'
			)
		);

		foreach ( (array) $tickets as $ticket ) {
			// recall() deletes the record when it has expired.
			self::recall( (string) $ticket );
		}
	}

	/**
	 * Process one queued request.
	 *
	 * @param array|string $payload Ticket identifier, or a legacy inline payload.
	 * @return void
	 */
	public static function process( $payload ) {
		$ticket = is_string( $payload ) ? $payload : '';

		if ( '' !== $ticket ) {
			$stored = self::recall( $ticket );

			if ( empty( $stored ) ) {
				TelegrARM_Debug_Logger::log( 'Queued delivery skipped: stored payload expired.' );
				return;
			}

			$payload = $stored;
		}

		$payload = self::sanitize_payload( $payload );

		if ( empty( $payload ) ) {
			TelegrARM_Debug_Logger::log( 'Queued delivery skipped: payload failed validation.' );
			self::forget( $ticket );
			return;
		}

		$channel_id = TelegrARM_Config::get_channel_id( $payload['target'] );

		// Older tickets have no trustworthy record of their intended recipient.
		if ( '' === $channel_id || ! hash_equals( wp_hash( $channel_id ), $payload['destination'] ) ) {
			TelegrARM_Debug_Logger::log(
				'Queued delivery dropped: destination could not be verified.',
				array(
					'method' => $payload['method'],
					'target' => $payload['target'],
				)
			);
			self::forget( $ticket );
			self::abandoned( $payload, array( 'reason' => 'destination_unverified' ) );
			return;
		}

		$rate_key  = 'telegrarm_rate_' . md5( $channel_id );
		$last_send = (int) get_transient( $rate_key );
		$next_slot = max( $last_send + self::MIN_SEND_INTERVAL, $payload['not_before'] );

		if ( $next_slot > time() ) {
			self::schedule( $payload, $next_slot, $ticket );
			return;
		}

		set_transient( $rate_key, time(), 2 * MINUTE_IN_SECONDS );
		$body     = array_merge( $payload['body'], array( 'chat_id' => $channel_id ) );
		$client   = new TelegrARM_Telegram_Client();
		$response = $client->send( $payload['method'], $body );

		if ( ! is_wp_error( $response ) && TelegrARM_Telegram_Client::is_success( $response ) ) {
			TelegrARM_Debug_Logger::log(
				'Telegram delivery sent.',
				array(
					'method' => $payload['method'],
					'target' => $payload['target'],
				)
			);
			self::forget( $ticket );

			/**
			 * Fires after Telegram accepts a queued delivery.
			 *
			 * @param string $method Bot API method.
			 * @param string $target Configuration target.
			 */
			do_action( 'telegrarm_delivery_sent', $payload['method'], $payload['target'] );
			return;
		}

		self::retry( $payload, $response, $ticket );
	}

	/**
	 * Retry transient failures with a bounded delay.
	 *
	 * @param array                         $payload  Queue payload.
	 * @param array<string, mixed>|WP_Error $response Failed response.
	 * @param string                        $ticket   Ticket holding the payload.
	 * @return void
	 */
	private static function retry( array $payload, $response, $ticket = '' ) {
		++$payload['attempt'];

		if ( $payload['attempt'] >= self::MAX_ATTEMPTS ) {
			TelegrARM_Debug_Logger::log(
				'Telegram delivery abandoned after bounded retries.',
				array(
					'attempt' => $payload['attempt'],
					'method'  => $payload['method'],
					'target'  => $payload['target'],
				)
			);
			self::forget( $ticket );
			self::abandoned( $payload, self::failure_details( $response ) );
			return;
		}

		$details     = self::failure_details( $response );
		$status_code = (int) $details['status_code'];

		if ( ! is_wp_error( $response ) && 429 !== $status_code && $status_code < 500 ) {
			TelegrARM_Debug_Logger::log(
				'Telegram delivery rejected without retry.',
				array_merge(
					$details,
					array(
						'method' => $payload['method'],
						'target' => $payload['target'],
					)
				)
			);
			self::forget( $ticket );
			self::abandoned( $payload, $details );
			return;
		}

		// A timeout can retry a request Telegram already accepted, producing a
		// duplicate. That is preferred over losing the notification.
		$delay = isset( $details['retry_after'] ) && null !== $details['retry_after'] && 0 < $details['retry_after']
			? (int) $details['retry_after']
			: 5 * $payload['attempt'];
		if ( $delay >= self::TICKET_TTL ) {
			TelegrARM_Debug_Logger::log(
				'Telegram delivery abandoned: retry delay exceeds the delivery lifetime.',
				array(
					'attempt'     => $payload['attempt'],
					'method'      => $payload['method'],
					'target'      => $payload['target'],
					'retry_after' => $delay,
				)
			);
			self::forget( $ticket );
			self::abandoned( $payload, $details );
			return;
		}
		$payload['not_before'] = time() + $delay;
		self::schedule( $payload, $payload['not_before'], $ticket );
	}

	/**
	 * Normalize a failed response for logging and retry decisions.
	 *
	 * @param array<string, mixed>|WP_Error $response Failed response.
	 * @return array<string, mixed>
	 */
	private static function failure_details( $response ) {
		if ( is_wp_error( $response ) ) {
			return array(
				'status_code' => 0,
				'retry_after' => 0,
				'error_code'  => $response->get_error_code(),
			);
		}

		return TelegrARM_Telegram_Client::response_details( $response );
	}

	/**
	 * Announce a delivery that will not be retried.
	 *
	 * @param array                $payload Queue payload.
	 * @param array<string, mixed> $details Failure details.
	 * @return void
	 */
	private static function abandoned( array $payload, array $details ) {
		/**
		 * Fires when a queued delivery is dropped after a rejection or exhausted retries.
		 *
		 * @param string $method  Bot API method.
		 * @param string $target  Configuration target.
		 * @param array  $details Status code, Telegram error code, and description.
		 */
		do_action( 'telegrarm_delivery_abandoned', $payload['method'], $payload['target'], $details );
	}

	/**
	 * Validate and bound a queue payload.
	 *
	 * @param mixed $payload Raw payload.
	 * @return array<string, mixed>
	 */
	private static function sanitize_payload( $payload ) {
		if ( ! is_array( $payload ) ) {
			return array();
		}

		$method = isset( $payload['method'] ) && is_scalar( $payload['method'] ) ? (string) $payload['method'] : '';
		$target = isset( $payload['target'] ) && is_scalar( $payload['target'] ) ? (string) $payload['target'] : '';
		$body   = isset( $payload['body'] ) && is_array( $payload['body'] ) ? $payload['body'] : array();

		if ( ! in_array( $method, array( 'sendMessage', 'sendContact' ), true ) || ! in_array( $target, array( 'new-user', 'profile' ), true ) ) {
			return array();
		}

		$allowed_body_keys = 'sendContact' === $method
			? array( 'phone_number', 'first_name', 'last_name' )
			: array( 'text', 'parse_mode' );
		$sanitized_body    = array();

		foreach ( $allowed_body_keys as $key ) {
			if ( ! isset( $body[ $key ] ) || ! is_scalar( $body[ $key ] ) ) {
				continue;
			}

			$limit                  = 'text' === $key ? TelegrARM_Message_Formatter::SAFE_TEXT_LIMIT : 200;
			$value                  = 'text' === $key
				? (string) $body[ $key ]
				: sanitize_text_field( (string) $body[ $key ] );
			$sanitized_body[ $key ] = function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $limit ) : substr( $value, 0, $limit );
		}

		if ( empty( $sanitized_body ) ) {
			return array();
		}

		return array(
			'method'      => $method,
			'target'      => $target,
			'body'        => $sanitized_body,
			'destination' => isset( $payload['destination'] ) && is_string( $payload['destination'] ) ? $payload['destination'] : '',
			'not_before'  => isset( $payload['not_before'] ) && is_int( $payload['not_before'] ) ? $payload['not_before'] : 0,
			'attempt'     => isset( $payload['attempt'] ) ? min( self::MAX_ATTEMPTS, max( 0, (int) $payload['attempt'] ) ) : 0,
		);
	}
}
