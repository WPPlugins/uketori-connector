<?php
namespace Uketori\Connector;

defined( 'ABSPATH' ) || exit;

final class Dispatcher {
	public const RETRY_HOOK = 'uketori_connector_retry';
	public const REPORT_HOOK = 'uketori_connector_report';
	private const FILE_TYPES = array(
		'pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
		'png' => 'image/png', 'webp' => 'image/webp', 'txt' => 'text/plain',
	);

	/** @var array<string,bool> */
	private $captured = array();

	public function register(): void {
		add_action( self::RETRY_HOOK, array( $this, 'retry' ) );
		add_action( self::REPORT_HOOK, array( $this, 'report' ), 10, 5 );
	}

	public function capture( string $provider, string $external_id, array $fields, array $sources = array() ): void {
		$key = Sync_Manager::key( $provider, $external_id );
		if ( isset( $this->captured[ $key ] ) ) {
			return;
		}
		$binding    = Sync_Manager::binding( $provider, $external_id );
		$connection = Sync_Manager::connection();
		if ( ! $binding || empty( $connection['site_token'] ) ) {
			return;
		}
		$this->captured[ $key ] = true;
		$event = wp_generate_uuid4();
		$job   = array(
			'target_form_id' => $binding['target_form_id'],
			'payload' => array(
				'uketori_schema' => 'v1', 'source' => $provider, 'external_form_id' => $external_id,
				'event_id' => $event, 'fields' => $fields,
			),
			'files' => array(),
		);
		$bytes = array();
		try {
			list( $job['files'], $bytes ) = $this->read_attachments( $sources, $binding );
		} catch ( \RuntimeException $error ) {
			$this->schedule_report( $job, $connection['site_id'], 'INVALID_FILE_SETTINGS' );
			return;
		}

		// Capture provider-owned temporary files here, where they are still
		// readable. Make network requests after the provider finishes its response.
		add_action( 'shutdown', function () use ( $job, $bytes, $connection ) {
			Plugin::finish_response();
			$deadline = microtime( true ) + 5;
			$result   = $this->send( $job, $connection['site_id'], function ( int $index ) use ( $bytes ): ?string {
				$file = $bytes[ $index ] ?? null;
				if ( ! is_resource( $file ) ) {
					return null;
				}
				rewind( $file );
				$content = stream_get_contents( $file );
				return false !== $content ? $content : null;
			}, $deadline );
			if ( ! $result['ok'] && Api_Client::transient( $result ) ) {
				if ( ! Retry_Queue::put( $job, $connection['site_id'], $bytes ) ) {
					$result = Api_Client::failure( 500, 'RETRY_STORE_FAILED' );
				}
			}
			foreach ( $bytes as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the request-owned tmpfile stream to remove its attachment copy.
				fclose( $file );
			}
			$this->finish_report( $job, $connection['site_id'], $result['code'], $deadline );
		}, 100 );
	}

	public function retry(): void {
		// A disconnected site keeps no queue and may not have its tables yet.
		if ( empty( Sync_Manager::connection()['site_token'] ) ) {
			return;
		}
		$deadline = microtime( true ) + 25;
		Retry_Queue::expire();
		foreach ( Retry_Queue::due() as $id ) {
			if ( microtime( true ) >= $deadline - 2 ) {
				return;
			}
			$claim = Retry_Queue::claim( $id );
			if ( ! $claim ) {
				continue;
			}
			$job = json_decode( $claim['job'], true );
			if ( ! is_array( $job ) ) {
				Retry_Queue::remove( $id, $claim['lease'] );
				continue;
			}
			$result = $this->send( $job, $claim['site_id'], function ( int $index ) use ( $id ): ?string {
				return Retry_Queue::file( $id, $index );
			}, $deadline );
			if ( $result['ok'] || ! Api_Client::transient( $result ) || (int) $claim['attempts'] >= 5 || (int) $claim['expires_at'] <= time() ) {
				Retry_Queue::remove( $id, $claim['lease'] );
			} else {
				Retry_Queue::reschedule( $id, $claim['lease'], $job, (int) $claim['attempts'], (int) $claim['expires_at'] );
			}
			$this->finish_report( $job, $claim['site_id'], $result['code'], $deadline );
		}
	}

	public function report( string $site_id, string $provider, string $external_id, string $target_id, ?string $code, float $deadline = 0 ): void {
		$state = Sync_Manager::connection();
		if ( ( $state['site_id'] ?? '' ) !== $site_id || empty( $state['site_token'] ) ) {
			return;
		}
		Api_Client::connector( 'delivery-report', array(
			'provider' => $provider, 'external_form_id' => $external_id,
			'target_form_id' => $target_id, 'error_code' => $code,
		), $state['site_token'], $deadline );
	}

