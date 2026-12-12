<?php
namespace Uketori\Connector;

defined( 'ABSPATH' ) || exit;

final class Sync_Manager {
	public const CONNECTION_OPTION = 'uketori_connector_connection';
	public const CONFIG_OPTION = 'uketori_connector_config';
	public const STATUS_OPTION = 'uketori_connector_sync_status';
	public const LOCK_OPTION = 'uketori_connector_sync_lock';
	public const SYNC_HOOK = 'uketori_connector_sync';
	public const WAKE_HOOK = 'uketori_connector_wake';
	public const SYNC_ERROR_HOOK = 'uketori_connector_sync_error';

	/** @var Adapter[] */
	private $adapters;

	public function __construct( array $adapters ) {
		$this->adapters = $adapters;
	}

	public static function connection(): array {
		return (array) get_option( self::CONNECTION_OPTION, array() );
	}

	public static function config(): array {
		return (array) get_option( self::CONFIG_OPTION, array() );
	}

	public static function key( string $provider, string $external_id ): string {
		return $provider . '|' . $external_id;
	}

	public static function binding( string $provider, string $external_id ): ?array {
		$binding = self::config()['bindings'][ self::key( $provider, $external_id ) ] ?? null;
		return is_array( $binding ) ? $binding : null;
	}

	public function register(): void {
		add_action( self::SYNC_HOOK, array( $this, 'sync' ) );
		add_action( self::WAKE_HOOK, array( $this, 'sync' ) );
		add_action( self::SYNC_ERROR_HOOK, array( $this, 'report_error' ), 10, 2 );
		add_action( 'rest_api_init', function () {
			register_rest_route( 'uketori/v1', '/ping', array(
				'methods' => 'POST',
				'permission_callback' => array( $this, 'authorize_ping' ),
				'callback' => array( $this, 'ping' ),
			) );
		} );
	}

	public function authorize_ping( $request ) {
		$state = self::connection();
		$raw   = $request->get_body();
		$hex   = $request->get_header( 'x-uketori-signature' );
		if ( empty( $state['ping_secret'] ) || strlen( $raw ) > 1024 ||
			! preg_match( '/^sha256=([a-f0-9]{64})$/D', (string) $hex, $match ) ||
			! hash_equals( hash_hmac( 'sha256', $raw, $state['ping_secret'] ), $match[1] ) ) {
			return new \WP_Error( 'invalid_ping', __( '起床通知を検証できませんでした。', 'uketori-connector' ), array( 'status' => 403 ) );
		}
		$data = $request->get_json_params();
		if ( ! is_array( $data ) || ! isset( $data['site_id'], $data['config_revision'], $data['timestamp'] ) ||
			$state['site_id'] !== $data['site_id'] || ! is_int( $data['config_revision'] ) || $data['config_revision'] < 1 ||
			! is_int( $data['timestamp'] ) || abs( time() - $data['timestamp'] ) > 120 ) {
			return new \WP_Error( 'invalid_ping', __( '起床通知を検証できませんでした。', 'uketori-connector' ), array( 'status' => 403 ) );
		}
		return true;
	}

	public function ping( $request ) {
		$data = $request->get_json_params();
		if ( $data['config_revision'] > (int) ( self::config()['revision'] ?? 0 ) ) {
			if ( ! wp_next_scheduled( self::WAKE_HOOK ) ) {
				wp_schedule_single_event( time(), self::WAKE_HOOK );
			}
			// The cron event covers connection termination or PHP workers without finishing support.
			add_action( 'shutdown', function () {
				Plugin::finish_response();
				$this->sync();
			}, 90 );
		}
		return new \WP_REST_Response( array( 'success' => true ), 202 );
	}

