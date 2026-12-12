<?php
namespace Uketori\Connector;

defined( 'ABSPATH' ) || exit;

final class Adapter_WPForms implements Adapter {
	/** @var array<string,array<string,int>> Uploads received in this request, by form and field ID. */
	private $uploads = array();

	public function provider(): string {
		return 'wpforms';
	}

	public function discover(): array {
		$forms = array();
		if ( ! function_exists( 'wpforms' ) || ! isset( wpforms()->form ) ) {
			return $forms;
		}
		foreach ( (array) wpforms()->form->get() as $post ) {
			if ( ! is_object( $post ) || empty( $post->ID ) ) {
				continue;
			}
			$id   = (string) $post->ID;
			$data = function_exists( 'wpforms_decode' ) ? wpforms_decode( $post->post_content ) : json_decode( $post->post_content, true );
			$forms[ $id ] = Fields::inventory( $this->provider(), $id, $post->post_title, $this->fields( (array) ( $data['fields'] ?? array() ) ) );
		}
		return $forms;
	}

	public function register( callable $capture ): void {
		add_action( 'wpforms_process_before', array( $this, 'observe' ), 1, 2 );
		add_action( 'wpforms_process_complete', function ( $entries, $entry, $form_data, $entry_id ) use ( $capture ) {
			$id = (string) ( $form_data['id'] ?? '' );
			if ( '' === $id ) {
				return;
			}
			$uploads = $this->uploads[ $id ] ?? array();
			unset( $this->uploads[ $id ] );
			$fields = $this->fields( (array) ( $form_data['fields'] ?? array() ) );
			$values = array();
			$paths  = array();
			foreach ( (array) $entries as $key => $field ) {
				if ( ! is_array( $field ) || Fields::technical( $field['type'] ?? '' ) ) {
					continue;
				}
				$field_id = (string) ( $field['id'] ?? $key );
				if ( ! isset( $fields[ $field_id ] ) ) {
					// The form definition alone decides which fields carry files.
					if ( 'file' === Fields::type( $field['type'] ?? '' ) ) {
						continue;
					}
					$fields[ $field_id ] = Fields::make( $field_id, $field['name'] ?? $field_id, $field['type'] ?? 'text' );
				}
				if ( 'file' !== $fields[ $field_id ]['type'] ) {
					$raw = $field['value_raw'] ?? null;
					$values[ $field_id ] = is_array( $raw ) ? $raw : ( $field['value'] ?? $raw );
					continue;
				}
				unset( $values[ $field_id ] );
				foreach ( $this->stored_files( $field, $form_data, $uploads[ $field_id ] ?? 0 ) as $file ) {
					$paths[ $field_id ][] = $file['path'];
					if ( null !== $file['url'] ) {
						$values[ $field_id ][] = $file['url'];
					}
				}
			}
			list( $roots, $excluded ) = $this->upload_roots();
			$capture( $this->provider(), $id, Fields::values( $fields, $values ), Fields::upload_sources( $fields, $paths, $roots, $excluded ) );
		}, 20, 4 );
	}