	private function send( array &$job, string $site_id, callable $read_file, float $deadline ): array {
		$state   = Sync_Manager::connection();
		$payload = &$job['payload'];
		$binding = Sync_Manager::binding( $payload['source'], $payload['external_form_id'] );
		if ( ( $state['site_id'] ?? '' ) !== $site_id || empty( $state['site_token'] ) ||
			! $binding || $binding['target_form_id'] !== $job['target_form_id'] ) {
			return Api_Client::failure( 410, 'BINDING_CHANGED' );
		}
		$token = $state['site_token'];
		if ( $job['files'] && empty( $payload['attachment_ids'] ) ) {
			$result = $this->upload( $job, $read_file, $token, $deadline );
			if ( ! $result['ok'] ) {
				return $result;
			}
			$payload['attachment_ids'] = $result['data']['attachment_ids'];
			$job['files'] = array();
		}
		return Api_Client::webhook( $binding['target_form_id'], $payload, $token, $binding['webhook_secret'], $deadline );
	}

	private function upload( array $job, callable $read_file, string $token, float $deadline ): array {
		$payload = $job['payload'];
		$context = array(
			'provider' => $payload['source'], 'external_form_id' => $payload['external_form_id'],
			'target_form_id' => $job['target_form_id'], 'event_id' => $payload['event_id'],
		);
		$prepare = Api_Client::connector( 'attachments', $context + array(
			'action' => 'prepare', 'files' => $job['files'],
		), $token, $deadline );
		if ( ! $prepare['ok'] ) {
			if ( 409 === $prepare['status'] && 'WORDPRESS_EVENT_ALREADY_ACCEPTED' === $prepare['code'] ) {
				// The final Webhook confirms the idempotent success. The files
				// are already linked to that inquiry.
				return array( 'ok' => true, 'status' => 200, 'code' => null, 'data' => array( 'attachment_ids' => array() ) );
			}
			return $prepare;
		}
		$uploads = $prepare['data']['uploads'] ?? null;
		if ( ! is_array( $uploads ) || count( $uploads ) !== count( $job['files'] ) ) {
			return Api_Client::failure( 502, 'INVALID_UPLOAD_RESPONSE' );
		}
		$ids = array();
		foreach ( $uploads as $index => $upload ) {
			if ( ! is_array( $upload ) || ! Api_Client::uuid( $upload['upload_id'] ?? null ) ) {
				return Api_Client::failure( 502, 'INVALID_UPLOAD_RESPONSE' );
			}
			$ids[] = $upload['upload_id'];
			if ( true === ( $upload['ready'] ?? false ) ) {
				continue;
			}
			if ( ! is_string( $upload['signed_url'] ?? null ) ) {
				return Api_Client::failure( 502, 'INVALID_UPLOAD_RESPONSE' );
			}
			$file  = $job['files'][ $index ];
			$bytes = $read_file( $index );
			if ( ! is_string( $bytes ) || strlen( $bytes ) !== $file['size'] || ! hash_equals( $file['sha256'], hash( 'sha256', $bytes ) ) ) {
				return Api_Client::failure( 400, 'LOCAL_FILE_UNAVAILABLE' );
			}
			$stored = Api_Client::upload( $upload['signed_url'], $file['type'], $bytes, $deadline );
			if ( ! $stored['ok'] && ! in_array( $stored['status'], array( 400, 409 ), true ) ) {
				return $stored;
			}
			// Checkpoint each file so a retry can skip it. An interrupted PUT
			// may already have committed, so only server verification authorizes a link.
			$current_id = array( $upload['upload_id'] );
			$complete = Api_Client::connector( 'attachments', $context + array(
				'action' => 'complete', 'attachment_ids' => $current_id,
			), $token, $deadline );
			if ( ! $complete['ok'] ) {
				return $complete;
			}
			if ( ( $complete['data']['attachment_ids'] ?? null ) !== $current_id ) {
				return Api_Client::failure( 502, 'INVALID_UPLOAD_RESPONSE' );
			}
		}
		return array( 'ok' => true, 'status' => 200, 'code' => null, 'data' => array( 'attachment_ids' => $ids ) );
	}

