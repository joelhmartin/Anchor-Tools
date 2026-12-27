<?php
/**
 * Shared base case for the Translate suite.
 *
 * The module is not enabled in the bootstrap's module list, so the include files are loaded here.
 *
 * @package Anchor\Translate\Tests
 */

abstract class Anchor_Translate_TestCase extends WP_UnitTestCase {

	/** @var array $_SERVER as it was before the test. */
	private $server_backup;

	/** @var array Decoded request bodies sent to the stubbed Google endpoint. */
	private $google_calls = [];

	public function set_up() {
		parent::set_up();
		$this->server_backup = $_SERVER;
		$this->google_calls  = [];

		$dir = ANCHOR_TOOLS_PLUGIN_DIR . 'anchor-translate/includes/';
		foreach ( [ 'budget', 'google-provider', 'language', 'shortcode', 'response-translator', 'request' ] as $name ) {
			require_once $dir . 'class-' . $name . '.php';
		}
	}

	public function tear_down() {
		$_SERVER = $this->server_backup;
		parent::tear_down();
	}

	/**
	 * Answer Google Translation requests locally. Nothing else is intercepted.
	 * Also stores a dummy API key, without which the provider never sends a request.
	 *
	 * @param callable $fn Maps one source string to one translated string.
	 */
	protected function stub_google( callable $fn ): void {
		$settings                   = (array) get_option( Anchor_Schema_Admin::OPTION_KEY, [] );
		$settings['google_api_key'] = 'test-key';
		update_option( Anchor_Schema_Admin::OPTION_KEY, $settings, false );

		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $fn ) {
				if ( 'translation.googleapis.com' !== wp_parse_url( $url, PHP_URL_HOST ) ) {
					return $pre;
				}
				$body                 = json_decode( $args['body'], true );
				$this->google_calls[] = $body;

				$rows = [];
				foreach ( $body['q'] as $text ) {
					$rows[] = [ 'translatedText' => $fn( $text ) ];
				}

				return [
					'headers'  => [],
					'body'     => wp_json_encode( [ 'data' => [ 'translations' => $rows ] ] ),
					'response' => [ 'code' => 200, 'message' => 'OK' ],
					'cookies'  => [],
					'filename' => null,
				];
			},
			10,
			3
		);
	}

	/** @return array Decoded request bodies, in the order they were sent. */
	protected function google_calls(): array {
		return $this->google_calls;
	}
}
