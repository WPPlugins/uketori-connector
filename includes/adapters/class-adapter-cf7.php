<?php
namespace Uketori\Connector;

defined( 'ABSPATH' ) || exit;

final class Adapter_CF7 implements Adapter {
	public function provider(): string {
		return 'cf7';
	}

	public function discover(): array {
		$forms = array();
		if ( ! class_exists( '\\WPCF7_ContactForm' ) ) {
			return $forms;
		}
		foreach ( \WPCF7_ContactForm::find( array( 'posts_per_page' => -1 ) ) as $form ) {
			if ( ! $this->final_step( $form ) ) {
				continue;
			}
			$id = (string) $form->id();
			$forms[ $id ] = Fields::inventory( $this->provider(), $id, $form->title(), $this->fields( $form ) );
		}
		return $forms;
	}

	public function register( callable $capture ): void {
		add_action( 'wpcf7_submit', function ( $form, $result ) use ( $capture ) {
			if ( ! is_array( $result ) || 'mail_sent' !== ( $result['status'] ?? '' ) ||
				! $this->final_step( $form ) || ! class_exists( '\\WPCF7_Submission' ) ) {
				return;
			}
			$submission = \WPCF7_Submission::get_instance();
			if ( ! $submission ) {
				return;
			}
			$fields = $this->fields( $form );
			$values = (array) $submission->get_posted_data();
			// Last-step multistep forms can carry earlier inputs that have no tag on this page.
			foreach ( $values as $key => $value ) {
				if ( ! isset( $fields[ $key ] ) && is_string( $key ) && '' !== $key && '_' !== $key[0] &&
					! preg_match( '/^(?:cf7msm|cf7mls|g-recaptcha|h-captcha|cf-turnstile|wpcf7)/i', $key ) ) {
					$fields[ $key ] = Fields::make( $key, $key );
				}
			}
			// An empty file field can still carry a posted value. Use only the
			// files that CF7 itself accepted and stored for this submission.
			foreach ( $fields as $id => $field ) {
				if ( 'file' === $field['type'] ) {
					unset( $values[ $id ] );
				}
			}
			$capture( $this->provider(), (string) $form->id(), Fields::values( $fields, $values ),
				Fields::upload_sources( $fields, (array) $submission->uploaded_files(), $this->upload_roots() ) );
		}, 20, 2 );
	}

	/** CF7 stores each accepted upload in its own directory until the mail is sent. */
	private function upload_roots(): array {
		$roots = array( Fields::upload_dir( 'wpcf7_uploads' ) );
		if ( defined( 'WPCF7_UPLOADS_TMP_DIR' ) ) {
			$roots[] = (string) WPCF7_UPLOADS_TMP_DIR;
		}
		return $roots;
	}

	private function final_step( $form ): bool {
		foreach ( $form->scan_form_tags() as $tag ) {
			if ( 'multistep' === $tag->basetype && ! in_array( 'last_step', (array) $tag->options, true ) ) {
				return false;
			}
		}
		return true;
	}

	private function fields( $form ): array {
		$fields = array();
		$markup = $form->prop( 'form' );
		foreach ( $form->scan_form_tags() as $tag ) {
			$id = (string) $tag->name;
			if ( '' === $id || Fields::technical( $tag->basetype ) || in_array( $tag->basetype, array( 'multistep', 'multiform', 'previous' ), true ) ) {
				continue;
			}
			$label = $id;
			if ( is_string( $markup ) && preg_match( '~<label\\b[^>]*>((?:(?!</?label\\b)[\\s\\S])*?)\\[[^\\]\\s]+\\s+' . preg_quote( $id, '~' ) . '(?=\\s|\\])[^\\]]*\\]~i', $markup, $match ) ) {
				$label = trim( wp_strip_all_tags( $match[1] ) ) ?: $id;
			}
			$type = $tag->basetype;
			if ( 'checkbox' === $type || ( 'select' === $type && $tag->has_option( 'multiple' ) ) ) {
				$type = 'multiselect';
			}
			$fields[ $id ] = Fields::make( $id, $label, $type, $tag->is_required(), $tag->values );
		}
		return $fields;
	}
}
