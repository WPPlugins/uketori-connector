<?php
namespace Uketori\Connector;

use Snow_Monkey\Plugin\Forms\App\Model\Directory;
use Snow_Monkey\Plugin\Forms\App\Model\Meta;

defined( 'ABSPATH' ) || exit;

final class Adapter_Snow_Monkey implements Adapter {
	public function provider(): string {
		return 'snow_monkey_forms';
	}

	public function discover(): array {
		$forms = array();
		if ( ! post_type_exists( 'snow-monkey-forms' ) ) {
			return $forms;
		}
		$posts = get_posts( array(
			'post_type' => 'snow-monkey-forms', 'post_status' => array( 'publish', 'private', 'draft', 'pending', 'future' ),
			'numberposts' => -1,
		) );
		foreach ( $posts as $post ) {
			$id = (string) $post->ID;
			$forms[ $id ] = Fields::inventory( $this->provider(), $id, $post->post_title, $this->fields( $post ) );
		}
		return $forms;
	}

	public function register( callable $capture ): void {
		// This filter runs inside AdministratorMailer::send, after CSRF, spam,
		// upload and input validation. It runs before wp_mail can throw and
		// switch the final response to systemerror. Generic systemerror hooks
		// also run for rejected requests and cannot be used for forwarding.
		add_filter( 'snow_monkey_forms/administrator_mailer/skip', function ( $skip, $responder, $settings ) use ( $capture ) {
			if ( ! class_exists( Meta::class ) || 'complete' !== Meta::get_method() ) {
				return $skip;
			}
			$id   = absint( $settings->get( 'form_id' ) );
			$post = get_post( $id );
			if ( ! $post || 'snow-monkey-forms' !== $post->post_type ) {
				return $skip;
			}
			$fields = $this->fields( $post );
			$values = (array) $responder->get_all();
			$paths  = array();
			$root   = $this->upload_root();
			foreach ( $fields as $key => $field ) {
				if ( 'file' !== $field['type'] ) {
					continue;
				}
				// A posted value is only a file name. Never forward it as a field value.
				$names = (array) ( $values[ $key ] ?? array() );
				unset( $values[ $key ] );
				if ( ! class_exists( Directory::class ) ) {
					continue;
				}
				foreach ( $names as $name ) {
					// Snow Monkey keeps each visitor's uploads in their own directory. Accept
					// only a plain file name so the path cannot leave that directory.
					if ( ! is_string( $name ) || '' === $name || '.' === $name[0] || wp_basename( $name ) !== $name ) {
						continue;
					}
					try {
						$path = Directory::generate_user_filepath( $key, $name );
					} catch ( \Throwable $error ) {
						continue;
					}
					$real = Fields::local_file( $path, array( $root ) );
					if ( null !== $real && wp_basename( dirname( $real ) ) === (string) $key ) {
						$paths[ $key ][] = $real;
					}
				}
			}
			$capture( $this->provider(), (string) $id, Fields::values( $fields, $values ), Fields::upload_sources( $fields, $paths, array( $root ) ) );
			return $skip; // Observe only. Let the provider decide whether to send mail.
		}, 20, 3 );
	}

	/** Snow Monkey Forms' upload directory. */
	private function upload_root(): string {
		if ( class_exists( Directory::class ) && is_callable( array( Directory::class, 'get' ) ) ) {
			try {
				$root = Directory::get();
				if ( is_string( $root ) && '' !== $root ) {
					return $root;
				}
			} catch ( \Throwable $error ) {
				return Fields::upload_dir( 'smf-uploads' );
			}
		}
		return Fields::upload_dir( 'smf-uploads' );
	}

	private function fields( $post ): array {
		$fields = array();
		$this->scan( parse_blocks( $post->post_content ), $fields );
		return $fields;
	}

	private function scan( array $blocks, array &$fields, string $parent_label = '' ): void {
		foreach ( $blocks as $block ) {
			$attrs = $block['attrs'] ?? array();
			$name  = $block['blockName'] ?? '';
			$label = $parent_label;
			if ( 'snow-monkey-forms/item' === $name ) {
				$label = (string) ( $attrs['label'] ?? '' );
				if ( '' === $label && preg_match( '~<[^>]*class=["\'][^"\']*smf-item__label[^"\']*["\'][^>]*>(.*?)</[^>]+>~is', $block['innerHTML'] ?? '', $match ) ) {
					$label = trim( wp_strip_all_tags( $match[1] ) );
				}
			}
			if ( preg_match( '~^snow-monkey-forms/control-(.+)$~D', $name, $match ) && ! empty( $attrs['name'] ) && ! Fields::technical( $match[1] ) ) {
				$id   = (string) $attrs['name'];
				$type = 'checkboxes' === $match[1] ? 'multiselect' : $match[1];
				$rules = $attrs['validations'] ?? $attrs['validation'] ?? array();
				$required = $attrs['required'] ?? ( is_array( $rules ) && ( ! empty( $rules['required'] ) || in_array( 'required', $rules, true ) ) );
				$fields[ $id ] = Fields::make( $id, $attrs['label'] ?? ( $label ?: $id ), $type, $required, $attrs['options'] ?? $attrs['choices'] ?? array() );
			}
			$this->scan( $block['innerBlocks'] ?? array(), $fields, $label );
		}
	}
}