	/**
	 * Record the file-upload fields that received a file in this request, before
	 * WPForms moves the files. Classic fields arrive as PHP uploads. Modern
	 * fields name files that WPForms' upload endpoint placed in its temporary
	 * directory.
	 *
	 * @param mixed $entry     Submitted entry, unused.
	 * @param mixed $form_data Form definition.
	 */
	public function observe( $entry, $form_data ): void {
		$id = is_array( $form_data ) ? absint( $form_data['id'] ?? 0 ) : 0;
		if ( ! $id ) {
			return;
		}
		$temporary = $this->upload_roots()[1][0];
		$seen      = array();
		foreach ( (array) ( $form_data['fields'] ?? array() ) as $key => $field ) {
			if ( ! is_array( $field ) || 'file-upload' !== ( $field['type'] ?? '' ) ) {
				continue;
			}
			$field_id = absint( $field['id'] ?? $key );
			$input    = 'wpforms_' . $id . '_' . $field_id;
			$count    = 0;
			// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- WPForms verifies the submission before this action. Each value is checked below as a PHP upload or a plain file name in WPForms' temporary directory and is never stored or output.
			if ( isset( $_FILES[ $input ]['tmp_name'] ) ) {
				foreach ( (array) $_FILES[ $input ]['tmp_name'] as $tmp_name ) {
					if ( is_string( $tmp_name ) && '' !== $tmp_name && is_uploaded_file( $tmp_name ) ) {
						++$count;
					}
				}
			}
			$posted = isset( $_POST[ $input ] ) && is_string( $_POST[ $input ] ) ? json_decode( wp_unslash( $_POST[ $input ] ), true ) : null;
			// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			foreach ( is_array( $posted ) ? $posted : array() as $file ) {
				if ( is_array( $file ) && null !== Fields::temporary_file( $file['file'] ?? null, $temporary ) ) {
					++$count;
				}
			}
			if ( $count ) {
				$seen[ (string) $field_id ] = $count;
			}
		}
		$this->uploads[ (string) $id ] = $seen;
	}

	/**
	 * Files WPForms stored for a field that received uploads in this request,
	 * read from its structured file metadata. Modern fields list each file in
	 * value_raw. Classic fields describe one file on the field itself. A URL
	 * is kept only when it points at the verified file.
	 */
	private function stored_files( array $field, array $form_data, int $limit ): array {
		if ( $limit < 1 ) {
			return array();
		}
		list( $roots, $excluded, $base_url ) = $this->upload_roots();
		$rows  = is_array( $field['value_raw'] ?? null ) ? $field['value_raw'] : array( $field );
		$files = array();
		foreach ( $rows as $row ) {
			if ( count( $files ) >= $limit ) {
				break;
			}
			$name = is_array( $row ) ? ( $row['file'] ?? null ) : null;
			if ( ! is_string( $name ) || '' === $name || '.' === $name[0] || wp_basename( $name ) !== $name ||
				! is_string( $row['value'] ?? null ) || ! preg_match( '~^https?://~i', $row['value'] ) ) {
				continue;
			}
			$url  = $row['value'];
			$real = Fields::local_file( Fields::url_to_path( $url, $base_url, $roots[0] ), $roots, $excluded );
			if ( null === $real || wp_basename( $real ) !== $name ) {
				// WPForms keeps each form's uploads in "{id}-{hash}" under its directory.
				$url  = null;
				$real = null;
				if ( is_scalar( $form_data['created'] ?? null ) ) {
					$form_id = absint( $form_data['id'] ?? 0 );
					$real    = Fields::local_file( $roots[0] . '/' . $form_id . '-' . md5( $form_id . $form_data['created'] ) . '/' . $name, $roots, $excluded );
					$real    = null !== $real && wp_basename( $real ) === $name ? $real : null;
				}
			}
			if ( null !== $real ) {
				$files[] = array( 'path' => $real, 'url' => $url );
			}
		}
		return $files;
	}

	/** @return array{0:string[],1:string[],2:string} WPForms upload directory, its temporary directory and URL. */
	private function upload_roots(): array {
		$dir = function_exists( 'wpforms_upload_dir' ) ? wpforms_upload_dir() : array();
		$path = is_array( $dir ) && is_string( $dir['path'] ?? null ) && '' !== $dir['path'] ? rtrim( $dir['path'], '/\\' ) : Fields::upload_dir( 'wpforms' );
		$url  = is_array( $dir ) && is_string( $dir['url'] ?? null ) && '' !== $dir['url'] ? $dir['url'] : Fields::upload_url( 'wpforms' );
		return array( array( $path ), array( $path . '/tmp' ), $url );
	}

	private function fields( array $snapshot ): array {
		$fields = array();
		foreach ( $snapshot as $key => $row ) {
			if ( ! is_array( $row ) || Fields::technical( $row['type'] ?? '' ) || 'divider' === ( $row['type'] ?? '' ) ) {
				continue;
			}
			$id   = (string) ( $row['id'] ?? $key );
			$type = $row['type'] ?? 'text';
			$type = 'checkbox' === $type || ! empty( $row['multiple'] ) ? 'multiselect' : $type;
			$fields[ $id ] = Fields::make( $id, $row['label'] ?? $id, $type, $row['required'] ?? false, $row['choices'] ?? array() );
		}
		return $fields;
	}
}
