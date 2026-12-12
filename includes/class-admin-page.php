<?php
namespace Uketori\Connector;

defined( 'ABSPATH' ) || exit;

final class Admin_Page {
	public const PENDING_PAIRING = 'uketori_connector_pending_pairing';
	private const SLUG = 'uketori-connector';

	/** @var Sync_Manager */
	private $sync;
	/** @var Dispatcher */
	private $dispatcher;

	public function __construct( Sync_Manager $sync, Dispatcher $dispatcher ) {
		$this->sync       = $sync;
		$this->dispatcher = $dispatcher;
	}

	public function register(): void {
		add_action( 'admin_menu', function () {
			add_options_page( 'Uketori Connector', 'Uketori Connector', 'manage_options', self::SLUG, array( $this, 'page' ) );
		} );
		add_action( 'admin_post_uketori_connector_start', array( $this, 'start' ) );
		add_action( 'admin_post_uketori_connector_callback', array( $this, 'callback' ) );
		add_action( 'admin_post_uketori_connector_code', array( $this, 'code' ) );
		add_action( 'admin_post_uketori_connector_sync', array( $this, 'sync_now' ) );
		add_action( 'admin_post_uketori_connector_disconnect', array( $this, 'disconnect' ) );
	}

	public function start(): void {
		$this->guard( 'start' );
		if ( Sync_Manager::connection() ) {
			$this->redirect( 'already_connected' );
		}
		$state    = self::random_token();
		$verifier = self::random_token();
		$site     = $this->site();
		$callback = add_query_arg( 'action', 'uketori_connector_callback', admin_url( 'admin-post.php' ) );
		update_option( self::PENDING_PAIRING, array(
			'state' => $state, 'verifier' => $verifier, 'user_id' => get_current_user_id(),
			'expires' => time() + 30 * MINUTE_IN_SECONDS, 'callback_url' => $callback, 'site' => $site,
		), false );
		$origin    = Api_Client::origin();
		$authorize = add_query_arg( $site + array(
			'callback_url' => $callback, 'state' => $state,
			'code_challenge' => self::base64url( hash( 'sha256', $verifier, true ) ),
		), $origin . '/admin/connect/wordpress' );
		$service_host = (string) wp_parse_url( $origin, PHP_URL_HOST );
		$allow_service_host = static function ( array $hosts ) use ( $service_host ): array {
			$hosts[] = $service_host;
			return $hosts;
		};
		add_filter( 'allowed_redirect_hosts', $allow_service_host );
		wp_safe_redirect( $authorize, 302, 'Uketori Connector' );
		remove_filter( 'allowed_redirect_hosts', $allow_service_host );
		exit;
	}

