<?php
namespace Uketori\Connector;

defined( 'ABSPATH' ) || exit;

interface Adapter {
	public function provider(): string;

	/** @return array<string,array> Inventory keyed by provider form ID. */
	public function discover(): array;

	public function register( callable $capture ): void;
}

final class Fields {
	public static function inventory( string $provider, string $id, string $title, array $fields ): array {
		return array(
			'provider' => $provider, 'external_form_id' => $id,
			'title' => self::label( $title ?: $id, 200 ), 'fields_snapshot' => array_slice( array_values( $fields ), 0, 100 ),
			'has_file_field' => in_array( 'file', array_column( $fields, 'type' ), true ),
		);
	}

	public static function make( string $id, $label, $type = 'text', $required = false, $options = array() ): array {
		$type  = self::type( $type );
		$field = array(
			'id' => $id,
			'label' => self::label( is_scalar( $label ) && '' !== trim( (string) $label ) ? (string) $label : $id ),
			'type' => $type,
			'required' => in_array( $required, array( true, 1, '1', 'yes', 'true', 'required', 'on' ), true ),
		);
		if ( in_array( $type, array( 'radio', 'select', 'multiselect' ), true ) && $options ) {
			$field['options'] = self::options( $options );
		}
		return $field;
	}

	public static function type( $value ): string {
		$value = is_scalar( $value ) ? strtolower( (string) $value ) : '';
		$types = array(
			'email' => array( 'email', 'listemail' ),
			'tel' => array( 'tel', 'phone', 'phone-number', 'phone_number' ),
			'textarea' => array( 'textarea', 'paragraph', 'comments' ),
			'select' => array( 'select', 'dropdown', 'listselect' ),
			'checkbox' => array( 'checkbox', 'acceptance', 'consent', 'agree', 'single-checkbox', 'agreement' ),
			'multiselect' => array( 'listcheckbox', 'listmultiselect', 'multiselect', 'checkboxes', 'checkbox-group' ),
			'radio' => array( 'radio', 'listradio' ),
			'file' => array( 'file', 'fileupload', 'file-upload', 'upload', 'file_upload', 'image' ),
			'number' => array( 'number', 'numeric', 'range' ),
			'date' => array( 'date', 'datepicker' ),
			'time' => array( 'time' ),
			'datetime-local' => array( 'datetime', 'datetime-local' ),
			'postal_code' => array( 'zip', 'zip-code', 'zipcode', 'postal_code' ),
		);
		foreach ( $types as $type => $aliases ) {
			if ( in_array( $value, $aliases, true ) ) {
				return $type;
			}
		}
		return 'text';
	}

	public static function technical( $type ): bool {
		return is_string( $type ) && in_array(
			strtolower( $type ),
			array( 'submit', 'button', 'reset', 'html', 'divider', 'page', 'step', 'captcha', 'recaptcha', 'recaptcha_v3', 'hcaptcha', 'turnstile', 'honeypot', 'antispam', 'spam', 'section', 'content' ),
			true
		);
	}

	/** Add raw input values without coercing checkbox arrays, zero, or false. */
	public static function values( array $fields, array $values ): array {
		$result = array();
		foreach ( $fields as $field ) {
			$id = $field['id'];
			if ( ! array_key_exists( $id, $values ) ) {
				continue;
			}
			$value = $values[ $id ];
			// Actual uploaded files are sent as reserved attachments. Keep useful file URLs only.
			if ( 'file' === $field['type'] ) {
				$value = self::public_file_urls( $value );
				if ( null === $value ) {
					continue;
				}
			}
			unset( $field['required'], $field['options'] );
			$match = strtolower( $id . ' ' . $field['label'] );
			if ( preg_match( '/(?:confirm|repeat|retype|確認|再入力|予備|管理者|backup|admin|staff|fax|ファックス)/u', $match ) ) {
				// Keep the value visible while preventing it from being treated as the primary contact.
				$field['type'] = 'text';
			} elseif ( 'email' === $field['type'] && ! isset( $result['primary_email'] ) ) {
				$field['role'] = 'email';
				$result['primary_email'] = true;
			} elseif ( 'tel' === $field['type'] && ! isset( $result['primary_phone'] ) ) {
				$field['role'] = 'phone';
				$result['primary_phone'] = true;
			}
			$result[] = $field + array( 'value' => $value );
		}
		unset( $result['primary_email'], $result['primary_phone'] );
		return array_values( $result );
	}