	private function read_attachments( array $sources, array $binding ): array {
		$file_limit = ( $binding['large_attachments'] ? 8 : 4 ) * 1048576;
		if ( count( $sources ) > $binding['attachment_limit'] ) {
			throw new \RuntimeException( 'INVALID_FILE_COUNT' );
		}
		$metadata = array();
		$bytes    = array();
		$total    = 0;
		foreach ( $sources as $source ) {
			$path = $source['path'];
			$name = Fields::label( wp_basename( $path ), 180 );
			$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
			$size = is_readable( $path ) ? filesize( $path ) : false;
			if ( ! isset( self::FILE_TYPES[ $ext ] ) || ! $size || $size > $file_limit || ( $total += $size ) > 33554432 ) {
				throw new \RuntimeException( 'INVALID_FILE_SETTINGS' );
			}
			// The content must match its extension. WordPress inspects image
			// signatures and the detected file type.
			if ( function_exists( 'wp_check_filetype_and_ext' ) ) {
				$checked = wp_check_filetype_and_ext( $path, $name, self::FILE_TYPES );
				if ( ! is_array( $checked ) || ! is_string( $checked['ext'] ?? null ) || strtolower( $checked['ext'] ) !== $ext ||
					( $checked['type'] ?? null ) !== self::FILE_TYPES[ $ext ] ) {
					throw new \RuntimeException( 'INVALID_FILE_SETTINGS' );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The validated local upload requires bounded stream copying, which WP_Filesystem does not provide.
			$input = fopen( $path, 'rb' );
			$file  = tmpfile();
			if ( ! is_resource( $input ) || ! is_resource( $file ) ||
				stream_copy_to_stream( $input, $file, $file_limit + 1 ) !== $size ) {
				throw new \RuntimeException( 'LOCAL_FILE_UNAVAILABLE' );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the bounded upload stream after copying.
			fclose( $input );
			rewind( $file );
			$sha256 = hash_init( 'sha256' );
			hash_update_stream( $sha256, $file );
			$metadata[] = array(
				'field_id' => $source['field_id'], 'name' => $name, 'type' => self::FILE_TYPES[ $ext ],
				'size' => $size, 'sha256' => hash_final( $sha256 ),
			);
			$bytes[] = $file;
		}
		return array( $metadata, $bytes );
	}

	private function finish_report( array $job, string $site_id, ?string $code, float $deadline ): void {
		if ( $deadline - microtime( true ) >= 0.5 ) {
			$this->report( $site_id, $job['payload']['source'], $job['payload']['external_form_id'], $job['target_form_id'], $code, $deadline );
		} else {
			$this->schedule_report( $job, $site_id, $code );
		}
	}

	private function schedule_report( array $job, string $site_id, ?string $code ): void {
		wp_schedule_single_event( time(), self::REPORT_HOOK, array(
			$site_id, $job['payload']['source'], $job['payload']['external_form_id'], $job['target_form_id'], $code,
		) );
	}
}

final class Retry_Queue {
	private const CHUNK_BYTES = 524288;

	private static function jobs(): string {
		global $wpdb;
		return $wpdb->prefix . 'uketori_retry_queue';
	}

	private static function files(): string {
		global $wpdb;
		return $wpdb->prefix . 'uketori_retry_files';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$jobs    = self::jobs();
		$files   = self::files();
		$charset = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE {$jobs} (
			event_id char(36) NOT NULL,
			site_id char(36) NOT NULL,
			job longtext NOT NULL,
			attempts tinyint unsigned NOT NULL,
			expires_at bigint unsigned NOT NULL,
			available_at bigint unsigned NOT NULL,
			lease char(36) DEFAULT NULL,
			locked_until bigint unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (event_id),
			KEY due (available_at,locked_until),
			KEY expiry (expires_at)
		) ENGINE=InnoDB {$charset};" );
		dbDelta( "CREATE TABLE {$files} (
			event_id char(36) NOT NULL,
			file_no smallint unsigned NOT NULL,
			part_no smallint unsigned NOT NULL,
			bytes mediumtext NOT NULL,
			PRIMARY KEY  (event_id,file_no,part_no)
		) ENGINE=InnoDB {$charset};" );
	}

	public static function put( array $job, string $site_id, array $files ): bool {
		global $wpdb;
		$id  = $job['payload']['event_id'];
		$now = time();
		$body = wp_json_encode( $job );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Enqueue the job and its attachment parts in a single custom-table transaction.
		if ( ! is_string( $body ) || $wpdb->query( 'START TRANSACTION' ) === false ) {
			return false;
		}
		$previous = $wpdb->suppress_errors();
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Write the job to the plugin's private outbox table within the active transaction.
			if ( false === $wpdb->insert( self::jobs(), array(
				'event_id' => $id, 'site_id' => $site_id, 'job' => $body, 'attempts' => 1,
				'expires_at' => $now + DAY_IN_SECONDS, 'available_at' => $now + MINUTE_IN_SECONDS,
			), array( '%s', '%s', '%s', '%d', '%d', '%d' ) ) ) {
				$wpdb->query( 'ROLLBACK' );
				return false;
			}
			// A verified attachment list already lives in Storage. Do not retain
			// file bytes when only the final JSON response was lost.
			foreach ( array_keys( $job['files'] ) as $number ) {
				$file = $files[ $number ];
				rewind( $file );
				for ( $part = 0; ! feof( $file ); $part++ ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Read the temporary stream in bounded database-sized parts.
					$chunk = fread( $file, self::CHUNK_BYTES );
					if ( '' === $chunk ) {
						break;
					}
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Store the attachment part in the same transaction as its job.
					if ( false === $chunk || false === $wpdb->insert( self::files(), array(
						'event_id' => $id, 'file_no' => $number, 'part_no' => $part,
						'bytes' => base64_encode( $chunk ),
					), array( '%s', '%d', '%d', '%s' ) ) ) {
						$wpdb->query( 'ROLLBACK' );
						return false;
					}
				}
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Make the job visible only once all attachment parts are stored.
			return false !== $wpdb->query( 'COMMIT' );
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	public static function expire(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Purge expired jobs and their private parts in one statement.
		$wpdb->query( $wpdb->prepare(
			'DELETE queue, chunks FROM %i AS queue LEFT JOIN %i AS chunks ON chunks.event_id = queue.event_id
			WHERE queue.expires_at <= %d OR (queue.attempts >= 5 AND queue.locked_until <= %d)',
			self::jobs(), self::files(), time(), time()
		) );
	}

	public static function due(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Eligibility depends on current time and leases held by other workers.
		return (array) $wpdb->get_col( $wpdb->prepare(
			'SELECT event_id FROM %i WHERE available_at <= %d AND locked_until <= %d AND expires_at > %d AND attempts < 5 ORDER BY available_at LIMIT 8',
			self::jobs(), time(), time(), time()
		) );
	}

	public static function claim( string $id ): ?array {
		global $wpdb;
		$now   = time();
		$lease = wp_generate_uuid4();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An atomic conditional update gives one worker the lease.
		$won   = $wpdb->query( $wpdb->prepare(
			'UPDATE %i SET lease = %s, locked_until = %d, attempts = attempts + 1
			WHERE event_id = %s AND available_at <= %d AND locked_until <= %d AND expires_at > %d AND attempts < 5',
			self::jobs(), $lease, $now + 90, $id, $now, $now, $now
		) );
		if ( 1 !== $won ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fetch only the freshly claimed row without caching its private payload.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE event_id = %s AND lease = %s', self::jobs(), $id, $lease ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	public static function file( string $id, int $number ): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fetch private attachment parts from the outbox without retaining them in an object cache.
		$chunks = $wpdb->get_col( $wpdb->prepare(
			'SELECT bytes FROM %i WHERE event_id = %s AND file_no = %d ORDER BY part_no LIMIT 16',
			self::files(), $id, $number
		) );
		if ( ! $chunks ) {
			return null;
		}
		$file = '';
		foreach ( $chunks as $chunk ) {
			$decoded = base64_decode( $chunk, true );
			if ( false === $decoded ) {
				return null;
			}
			$file .= $decoded;
		}
		return $file;
	}

	public static function remove( string $id, string $lease ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Delete the leased job and its parts together without affecting another worker's lease.
		$wpdb->query( $wpdb->prepare(
			'DELETE queue, chunks FROM %i AS queue LEFT JOIN %i AS chunks ON chunks.event_id = queue.event_id
			WHERE queue.event_id = %s AND queue.lease = %s', self::jobs(), self::files(), $id, $lease
		) );
	}

	public static function reschedule( string $id, string $lease, array $job, int $attempts, int $expires_at ): void {
		global $wpdb;
		$available = min( $expires_at, time() + ( 2 ** ( $attempts - 1 ) ) * MINUTE_IN_SECONDS );
		$replay_job = wp_json_encode( $job );
		if ( ! is_string( $replay_job ) ) {
			self::remove( $id, $lease );
			return;
		}
		$previous = $wpdb->suppress_errors();
		try {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Update the leased job and remove any checkpointed attachment parts in the same transaction.
			$wpdb->query( 'START TRANSACTION' );
			$saved = $wpdb->update( self::jobs(), array(
				'job' => $replay_job, 'available_at' => $available, 'lease' => null, 'locked_until' => 0,
			), array( 'event_id' => $id, 'lease' => $lease ), array( '%s', '%d', '%s', '%d' ), array( '%s', '%s' ) );
			if ( false === $saved || ( 1 === $saved && ! $job['files'] &&
				false === $wpdb->delete( self::files(), array( 'event_id' => $id ), array( '%s' ) ) ) ) {
				$wpdb->query( 'ROLLBACK' );
				return;
			}
			$wpdb->query( 'COMMIT' );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}

	public static function purge(): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove private outbox data from both custom tables on disconnect or deactivation.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::files() ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::jobs() ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	public static function uninstall(): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall removes only the two tables installed and owned by this plugin.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::files() ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::jobs() ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}
}
