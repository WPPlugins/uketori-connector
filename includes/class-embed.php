<?php
namespace Uketori\Connector;

defined( 'ABSPATH' ) || exit;

final class Embed {
	private const SCRIPT = 'uketori-embed';
	private const EDITOR = 'uketori-form-editor';

	public static function register(): void {
		add_action( 'init', function () {
			wp_register_script( self::SCRIPT, Api_Client::origin() . '/uketori-embed.js', array(), VERSION, array(
				'in_footer' => true, 'strategy' => 'async',
			) );
			wp_register_script(
				self::EDITOR,
				plugins_url( 'blocks/uketori-form/editor.js', PLUGIN_FILE ),
				array( 'wp-blocks', 'wp-block-editor', 'wp-element', 'wp-components', 'wp-i18n' ),
				VERSION,
				true
			);
			wp_add_inline_script( self::EDITOR, 'window.uketoriConnectorForms = ' .
				wp_json_encode( Sync_Manager::config()['embed_forms'] ?? array(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
			wp_set_script_translations( self::EDITOR, 'uketori-connector' );
			register_block_type( dirname( PLUGIN_FILE ) . '/blocks/uketori-form', array(
				'render_callback' => array( self::class, 'render' ),
			) );
			add_shortcode( 'uketori_form', array( self::class, 'render' ) );
		} );
	}

	public static function render( $attrs ): string {
		$id = is_array( $attrs ) ? ( $attrs['id'] ?? '' ) : '';
		if ( ! Api_Client::uuid( $id ) ) {
			return '';
		}
		wp_enqueue_script( self::SCRIPT );
		return '<div data-uketori-form="' . esc_attr( strtolower( $id ) ) . '"></div>';
	}
}
