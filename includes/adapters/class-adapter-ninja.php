<?php
namespace Uketori\Connector;

defined( 'ABSPATH' ) || exit;

final class Adapter_Ninja implements Adapter {
	/** @var array<string,array<string,array<string,string>>> Temporary uploads named in this request, by form, field and file key. */
	private $uploads = array();

	public function provider(): string {
		return 'ninja';
	}

	public function discover(): array {
		$forms = array();
		if ( ! function_exists( 'Ninja_Forms' ) ) {
			return $forms;
		}
		foreach ( Ninja_Forms()->form()->get_forms() as $form ) {
			$id = (string) $form->get_id();
			$forms[ $id ] = Fields::inventory( $this->provider(), $id, (string) $form->get_setting( 'title' ), $this->definition( $id ) );
		}
		return $forms;
	}

	public function register( callable $capture ): void {
		add_filter( 'ninja_forms_submit_data', array( $this, 'observe' ), 1 );
		add_action( 'ninja_forms_after_submission', function ( $data ) use ( $capture ) {
			$uploads       = $this->uploads;
			$this->uploads = array();
			if ( ! is_array( $data ) || ! empty( $data['errors'] ) || ! empty( $data['halt'] ) || ! empty( $data['is_spam'] ) ||
				! empty( $data['settings']['is_preview'] ) || ! empty( $data['settings']['preview'] ) ) {
				return;
			}
			$id = (string) ( $data['form_id'] ?? $data['id'] ?? $data['settings']['id'] ?? '' );
			if ( '' === $id ) {
				return;
			}
			$rows = (array) ( $data['fields'] ?? array() );
			// Field types come from the saved form, never from the submitted rows.
			$fields = function_exists( 'Ninja_Forms' ) ? $this->definition( $id ) : $this->fields( $rows, false );
			$verified = $uploads[ $id ] ?? array();
			$values   = array();
			$paths    = array();
			foreach ( $rows as $key => $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$field_id = (string) ( $row['id'] ?? $key );
				if ( ! isset( $fields[ $field_id ] ) ) {
					continue;
				}
				if ( 'file' !== $fields[ $field_id ]['type'] ) {
					if ( array_key_exists( 'value', $row ) ) {
						$values[ $field_id ] = $row['value'];
					}
					continue;
				}
				unset( $values[ $field_id ] );
				foreach ( $this->stored_files( $row, $verified[ $field_id ] ?? array() ) as $file ) {
					$paths[ $field_id ][] = $file['path'];
					if ( null !== $file['url'] ) {
						$values[ $field_id ][] = $file['url'];
					}
				}
			}
			list( $root, $temporary ) = $this->upload_roots();
			$capture( $this->provider(), $id, Fields::values( $fields, $values ), Fields::upload_sources( $fields, $paths, array( $root ), array( $temporary ) ) );
		}, 20, 1 );
	}

	/**
	 * Record the files that the upload add-on placed in its temporary directory
	 * for this submission. Observe only: the submission is returned unchanged.
	 *
	 * @param mixed $form_data Submitted form data.
	 * @return mixed
	 */
	public function observe( $form_data ) {
		$this->uploads = array();
		if ( ! is_array( $form_data ) || ! is_array( $form_data['fields'] ?? null ) || ! is_scalar( $form_data['id'] ?? null ) ) {
			return $form_data;
		}
		$form_id   = (string) $form_data['id'];
		$temporary = $this->upload_roots()[1];
		foreach ( $form_data['fields'] as $key => $field ) {
			if ( ! is_array( $field ) || ! is_array( $field['files'] ?? null ) ) {
				continue;
			}
			$field_id = (string) ( $field['id'] ?? $key );
			foreach ( $field['files'] as $index => $file ) {
				$name = is_array( $file ) ? ( $file['tmp_name'] ?? null ) : null;
				if ( null !== Fields::temporary_file( $name, $temporary ) ) {
					$this->uploads[ $form_id ][ $field_id ][ (string) $index ] = $name;
				}
			}
		}
		return $form_data;
	}

	/**
	 * Files the upload add-on stored for uploads verified in this request.
	 *
	 * @param array<string,string> $verified Temporary names keyed by file key.
	 */
	private function stored_files( array $row, array $verified ): array {
		list( $root, $temporary ) = $this->upload_roots();
		$files = array();
		foreach ( (array) ( $row['files'] ?? array() ) as $index => $file ) {
			$index = (string) $index;
			if ( ! isset( $verified[ $index ] ) || ! is_array( $file ) ||
				( isset( $file['tmp_name'] ) && $file['tmp_name'] !== $verified[ $index ] ) ) {
				continue;
			}
			$stored = is_array( $file['data'] ?? null ) ? $file['data'] + $file : $file;
			$real   = Fields::local_file( $stored['file_path'] ?? null, array( $root ), array( $temporary ) );
			if ( null === $real ) {
				continue;
			}
			$url     = $stored['file_url'] ?? null;
			$files[] = array( 'path' => $real, 'url' => is_string( $url ) && preg_match( '~^https?://~i', $url ) ? $url : null );
		}
		return $files;
	}

	/** @return array{0:string,1:string} Upload add-on directory and its temporary directory. */
	private function upload_roots(): array {
		$root = defined( 'NF_FU_UPLOAD_DIR' ) ? rtrim( (string) NF_FU_UPLOAD_DIR, '/\\' ) : Fields::upload_dir( 'ninja-forms' );
		return array( $root, $root . '/tmp' );
	}

	private function definition( string $id ): array {
		$rows = array();
		foreach ( Ninja_Forms()->form( $id )->get_fields() as $field ) {
			$settings       = (array) $field->get_settings();
			$settings['id'] = $field->get_id();
			$rows[]         = $settings;
		}
		return $this->fields( $rows );
	}

	private function fields( array $rows, bool $files = true ): array {
		$fields = array();
		foreach ( $rows as $key => $row ) {
			if ( ! is_array( $row ) || Fields::technical( $row['type'] ?? '' ) || 'hr' === ( $row['type'] ?? '' ) ||
				( ! $files && 'file' === Fields::type( $row['type'] ?? '' ) ) ) {
				continue;
			}
			$id = (string) ( $row['id'] ?? $key );
			$fields[ $id ] = Fields::make( $id, $row['label'] ?? $row['key'] ?? $id, $row['type'] ?? 'text', $row['required'] ?? false, $row['options'] ?? array() );
		}
		return $fields;
	}
}