	/**
	 * Files to forward, taken only from the local paths that a form plugin
	 * reports in its own upload record for this submission. Submitted field
	 * values are never turned into file paths. A path must be a PHP upload of
	 * this request or sit inside one of the provider's own upload directories,
	 * outside that provider's temporary directory.
	 *
	 * @param array<string,array> $fields         Field definitions keyed by field ID.
	 * @param array<string,mixed> $local_paths    Provider-reported paths keyed by field ID.
	 * @param string[]            $allowed_roots  Directories owned by the provider.
	 * @param string[]            $excluded_roots Provider temporary directories inside those roots.
	 */
	public static function upload_sources( array $fields, array $local_paths, array $allowed_roots = array(), array $excluded_roots = array() ): array {
		$result = array();
		$seen   = array();
		foreach ( $fields as $field ) {
			$id = $field['id'];
			if ( 'file' !== $field['type'] || ! isset( $local_paths[ $id ] ) ) {
				continue;
			}
			foreach ( (array) $local_paths[ $id ] as $path ) {
				$real = self::local_file( $path, $allowed_roots, $excluded_roots );
				if ( null !== $real && ! isset( $seen[ $real ] ) ) {
					$seen[ $real ] = true;
					$result[]      = array( 'field_id' => $id, 'path' => $real );
				}
			}
		}
		return $result;
	}

	/**
	 * Resolve a provider-reported path to a readable file that the provider
	 * owns, using the same rules as upload_sources().
	 *
	 * @param mixed    $path           Provider-reported local path.
	 * @param string[] $allowed_roots  Directories owned by the provider.
	 * @param string[] $excluded_roots Provider temporary directories inside those roots.
	 */
	public static function local_file( $path, array $allowed_roots, array $excluded_roots = array() ): ?string {
		if ( ! is_string( $path ) || '' === $path || strlen( $path ) > 4096 || preg_match( '/[[:cntrl:]]/', $path ) ) {
			return null;
		}
		$real = realpath( $path );
		return $real && self::trusted_path( $real, $allowed_roots, $excluded_roots ) ? $real : null;
	}

	/**
	 * Resolve a plain file name that a provider keeps directly inside its own
	 * temporary directory. Names with a directory part are rejected.
	 *
	 * @param mixed $name File name reported for an upload of this request.
	 */
	public static function temporary_file( $name, string $directory ): ?string {
		$root = self::root( $directory );
		if ( null === $root || ! is_string( $name ) || '' === $name || '.' === $name[0] || strlen( $name ) > 255 ||
			preg_match( '/[[:cntrl:]\/\\\\]/', $name ) || wp_basename( $name ) !== $name ) {
			return null;
		}
		$real = realpath( $root . DIRECTORY_SEPARATOR . $name );
		return $real && dirname( $real ) === $root && is_file( $real ) ? $real : null;
	}

	/** A directory under the WordPress uploads directory, or an empty string. */
	public static function upload_dir( string $child ): string {
		$base = wp_get_upload_dir()['basedir'] ?? '';
		return is_string( $base ) && '' !== $base ? rtrim( $base, '/\\' ) . '/' . $child : '';
	}

	/** A URL under the WordPress uploads URL, or an empty string. */
	public static function upload_url( string $child ): string {
		$base = wp_get_upload_dir()['baseurl'] ?? '';
		return is_string( $base ) && '' !== $base ? rtrim( $base, '/' ) . '/' . $child : '';
	}

