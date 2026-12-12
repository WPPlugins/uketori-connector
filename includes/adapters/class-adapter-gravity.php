<?php
namespace Uketori\Connector;

defined( 'ABSPATH' ) || exit;

final class Adapter_Gravity implements Adapter {
	/** @var array<string,array<string,int>> Uploads received in this request, by form and field ID. */
	private $uploads = array();

	public function provider(): string {
		return 'gravity';
	}

	public function discover(): array {
		$forms = array();
		if ( ! class_exists( '\\GFAPI' ) ) {
			return $forms;
		}
		foreach ( \GFAPI::get_forms() as $form ) {
			$id = (string) $form['id'];
			$forms[ $id ] = Fields::inventory( $this->provider(), $id, $form['title'], $this->fields( $form ) );
		}
		return $forms;
	}

	public function register( callable $capture ): void {
		add_action( 'gform_pre_process', array( $this, 'observe' ), 1, 1 );
		add_action( 'gform_after_submission', function ( $entry, $form ) use ( $capture ) {
			$form_id = (string) absint( $form['id'] ?? 0 );
			$uploads = $this->uploads[ $form_id ] ?? array();
			unset( $this->uploads[ $form_id ] );
			if ( 'active' !== rgar( $entry, 'status' ) ) {
				return;
			}
			$fields = $this->fields( $form );
			$values = array();
			$paths  = array();
			foreach ( (array) $form['fields'] as $field ) {
				$id = (string) $field->id;
				if ( ! isset( $fields[ $id ] ) ) {
					continue;
				}
				$value = rgar( $entry, $id );
				if ( 'file' === $fields[ $id ]['type'] ) {
					unset( $values[ $id ] );
					foreach ( $this->stored_files( $value, $form, $uploads[ $id ] ?? 0 ) as $file ) {
						$paths[ $id ][]  = $file['path'];
						$values[ $id ][] = $file['url'];
					}
					continue;
				}
				if ( is_array( $field->inputs ?? null ) ) {
					$parts = array();
					foreach ( $field->inputs as $input ) {
						$part = rgar( $entry, (string) $input['id'] );
						if ( null !== $part && '' !== $part ) {
							$parts[ $input['label'] ] = $part;
						}
					}
					if ( $parts ) {
						$value = 'name' === $field->type ? implode( ' ', $parts ) :
							( 'multiselect' === $fields[ $id ]['type'] ? array_values( $parts ) : $parts );
					}
				}
				if ( is_string( $value ) && 'multiselect' === $fields[ $id ]['type'] && '[' === substr( $value, 0, 1 ) ) {
					$value = json_decode( $value, true ) ?? $value;
				}
				$values[ $id ] = $value;
			}
			list( $root, $temporary ) = $this->upload_roots( $form );
			$capture( $this->provider(), (string) $form['id'], Fields::values( $fields, $values ), Fields::upload_sources( $fields, $paths, array( $root ), array( $temporary ) ) );
		}, 20, 2 );
	}

