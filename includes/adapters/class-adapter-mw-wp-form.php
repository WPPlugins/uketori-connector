<?php
namespace Uketori\Connector;

defined( 'ABSPATH' ) || exit;

final class Adapter_MW_WP_Form implements Adapter {
	private const SHORTCODES = array(
		'mwform_text' => 'text', 'mwform_email' => 'email', 'mwform_tel' => 'tel', 'mwform_tel2' => 'tel',
		'mwform_textarea' => 'textarea', 'mwform_number' => 'number', 'mwform_datepicker' => 'date',
		'mwform_zip' => 'postal_code', 'mwform_zip2' => 'postal_code', 'mwform_url' => 'text',
		'mwform_select' => 'select', 'mwform_radio' => 'radio', 'mwform_checkbox' => 'multiselect',
		'mwform_file' => 'file', 'mwform_image' => 'file', 'mwform_hidden' => 'text',
	);

	public function provider(): string {
		return 'mw_wp_form';
	}

	public function discover(): array {
		$forms = array();
		foreach ( $this->posts() as $post ) {
			$id = (string) $post->ID;
			$forms[ $id ] = Fields::inventory( $this->provider(), $id, $post->post_title, $this->fields( $post ) );
		}
		return $forms;
	}

	public function register( callable $capture ): void {
		add_action( 'init', function () use ( $capture ) {
			// Listen only for forms linked in Uketori. An unconnected site does no work here.
			if ( empty( Sync_Manager::connection()['site_token'] ) ) {
				return;
			}
			$prefix = Sync_Manager::key( $this->provider(), '' );
			foreach ( array_keys( (array) ( Sync_Manager::config()['bindings'] ?? array() ) ) as $key ) {
				$id = 0 === strpos( (string) $key, $prefix ) ? substr( (string) $key, strlen( $prefix ) ) : '';
				if ( '' === $id || (string) absint( $id ) !== $id || ! absint( $id ) ) {
					continue;
				}
				// The provider runs this action before wp_mail, only from its complete branch.
				add_action( 'mwform_before_send_admin_mail_mw-wp-form-' . $id, function ( $mail, $data ) use ( $id, $capture ) {
					$post = get_post( (int) $id );
					if ( ! $post || 'mw-wp-form' !== $post->post_type || 'complete' !== $data->get_view_flg() ||
						in_array( $data->get_post_condition(), array( 'confirm', 'back', 'input' ), true ) ) {
						return;
					}
					$fields = $this->fields( $post );
					$values = array();
					$paths  = array();
					foreach ( $fields as $key => $field ) {
						if ( 'file' === $field['type'] ) {
							// Forward only the files MW WP Form attaches to its own admin mail,
							// never a posted value for the field.
							unset( $values[ $key ] );
							if ( is_object( $mail ) && isset( $mail->attachments[ $key ] ) ) {
								$paths[ $key ] = $mail->attachments[ $key ];
							}
							continue;
						}
						$value = $data->get_post_value_by_key( $key );
						$values[ $key ] = is_array( $value ) && array_key_exists( 'data', $value ) ? $value['data'] : $value;
					}
					$capture( $this->provider(), $id, Fields::values( $fields, $values ),
						Fields::upload_sources( $fields, $paths, array( Fields::upload_dir( 'mw-wp-form_uploads' ) ) ) );
				}, 20, 2 );
			}
		}, 20 );
	}

	private function posts(): array {
		return post_type_exists( 'mw-wp-form' ) ? get_posts( array(
			'post_type' => 'mw-wp-form', 'post_status' => array( 'publish', 'private', 'draft', 'pending', 'future' ),
			'numberposts' => -1,
		) ) : array();
	}

	private function fields( $post ): array {
		$fields = array();
		if ( ! preg_match_all( '~' . get_shortcode_regex( array_keys( self::SHORTCODES ) ) . '~s', $post->post_content, $tags, PREG_SET_ORDER ) ) {
			return $fields;
		}
		$settings = defined( '\\MWF_Config::NAME' ) ? get_post_meta( $post->ID, \MWF_Config::NAME, true ) : array();
		$rules    = (array) ( $settings['validation'] ?? array() );
		foreach ( $tags as $tag ) {
			if ( '[' === $tag[1] && ']' === $tag[6] ) {
				continue;
			}
			$attrs = shortcode_parse_atts( $tag[3] );
			$id    = is_array( $attrs ) ? (string) ( $attrs['name'] ?? '' ) : '';
			if ( '' === $id ) {
				continue;
			}
			$options = array();
			foreach ( explode( ',', (string) ( $attrs['children'] ?? '' ) ) as $choice ) {
				$parts = explode( ':', $choice, 2 );
				$options[] = array( 'value' => $parts[0], 'label' => $parts[1] ?? $parts[0] );
			}
			$required = ! empty( $rules[ $id ]['noempty'] ) || ! empty( $attrs['required'] );
			$fields[ $id ] = Fields::make( $id, $attrs['label'] ?? $id, self::SHORTCODES[ $tag[2] ], $required, $options );
		}
		return $fields;
	}
}