	/**
	 * Map a provider-generated URL inside $base_url to the same relative path
	 * inside $base_dir. The result still has to pass local_file().
	 *
	 * @param mixed $url Provider-generated file URL.
	 */
	public static function url_to_path( $url, string $base_url, string $base_dir ): ?string {
		$prefix = rtrim( $base_url, '/' ) . '/';
		if ( ! is_string( $url ) || '/' === $prefix || '' === $base_dir || 0 !== strpos( $url, $prefix ) ) {
			return null;
		}
		$relative = rawurldecode( (string) strtok( substr( $url, strlen( $prefix ) ), '?#' ) );
		if ( '' === $relative || strlen( $relative ) > 4096 || preg_match( '/[[:cntrl:]]/', $relative ) ) {
			return null;
		}
		return rtrim( $base_dir, '/\\' ) . '/' . $relative;
	}

	public static function label( string $value, int $max = 100 ): string {
		$value = sanitize_text_field( html_entity_decode( $value, ENT_QUOTES, 'UTF-8' ) );
		if ( preg_match_all( '/./us', $value, $match ) && count( $match[0] ) > $max ) {
			return implode( '', array_slice( $match[0], 0, $max ) );
		}
		return $value;
	}

	private static function options( $raw ): array {
		$values = is_string( $raw ) ? preg_split( '/\R/u', $raw ) : $raw;
		$output = array();
		foreach ( (array) $values as $key => $option ) {
			if ( is_string( $option ) && false !== strpos( $option, '|' ) ) {
				list( $label, $value ) = explode( '|', $option, 2 );
			} elseif ( is_array( $option ) ) {
				$label = $option['label'] ?? $option['text'] ?? '';
				$value = $option['value'] ?? $label;
			} else {
				$label = $option;
				$value = is_string( $key ) ? $key : $option;
			}
			if ( ! is_scalar( $value ) || ! is_scalar( $label ) ) {
				continue;
			}
			$value = self::label( (string) $value );
			$label = self::label( (string) $label );
			if ( '' !== $value && '' !== $label ) {
				$output[ $value ] = array( 'value' => $value, 'label' => $label );
			}
		}
		return array_slice( array_values( $output ), 0, 100 );
	}

	/**
	 * Accept a PHP upload of this request, or a file inside a directory the
	 * provider owns. The rest of the uploads directory is never trusted, and a
	 * provider's temporary directory holds other visitors' in-flight uploads.
	 */
	private static function trusted_path( string $real, array $allowed_roots, array $excluded_roots ): bool {
		if ( ! is_file( $real ) || ! is_readable( $real ) ) {
			return false;
		}
		if ( is_uploaded_file( $real ) ) {
			return true;
		}
		foreach ( $excluded_roots as $directory ) {
			if ( self::inside( $real, $directory ) ) {
				return false;
			}
		}
		foreach ( $allowed_roots as $directory ) {
			if ( self::inside( $real, $directory ) ) {
				return true;
			}
		}
		return false;
	}

	/** @param mixed $directory */
	private static function inside( string $real, $directory ): bool {
		$root = self::root( $directory );
		return null !== $root && 0 === strpos( $real, $root . DIRECTORY_SEPARATOR );
	}

	/** @param mixed $directory */
	private static function root( $directory ): ?string {
		$root = is_string( $directory ) && '' !== $directory ? realpath( $directory ) : false;
		$root = $root && is_dir( $root ) ? rtrim( $root, '/\\' ) : '';
		return '' !== $root ? $root : null;
	}

	private static function public_file_urls( $value ) {
		$urls = self::file_urls( $value );
		if ( ! $urls ) {
			return null;
		}
		return is_array( $value ) || count( $urls ) > 1 ? $urls : $urls[0];
	}

	private static function file_urls( $value ): array {
		$values = is_array( $value ) ? $value : ( is_string( $value ) ? preg_split( '/[\r\n,]+/', $value ) : array() );
		$output = array();
		foreach ( $values as $candidate ) {
			if ( is_string( $candidate ) && preg_match( '~^https?://~i', trim( $candidate ) ) ) {
				$output[] = trim( $candidate );
			}
		}
		return $output;
	}
}