	public function sync(): bool {
		$connection = self::connection();
		if ( empty( $connection['site_token'] ) || ! $this->lock() ) {
			return false;
		}
		try {
			$config = self::config();
			$forms  = $this->inventory();
			$wp_version = get_bloginfo( 'version' );
			$hash = hash( 'sha256', (string) wp_json_encode( array( $forms, $wp_version, VERSION ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			$rev    = (int) ( $config['revision'] ?? 0 );
			$input  = $rev > 0 && $hash === ( $config['inventory_hash'] ?? '' )
				? array( 'ack_only' => true, 'acked_revision' => $rev )
				: array(
					'acked_revision' => $rev, 'forms' => $forms,
					'wp_version' => $wp_version, 'plugin_version' => VERSION,
				);
			$answer = Api_Client::connector( 'sync', $input, $connection['site_token'] );
			if ( ! $answer['ok'] ) {
				return $this->failed( $answer['code'] );
			}
			$state = self::connection();
			if ( ( $state['site_token'] ?? '' ) !== $connection['site_token'] ) {
				return false;
			}
			$next = $this->snapshot( $answer['data'], $forms, $hash );
			if ( null === $next || $next['revision'] < $rev ) {
				return $this->failed( 'INVALID_SYNC_RESPONSE' );
			}
			// Inventory and bindings are saved together. Acknowledge only after the
			// configuration is durably available to the next WordPress request.
			if ( $next !== $config && ! update_option( self::CONFIG_OPTION, $next, false ) && self::config() !== $next ) {
				return $this->failed( 'LOCAL_SAVE_FAILED' );
			}
			if ( $next['revision'] > $rev ) {
				$ack = Api_Client::connector( 'sync', array( 'ack_only' => true, 'acked_revision' => $next['revision'] ), $connection['site_token'] );
				if ( ! $ack['ok'] ) {
					return $this->failed( $ack['code'] );
				}
			}
			update_option( self::STATUS_OPTION, array( 'at' => time(), 'error' => null ), false );
			return true;
		} catch ( \Throwable $error ) {
			return $this->failed( 'SYNC_FAILED' );
		} finally {
			delete_option( self::LOCK_OPTION );
		}
	}

	private function inventory(): array {
		$forms = array();
		foreach ( $this->adapters as $adapter ) {
			foreach ( $adapter->discover() as $form ) {
				$forms[ self::key( $form['provider'], $form['external_form_id'] ) ] = $form;
			}
		}
		ksort( $forms, SORT_STRING );
		return array_values( $forms );
	}

	private function snapshot( $data, array $forms, string $hash ): ?array {
		if ( ! is_array( $data ) || ! is_numeric( $data['config_revision'] ?? null ) ||
			(int) $data['config_revision'] < 1 || ! is_array( $data['bindings'] ?? null ) ||
			! is_array( $data['embed_forms'] ?? null ) ) {
			return null;
		}
		$bindings = array();
		foreach ( $data['bindings'] as $binding ) {
			if ( ! is_array( $binding ) || ! is_string( $binding['provider'] ?? null ) ||
				! is_string( $binding['external_form_id'] ?? null ) || ! Api_Client::uuid( $binding['target_form_id'] ?? null ) ||
				! is_string( $binding['webhook_secret'] ?? null ) || strlen( $binding['webhook_secret'] ) < 16 ) {
				return null;
			}
			$bindings[ self::key( $binding['provider'], $binding['external_form_id'] ) ] = array(
				'target_form_id' => $binding['target_form_id'], 'webhook_secret' => $binding['webhook_secret'],
				'large_attachments' => true === ( $binding['large_attachments'] ?? false ),
				'attachment_limit' => min( 8, max( 1, (int) ( $binding['attachment_limit'] ?? 8 ) ) ),
			);
		}
		$embed = array();
		foreach ( $data['embed_forms'] as $form ) {
			if ( is_array( $form ) && Api_Client::uuid( $form['id'] ?? null ) && is_string( $form['title'] ?? null ) ) {
				$embed[] = array( 'id' => $form['id'], 'title' => Fields::label( $form['title'], 200 ) );
			}
		}
		return array(
			'revision' => (int) $data['config_revision'], 'bindings' => $bindings, 'embed_forms' => $embed,
			'detected' => count( $forms ), 'connected' => count( $bindings ), 'inventory_hash' => $hash,
			'payment_setup_required' => false === ( $data['accepts_live_submissions'] ?? null ) && true !== ( $data['legacy_free_plan'] ?? null ),
		);
	}

	public function report_error( string $site_id, string $code ): void {
		$site = self::connection();
		$status = (array) get_option( self::STATUS_OPTION, array() );
		if ( ( $site['site_id'] ?? '' ) === $site_id && ( $status['error'] ?? null ) === $code ) {
			Api_Client::connector( 'delivery-report', array( 'error_code' => $code ), $site['site_token'] );
		}
	}

	private function failed( string $code ): bool {
		$code = Api_Client::error_code( $code, 'SYNC_FAILED' );
		update_option( self::STATUS_OPTION, array( 'at' => time(), 'error' => $code ), false );
		$site = self::connection();
		if ( ! empty( $site['site_id'] ) && ! in_array( $code, array( 'INVALID_SITE_TOKEN', 'UNAUTHORIZED', 'HTTP_401', 'HTTP_403', 'SITE_REVOKED' ), true ) ) {
			wp_schedule_single_event( time(), self::SYNC_ERROR_HOOK, array( $site['site_id'], $code ) );
		}
		return false;
	}

	private function lock(): bool {
		if ( add_option( self::LOCK_OPTION, time(), '', false ) ) {
			return true;
		}
		// Recover a crashed worker without disturbing an active one.
		if ( (int) get_option( self::LOCK_OPTION ) >= time() - 120 ) {
			return false;
		}
		delete_option( self::LOCK_OPTION );
		return add_option( self::LOCK_OPTION, time(), '', false );
	}
}