	/**
	 * Record the upload fields that received a file in this request. A single
	 * file field arrives as a PHP upload. Multi-file fields, and single files
	 * kept from earlier pages, name files in Gravity Forms' temporary directory.
	 *
	 * @param mixed $form Form being processed.
	 */
	public function observe( $form ): void {
		$form_id = is_array( $form ) ? absint( $form['id'] ?? 0 ) : 0;
		if ( ! $form_id ) {
			return;
		}
		$temporary = $this->upload_roots( $form )[1];
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Gravity Forms validates the submission before processing it. Each value is checked below as a PHP upload or a plain file name in Gravity Forms' temporary directory and is never stored or output.
		$queued = isset( $_POST['gform_uploaded_files'] ) && is_string( $_POST['gform_uploaded_files'] ) ? json_decode( wp_unslash( $_POST['gform_uploaded_files'] ), true ) : null;
		$seen   = array();
		foreach ( (array) ( $form['fields'] ?? array() ) as $field ) {
			if ( ! is_object( $field ) || ! $this->file_field( $field ) ) {
				continue;
			}
			$id    = (string) absint( $field->id ?? 0 );
			$input = 'input_' . $id;
			$count = 0;
			if ( isset( $_FILES[ $input ]['tmp_name'] ) ) {
				foreach ( (array) $_FILES[ $input ]['tmp_name'] as $tmp_name ) {
					if ( is_string( $tmp_name ) && '' !== $tmp_name && is_uploaded_file( $tmp_name ) ) {
						++$count;
					}
				}
			}
			$files = is_array( $queued ) ? ( $queued[ $input ] ?? array() ) : array();
			foreach ( is_array( $files ) ? $files : array( $files ) as $file ) {
				$name = is_array( $file ) ? ( $file['temp_filename'] ?? null ) : $file;
				if ( null !== Fields::temporary_file( $name, $temporary ) ) {
					++$count;
				}
			}
			if ( $count ) {
				$seen[ $id ] = $count;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$this->uploads[ (string) $form_id ] = $seen;
	}

	/**
	 * Files Gravity Forms stored for a field that received uploads in this
	 * request. The entry holds the URL of each stored file.
	 *
	 * @param mixed $value Entry value: one URL, a JSON list of URLs, or a post image record.
	 */
	private function stored_files( $value, array $form, int $limit ): array {
		if ( $limit < 1 ) {
			return array();
		}
		if ( is_string( $value ) && '[' === substr( $value, 0, 1 ) ) {
			$value = json_decode( $value, true );
		}
		list( $root, $temporary, $base_url ) = $this->upload_roots( $form );
		$files = array();
		foreach ( (array) $value as $url ) {
			if ( count( $files ) >= $limit ) {
				break;
			}
			// A post image stores "url|:|title|:|caption|:|description|:|alt".
			$url = is_string( $url ) ? explode( '|:|', $url )[0] : '';
			if ( ! preg_match( '~^https?://~i', $url ) ) {
				continue;
			}
			if ( class_exists( '\\GFFormsModel' ) && method_exists( '\\GFFormsModel', 'get_physical_file_path' ) ) {
				$path = \GFFormsModel::get_physical_file_path( $url );
			} else {
				$path = Fields::url_to_path( $url, $base_url, $root );
			}
			$real = Fields::local_file( $path, array( $root ), array( $temporary ) );
			if ( null !== $real ) {
				$files[] = array( 'path' => $real, 'url' => $url );
			}
		}
		return $files;
	}

	/** @return array{0:string,1:string,2:string} Form upload directory, its temporary directory and URL. */
	private function upload_roots( array $form ): array {
		$form_id = absint( $form['id'] ?? 0 );
		$root    = Fields::upload_dir( 'gravity_forms' );
		$url     = Fields::upload_url( 'gravity_forms' );
		if ( class_exists( '\\GFFormsModel' ) && method_exists( '\\GFFormsModel', 'get_upload_path' ) ) {
			$path = \GFFormsModel::get_upload_path( $form_id );
			$root = is_string( $path ) && '' !== $path ? rtrim( $path, '/\\' ) : $root;
			if ( method_exists( '\\GFFormsModel', 'get_upload_url' ) ) {
				$address = \GFFormsModel::get_upload_url( $form_id );
				$url     = is_string( $address ) && '' !== $address ? $address : $url;
			}
		}
		return array( $root, $root . '/tmp', $url );
	}

	private function file_field( $field ): bool {
		$type = method_exists( $field, 'get_input_type' ) ? $field->get_input_type() : ( $field->type ?? '' );
		return in_array( $type, array( 'fileupload', 'post_image' ), true );
	}

	private function fields( array $form ): array {
		$result = array();
		foreach ( (array) ( $form['fields'] ?? array() ) as $field ) {
			if ( ! is_object( $field ) || Fields::technical( $field->type ?? '' ) ) {
				continue;
			}
			$id   = (string) $field->id;
			$type = 'checkbox' === $field->type ? 'multiselect' : $field->type;
			// Only Gravity Forms' own upload fields can receive verified files.
			$type = $this->file_field( $field ) ? 'file' : $type;
			$result[ $id ] = Fields::make( $id, $field->label, $type, $field->isRequired, $field->choices );
		}
		return $result;
	}
}