	public function callback(): void {
		$this->guard();
		if ( Sync_Manager::connection() ) {
			$this->redirect( 'already_connected' );
		}
		$pending = (array) get_option( self::PENDING_PAIRING, array() );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- this callback authenticates the random, short-lived PKCE state.
		$state = isset( $_GET['state'] ) && is_string( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) && is_string( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $pending['state'] ) || get_current_user_id() !== $pending['user_id'] || time() > $pending['expires'] ||
			! hash_equals( $pending['state'], $state ) || ! self::valid_code( $code ) ) {
			$this->redirect( 'invalid_pairing' );
		}
		delete_option( self::PENDING_PAIRING );
		$this->exchange( $pending['site'] + array(
			'code' => $code, 'verifier' => $pending['verifier'], 'callback_url' => $pending['callback_url'],
		) );
	}

	public function code(): void {
		$this->guard();
		check_admin_referer( 'uketori_connector_code' );
		if ( Sync_Manager::connection() ) {
			$this->redirect( 'already_connected' );
		}
		$code = isset( $_POST['code'] ) && is_string( $_POST['code'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['code'] ) ) ) : '';
		if ( ! self::valid_code( $code ) ) {
			$this->redirect( 'invalid_pairing' );
		}
		$this->exchange( $this->site() + array( 'code' => $code ) );
	}

	public function sync_now(): void {
		$this->guard( 'sync' );
		$this->redirect( $this->sync->sync() ? 'synced' : 'sync_failed' );
	}

	public function disconnect(): void {
		$this->guard( 'disconnect' );
		$connection = Sync_Manager::connection();
		if ( ! empty( $connection['site_token'] ) ) {
			$response = Api_Client::connector( 'disconnect', array(), $connection['site_token'] );
			if ( ! $response['ok'] && ! in_array( $response['status'], array( 401, 403, 404 ), true ) ) {
				$this->redirect( 'disconnect_failed' );
			}
		}
		Plugin::remove_connection();
		$this->redirect( 'disconnected' );
	}

	public function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$connection = Sync_Manager::connection();
		$config     = Sync_Manager::config();
		$status     = (array) get_option( Sync_Manager::STATUS_OPTION, array() );
		$manage_url = Api_Client::origin() . '/admin/wordpress';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only notice, matched to fixed labels below.
		$notice = isset( $_GET['uketori_notice'] ) && is_string( $_GET['uketori_notice'] ) ? sanitize_key( wp_unslash( $_GET['uketori_notice'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap">
			<h1>Uketori Connector</h1>
			<?php $this->notice( $notice ); ?>
			<?php if ( $connection ) : ?>
				<dl>
					<dt><?php esc_html_e( '接続状態', 'uketori-connector' ); ?></dt>
					<dd><?php esc_html_e( '接続済み', 'uketori-connector' ); ?></dd>
					<dt><?php esc_html_e( 'サイト（クライアント名）', 'uketori-connector' ); ?></dt>
					<dd><?php echo esc_html( (string) $connection['client_name'] ); ?></dd>
					<dt><?php esc_html_e( '検出フォーム件数', 'uketori-connector' ); ?></dt>
					<dd><?php echo esc_html( number_format_i18n( (int) ( $config['detected'] ?? 0 ) ) ); ?></dd>
					<dt><?php esc_html_e( '連携中フォーム件数', 'uketori-connector' ); ?></dt>
					<dd><?php echo esc_html( number_format_i18n( (int) ( $config['connected'] ?? 0 ) ) ); ?></dd>
					<dt><?php esc_html_e( '同期状態', 'uketori-connector' ); ?></dt>
					<dd>
						<?php if ( ! empty( $status['error'] ) ) : ?>
							<?php esc_html_e( '通信エラー', 'uketori-connector' ); ?>
						<?php elseif ( empty( $status['at'] ) ) : ?>
							<?php esc_html_e( '反映待ち', 'uketori-connector' ); ?>
						<?php else : ?>
							<?php esc_html_e( '反映完了', 'uketori-connector' ); ?>
							<?php echo esc_html( wp_date( 'Y-m-d H:i', (int) $status['at'] ) ); ?>
						<?php endif; ?>
					</dd>
				</dl>
				<?php if ( true === ( $config['payment_setup_required'] ?? false ) ) : ?>
					<div class="notice notice-warning inline">
						<p><strong><?php esc_html_e( '支払い方法が未設定です（このままでは本番のお問い合わせを配信できません）', 'uketori-connector' ); ?></strong></p>
						<p><?php esc_html_e( '先にカード登録を済ませても、準備・管理画面からのテスト送信の間はずっと0円です。最初の本番問い合わせを受け取った時点から課金がスタートします（1フォーム月額500円）。', 'uketori-connector' ); ?></p>
						<p><a class="button button-primary" href="<?php echo esc_url( add_query_arg( 'return_path', '/admin/wordpress', Api_Client::origin() . '/admin/billing' ) ); ?>"><?php esc_html_e( '支払い方法を設定する（本番受信まで0円）', 'uketori-connector' ); ?></a></p>
					</div>
				<?php endif; ?>
				<?php $this->button( 'sync', __( '今すぐ同期', 'uketori-connector' ), 'primary' ); ?>
				<p><a class="button" href="<?php echo esc_url( $manage_url ); ?>"><?php esc_html_e( 'Uketori管理画面を開く', 'uketori-connector' ); ?></a></p>
				<?php $this->button( 'disconnect', __( '接続を解除', 'uketori-connector' ) ); ?>
			<?php else : ?>
				<p><?php esc_html_e( '接続すると、サイト情報とフォームの項目定義をUketoriに同期します。Uketoriで連携を有効にしたフォームの送信内容と添付を転送します。', 'uketori-connector' ); ?></p>
				<p><a href="<?php echo esc_url( Api_Client::origin() . '/privacy' ); ?>"><?php esc_html_e( 'Uketoriのプライバシーポリシー', 'uketori-connector' ); ?></a></p>
				<?php $this->button( 'start', __( 'Uketoriと接続する', 'uketori-connector' ), 'primary' ); ?>
				<h2><?php esc_html_e( 'ワンタイム連携コード', 'uketori-connector' ); ?></h2>
				<p><a href="<?php echo esc_url( $manage_url ); ?>"><?php esc_html_e( 'Uketoriで連携コードを発行する', 'uketori-connector' ); ?></a></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="uketori_connector_code">
					<?php wp_nonce_field( 'uketori_connector_code' ); ?>
					<label for="uketori-connection-code"><?php esc_html_e( '連携コード', 'uketori-connector' ); ?></label>
					<input type="text" id="uketori-connection-code" name="code" required maxlength="128" autocomplete="off">
					<?php submit_button( __( '連携コードで接続', 'uketori-connector' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	private function exchange( array $payload ): void {
		$response = Api_Client::connector( 'pair-exchange', $payload );
		$data     = $response['data'];
		if ( ! $response['ok'] || ! is_array( $data ) || ! Api_Client::uuid( $data['site_id'] ?? null ) ||
			! self::valid_code( $data['site_token'] ?? '' ) || ! self::valid_code( $data['ping_secret'] ?? '' ) ||
			! is_string( $data['client_name'] ?? null ) ) {
			$this->redirect( 'pairing_failed' );
		}
		$connection = array(
			'site_id' => $data['site_id'], 'site_token' => $data['site_token'],
			'ping_secret' => $data['ping_secret'], 'client_name' => Fields::label( $data['client_name'], 200 ),
		);
		if ( ! update_option( Sync_Manager::CONNECTION_OPTION, $connection, false ) && Sync_Manager::connection() !== $connection ) {
			Api_Client::connector( 'disconnect', array(), $connection['site_token'] );
			$this->redirect( 'pairing_failed' );
		}
		delete_option( self::PENDING_PAIRING );
		// A network-activated plugin may meet a site added after activation.
		// Create this site's retry tables and start its schedules now.
		Retry_Queue::install();
		Plugin::ensure_schedule();
		$this->sync->sync();
		$this->redirect( 'connected' );
	}

	private function site(): array {
		$site_url = site_url( '/' );
		$rest_url = get_rest_url( null, 'uketori/v1/ping' );
		$site_parts = wp_parse_url( $site_url );
		$rest_parts = wp_parse_url( $rest_url );
		$name = Fields::label( get_bloginfo( 'name', 'raw' ), 200 );
		$site = array( 'site_url' => $site_url, 'site_name' => $name ?: ( $site_parts['host'] ?? $site_url ) );
		if ( 'https' === ( $site_parts['scheme'] ?? '' ) && 'https' === ( $rest_parts['scheme'] ?? '' ) &&
			strcasecmp( $site_parts['host'] ?? '', $rest_parts['host'] ?? '' ) === 0 &&
			( $site_parts['port'] ?? 443 ) === ( $rest_parts['port'] ?? 443 ) ) {
			$site['ping_url'] = $rest_url;
		}
		return $site;
	}

	private function guard( string $action = '' ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'この操作を行う権限がありません。', 'uketori-connector' ), '', array( 'response' => 403 ) );
		}
		if ( '' !== $action ) {
			check_admin_referer( 'uketori_connector_' . $action );
		}
	}

	private function button( string $action, string $label, string $style = 'secondary' ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( 'uketori_connector_' . $action ); ?>">
			<?php
			wp_nonce_field( 'uketori_connector_' . $action );
			submit_button( $label, $style, 'submit', false );
			?>
		</form>
		<?php
	}

	private function notice( string $key ): void {
		$success = array(
			'connected' => __( 'Uketoriに接続しました。', 'uketori-connector' ),
			'synced' => __( '設定を同期しました。', 'uketori-connector' ),
			'disconnected' => __( '接続を解除しました。', 'uketori-connector' ),
		);
		$errors = array(
			'invalid_pairing' => __( '連携コードまたは認可の有効期限を確認して、もう一度お試しください。', 'uketori-connector' ),
			'already_connected' => __( 'このサイトはすでに接続されています。', 'uketori-connector' ),
			'pairing_failed' => __( '接続できませんでした。連携コードの有効期限と通信状態を確認してください。', 'uketori-connector' ),
			'sync_failed' => __( '同期できませんでした。', 'uketori-connector' ),
			'disconnect_failed' => __( '接続を解除できませんでした。通信状態を確認して、もう一度お試しください。', 'uketori-connector' ),
		);
		$text = $success[ $key ] ?? $errors[ $key ] ?? '';
		if ( '' !== $text ) {
			printf( '<div class="notice %s"><p>%s</p></div>', isset( $success[ $key ] ) ? 'notice-success' : 'notice-error', esc_html( $text ) );
		}
	}

	private function redirect( string $notice ): void {
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'uketori_notice' => $notice ), admin_url( 'options-general.php' ) ) );
		exit;
	}

	private static function valid_code( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[a-zA-Z0-9_-]{6,128}$/D', $value );
	}

	private static function random_token(): string {
		return self::base64url( random_bytes( 32 ) );
	}

	private static function base64url( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}
}
