<?php
namespace Uketori\Connector;

defined( 'ABSPATH' ) || exit;

final class Api_Client {
	public static function origin(): string {
		// A developer can point a local installation at its own connector API.
		$value = defined( 'UKETORI_CONNECTOR_API_ORIGIN' ) ? UKETORI_CONNECTOR_API_ORIGIN : '';
		if ( is_string( $value ) && preg_match( '~^https://[a-z0-9.-]+(?::[0-9]+)?$|^http://(?:localhost|127\.0\.0\.1)(?::[0-9]+)?$~iD', $value ) ) {
			return $value;
		}
		return 'https://uketori.app';
	}

	public static function connector( string $action, array $payload, string $token = '', float $deadline = 0 ): array {
		return self::post( '/api/v1/wordpress/connector/' . $action, $payload, $token, '', $deadline );
	}

	public static function webhook( string $form_id, array $payload, string $token, string $secret, float $deadline ): array {
		return self::post( '/api/webhook/' . rawurlencode( $form_id ), $payload, $token, $secret, $deadline );
	}

	private static function post( string $path, array $payload, string $token, string $secret, float $deadline ): array {
		$body = wp_json_encode( $payload ?: (object) array(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $body ) {
			return self::failure( 400, 'INVALID_PAYLOAD' );
		}
		$timeout = self::timeout( $deadline );
		if ( $timeout <= 0 ) {
			return self::failure( 0, 'NETWORK_ERROR' );
		}
		$headers = array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' );
		if ( '' !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}
		if ( '' !== $secret ) {
			$headers['X-Uketori-Connector'] = 'wordpress';
			$headers['X-Webhook-Signature'] = 'sha256=' . hash_hmac( 'sha256', $body, $secret );
		}
		$response = wp_remote_post(
			self::origin() . $path,
			array(
				'body' => $body, 'headers' => $headers, 'timeout' => $timeout,
				'redirection' => 0, 'limit_response_size' => 2097152,
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::failure( 0, 'NETWORK_ERROR' );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$value  = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status >= 200 && $status < 300 && is_array( $value ) && true === ( $value['success'] ?? null ) ) {
			return array( 'ok' => true, 'status' => $status, 'code' => null, 'data' => $value['data'] ?? $value );
		}
		if ( $status >= 200 && $status < 300 ) {
			return self::failure( 502, 'INVALID_RESPONSE' );
		}
		$code = $value['code'] ?? $value['error']['code'] ?? '';
		return self::failure( $status, self::error_code( $code, 'HTTP_' . $status ) );
	}

	public static function upload( string $url, string $mime, string $bytes, float $deadline ): array {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) ||
			isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ||
			0 !== strpos( $parts['path'] ?? '', '/storage/v1/object/upload/sign/uketori-attachments/' ) ||
			empty( $parts['query'] ) ) {
			return self::failure( 502, 'INVALID_UPLOAD_URL' );
		}
		$timeout = self::timeout( $deadline, 20 );
		if ( $timeout <= 0 ) {
			return self::failure( 0, 'NETWORK_ERROR' );
		}
		$response = wp_safe_remote_request(
			$url,
			array(
				'method' => 'PUT', 'body' => $bytes,
				'headers' => array( 'Content-Type' => $mime, 'Cache-Control' => 'max-age=0' ),
				'timeout' => $timeout, 'redirection' => 0, 'limit_response_size' => 8192,
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::failure( 0, 'NETWORK_ERROR' );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status >= 200 && $status < 300 ) {
			return array( 'ok' => true, 'status' => $status, 'code' => null, 'data' => array() );
		}
		return self::failure( $status, 'UPLOAD_HTTP_' . $status );
	}

	public static function failure( int $status, string $code ): array {
		return array( 'ok' => false, 'status' => $status, 'code' => $code, 'data' => array() );
	}

	public static function transient( array $response ): bool {
		$status = (int) $response['status'];
		return 0 === $status || 429 === $status || $status >= 500;
	}

	public static function error_code( $value, string $fallback ): string {
		return is_string( $value ) && preg_match( '/^[A-Z0-9_]{1,48}$/D', $value ) ? $value : $fallback;
	}

	public static function uuid( $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/Di', $value );
	}

	private static function timeout( float $deadline, float $maximum = 5 ): float {
		return $deadline > 0 ? max( 0, min( $maximum, $deadline - microtime( true ) ) ) : $maximum;
	}
}
