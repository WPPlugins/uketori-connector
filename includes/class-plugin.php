<?php
namespace Uketori\Connector;

defined( 'ABSPATH' ) || exit;

final class Plugin {
	public static function boot(): void {
		$adapters = array(
			new Adapter_CF7(), new Adapter_Elementor(), new Adapter_WPForms(), new Adapter_Gravity(),
			new Adapter_Ninja(), new Adapter_MW_WP_Form(), new Adapter_Snow_Monkey(),
		);
		$sync       = new Sync_Manager( $adapters );
		$dispatcher = new Dispatcher();
		$admin      = new Admin_Page( $sync, $dispatcher );
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) );
		add_action( 'init', array( self::class, 'ensure_schedule' ), 20 );
		$sync->register();
		$dispatcher->register();
		$admin->register();
		Embed::register();
		foreach ( $adapters as $adapter ) {
			$adapter->register( array( $dispatcher, 'capture' ) );
		}
		add_action( 'admin_init', array( self::class, 'privacy' ) );
	}

	public static function activate( bool $network_wide = false ): void {
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) );
		self::each_site( $network_wide, function () {
			Retry_Queue::install();
			self::ensure_schedule();
		} );
	}

	public static function deactivate( bool $network_wide = false ): void {
		self::each_site( $network_wide, function () {
			self::clear_scheduled();
			Retry_Queue::purge();
			delete_option( Sync_Manager::LOCK_OPTION );
			delete_option( Admin_Page::PENDING_PAIRING );
		} );
	}

	public static function uninstall(): void {
		self::each_site( is_multisite(), function () {
			self::clear_scheduled();
			self::clear_options();
			Retry_Queue::uninstall();
		} );
	}

	public static function remove_connection(): void {
		self::clear_options();
		Retry_Queue::purge();
		self::clear_scheduled();
	}

	public static function schedules( array $schedules ): array {
		$schedules['uketori_every_minute'] = array( 'interval' => MINUTE_IN_SECONDS, 'display' => __( 'Uketori（1分ごと）', 'uketori-connector' ) );
		$schedules['uketori_every_five_minutes'] = array( 'interval' => 5 * MINUTE_IN_SECONDS, 'display' => __( 'Uketori（5分ごと）', 'uketori-connector' ) );
		return $schedules;
	}

	public static function ensure_schedule(): void {
		// Stay idle until the site is connected, and drop events left from an
		// earlier connection.
		if ( empty( Sync_Manager::connection()['site_token'] ) ) {
			foreach ( array( Sync_Manager::SYNC_HOOK, Dispatcher::RETRY_HOOK, Sync_Manager::WAKE_HOOK ) as $hook ) {
				if ( wp_next_scheduled( $hook ) ) {
					self::clear_scheduled();
					break;
				}
			}
			return;
		}
		if ( ! wp_next_scheduled( Sync_Manager::SYNC_HOOK ) ) {
			wp_schedule_event( time() + 300, 'uketori_every_five_minutes', Sync_Manager::SYNC_HOOK );
		}
		if ( ! wp_next_scheduled( Dispatcher::RETRY_HOOK ) ) {
			wp_schedule_event( time() + 60, 'uketori_every_minute', Dispatcher::RETRY_HOOK );
		}
	}

	public static function finish_response(): void {
		static $finished = false;
		if ( $finished ) {
			return;
		}
		$finished = true;
		ignore_user_abort( true );
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}
	}

	public static function privacy(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content( 'Uketori Connector', wp_kses_post(
			__( 'このサイトでUketoriに接続したフォームを最終送信すると、入力内容と添付がUketoriへ転送されます。添付はUketoriが利用するSupabase Storageに直接送信されます。通信障害時のみ、WordPressは再送用コピーを一時保存します。再送成功、恒久エラー、または再送期限到達時に削除されます。', 'uketori-connector' ) .
			' <a href="' . esc_url( Api_Client::origin() . '/privacy' ) . '">' . esc_html__( 'Uketoriのプライバシーポリシー', 'uketori-connector' ) . '</a>'
		) );
	}

	private static function clear_options(): void {
		foreach ( array( Sync_Manager::CONNECTION_OPTION, Sync_Manager::CONFIG_OPTION, Sync_Manager::STATUS_OPTION,
			Sync_Manager::LOCK_OPTION, Admin_Page::PENDING_PAIRING ) as $option ) {
			delete_option( $option );
		}
	}

	private static function clear_scheduled(): void {
		foreach ( array( Sync_Manager::SYNC_HOOK, Sync_Manager::WAKE_HOOK, Dispatcher::RETRY_HOOK, Dispatcher::REPORT_HOOK, Sync_Manager::SYNC_ERROR_HOOK ) as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}

	private static function each_site( bool $network_wide, callable $operation ): void {
		if ( ! $network_wide || ! is_multisite() ) {
			$operation();
			return;
		}
		foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $id ) {
			switch_to_blog( (int) $id );
			try {
				$operation();
			} finally {
				restore_current_blog();
			}
		}
	}
}
