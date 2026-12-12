<?php
namespace Uketori\Connector;

defined( 'ABSPATH' ) || exit;

final class Adapter_Elementor implements Adapter {
	public function provider(): string {
		return 'elementor';
	}

	public function discover(): array {
		if ( ! defined( 'ELEMENTOR_PRO_VERSION' ) ) {
			return array();
		}
		$forms = array();
		$page  = 1;
		$types = array_values( array_diff( get_post_types(), array( 'revision', 'attachment' ) ) );
		do {
			$posts = get_posts( array(
				'post_type' => $types, 'post_status' => array( 'publish', 'private', 'draft', 'pending', 'future' ),
				'numberposts' => 100, 'paged' => $page++, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Limit the paginated ID lookup to Elementor posts.
				'meta_key' => '_elementor_data',
			) );
			foreach ( $posts as $post_id ) {
				$data = get_post_meta( $post_id, '_elementor_data', true );
				$data = is_string( $data ) ? json_decode( $data, true ) : $data;
				$this->walk( (array) $data, (string) $post_id, $forms );
			}
		} while ( 100 === count( $posts ) );
		return $forms;
	}

	public function register( callable $capture ): void {
		add_action( 'elementor_pro/forms/new_record', function ( $record, $handler ) use ( $capture ) {
			// Elementor resolved the document and widget from its own form
			// settings before creating the record. Use only those settings.
			$widget = $record->get_form_settings( 'id' ) ?: $record->get_form_settings( 'form_id' );
			$widget = is_scalar( $widget ) ? sanitize_key( (string) $widget ) : '';
			$forms  = array();
			$id     = '';
			foreach ( array( 'edit_post_id', 'form_post_id' ) as $setting ) {
				$post_id = absint( $record->get_form_settings( $setting ) );
				if ( ! $post_id || '' === $widget ) {
					continue;
				}
				$forms = $this->forms_in( $post_id );
				if ( isset( $forms[ $post_id . ':' . $widget ] ) ) {
					$id = $post_id . ':' . $widget;
					break;
				}
			}
			if ( '' === $id ) {
				return;
			}
			$fields = array_column( $forms[ $id ]['fields_snapshot'], null, 'id' );
			$values = array();
			foreach ( (array) $record->get( 'fields' ) as $key => $field ) {
				if ( ! is_array( $field ) || Fields::technical( $field['type'] ?? '' ) ) {
					continue;
				}
				$field_id = (string) ( $field['id'] ?? $key );
				if ( ! isset( $fields[ $field_id ] ) ) {
					$fields[ $field_id ] = Fields::make( $field_id, $field['title'] ?? $field_id, $field['type'] ?? 'text' );
				}
				// Upload values come only from Elementor's file list below.
				if ( 'file' !== $fields[ $field_id ]['type'] ) {
					$values[ $field_id ] = is_array( $field['raw_value'] ?? null ) ? $field['raw_value'] : ( $field['value'] ?? null );
				}
			}
			// Elementor's upload record pairs each stored file path with its URL.
			$roots   = array( Fields::upload_dir( 'elementor/forms' ) );
			$uploads = $record->get( 'files' );
			$paths   = array();
			foreach ( is_array( $uploads ) ? $uploads : array() as $key => $upload ) {
				$key = (string) $key;
				if ( ! is_array( $upload ) || 'file' !== ( $fields[ $key ]['type'] ?? '' ) ) {
					continue;
				}
				$urls = (array) ( $upload['url'] ?? array() );
				foreach ( (array) ( $upload['path'] ?? array() ) as $index => $path ) {
					if ( null === Fields::local_file( $path, $roots ) ) {
						continue;
					}
					$paths[ $key ][] = $path;
					if ( is_string( $urls[ $index ] ?? null ) ) {
						$values[ $key ][] = $urls[ $index ];
					}
				}
			}
			$capture( $this->provider(), $id, Fields::values( $fields, $values ), Fields::upload_sources( $fields, $paths, $roots ) );
		}, 20, 2 );
	}

	private function forms_in( int $post_id ): array {
		$data  = get_post_meta( $post_id, '_elementor_data', true );
		$data  = is_string( $data ) ? json_decode( $data, true ) : $data;
		$forms = array();
		$this->walk( (array) $data, (string) $post_id, $forms );
		return $forms;
	}

	private function walk( array $nodes, string $post_id, array &$forms ): void {
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			if ( 'form' === ( $node['widgetType'] ?? '' ) && ! empty( $node['id'] ) ) {
				$id       = $post_id . ':' . sanitize_key( (string) $node['id'] );
				$settings = $node['settings'] ?? array();
				$fields   = array();
				foreach ( (array) ( $settings['form_fields'] ?? array() ) as $field ) {
					$type = $field['field_type'] ?? 'text';
					$key  = (string) ( $field['custom_id'] ?? $field['_id'] ?? '' );
					if ( '' !== $key && ! Fields::technical( $type ) ) {
						$type = ( 'checkbox' === $type || 'yes' === ( $field['allow_multiple'] ?? '' ) ) ? 'multiselect' : $type;
						$fields[] = Fields::make( $key, $field['field_label'] ?? $key, $type, $field['required'] ?? false, $field['field_options'] ?? array() );
					}
				}
				$forms[ $id ] = Fields::inventory( $this->provider(), $id, (string) ( $settings['form_name'] ?? get_the_title( (int) $post_id ) ), $fields );
			}
			$this->walk( (array) ( $node['elements'] ?? array() ), $post_id, $forms );
		}
	}
}
