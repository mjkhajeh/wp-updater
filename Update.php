<?php
namespace MJ;

abstract class WPUpdater {
	public static string $TYPE; // theme | plugin
	public static string $NAME; // Name of the product
	public static string $VERSION; // Current version of the project
	public static string $LAST_UPDATE_OPTION; // Option name to store last updated version
	public static string $DIR; // DIR path for list of updates file
	public static string $UPDATE_DIR; // DIR path for list of updates file
	public static string $UPDATE_CLASS; // Prefixed class to execute the updates file
	public static string $UPDATE_NOTICE_OPTION; // Option name for show update notice of the product
	public static string $UPDATE_LOCK_OPTION;
	// Only for plugin
	public static string $PLUGIN_FILE = '';

	// If you want to override the hosts:
	public static array $HOSTS = [];

	public static string $CHANGELOG_URL_TEMPLATE = "";

	// Settings
	public static $request_args = [
		'timeout'				=> 15,
		'httpversion'			=> '1.1',
		'redirection'			=> 3,
		'sslverify'				=> true,
		'reject_unsafe_urls'	=> true,
		'limit_response_size'	=> 1048576,
		'headers'				=> [
			'Accept' => 'application/json',
		],
	];

	private static array $cached_update_response = [];

	public static function run() {
		add_action( static::get_update_cron_hook(), [static::class, 'run_scheduled_update'], 10, 2 );
		add_action( 'admin_enqueue_scripts', [static::class, 'enqueue'] );
		add_filter( 'pre_set_site_transient_update_themes', [static::class, 'theme_update_checker'], 998 );
		add_filter( 'pre_set_site_transient_update_plugins', [static::class, 'plugin_update_checker'], 998 );
		add_action( 'admin_notices', [static::class, 'update_notice'] );
		add_filter( 'plugins_api', [static::class, 'plugins_api'], 10, 3 );
		add_action( 'upgrader_process_complete', [static::class, 'after_update'], 999, 2 );
		add_action( 'switch_theme', [static::class, 'after_theme_switch'], 999, 2 );
		static::execute();
	}

	public static function texts() {
		return [
			'update_notice'		=> __( "A new version of the <strong>%s</strong> is available.", 'mj-updater' ),
			'installed_version'	=> esc_html__( "Your installed version", 'mj-updater' ),
			'new_version'		=> esc_html__( "Latest published version", 'mj-updater' ),
			'see_update'		=> esc_html__( "See updates", 'mj-updater' ),
			'download'			=> esc_html__( "Direct download new version", 'mj-updater' ),
		];
	}

	public static function execute() {
		$last_updated_version = get_option( static::$LAST_UPDATE_OPTION, '' );
		$fresh_install = $last_updated_version === '';
		if( !$fresh_install && !version_compare( static::$VERSION, $last_updated_version, '>' ) ) {
			return;
		}

		$stored_fresh_install = get_option( static::get_cron_state_option(), null );
		if( $stored_fresh_install !== null ) {
			$fresh_install = (bool)$stored_fresh_install;
		}

		$lock_time = (int)get_option( static::$UPDATE_LOCK_OPTION, 0 );
		if( $lock_time > time() - 300 ) {
			return;
		}
		if( $lock_time > 0 ) {
			delete_option( static::$UPDATE_LOCK_OPTION );
		}
		if( !update_option( static::$UPDATE_LOCK_OPTION, time(), false ) ) {
			return;
		}

		try {
			static::run_updates( $last_updated_version, $fresh_install );
		} finally {
			delete_option( static::$UPDATE_LOCK_OPTION );
		}
	}

	public static function run_scheduled_update( $scheduled_version, $fresh_install ) {
		if( !is_scalar( $scheduled_version ) ) {
			return;
		}

		$last_updated_version = get_option( static::$LAST_UPDATE_OPTION, '' );
		$pending_updates = static::get_pending_updates( $last_updated_version );
		if( $pending_updates === false ) {
			return;
		}

		$fresh_install = (bool)get_option( static::get_cron_state_option(), $fresh_install );
		if( empty( $pending_updates ) ) {
			update_option( static::$LAST_UPDATE_OPTION, static::$VERSION, true );
			delete_option( static::get_cron_state_option() );
			return;
		}

		$next_version = key( $pending_updates );
		if( (string)$scheduled_version !== (string)$next_version ) {
			return;
		}

		try {
			$class = static::get_update_handler( $next_version, $pending_updates[$next_version] );
			$cron_delay = static::get_cron_delay( $class );
		} catch( \Throwable $throwable ) {
			error_log(
				sprintf(
					'Sheyda updater failed at version %s: %s',
					$next_version,
					$throwable->getMessage()
				)
			);
			return;
		}

		$lock_time = (int)get_option( static::$UPDATE_LOCK_OPTION, 0 );
		if( $lock_time > time() - 300 ) {
			static::schedule_update_event( $next_version, $fresh_install, $cron_delay );
			return;
		}
		if( $lock_time > 0 ) {
			delete_option( static::$UPDATE_LOCK_OPTION );
		}
		if( !update_option( static::$UPDATE_LOCK_OPTION, time(), false ) ) {
			static::schedule_update_event( $next_version, $fresh_install, $cron_delay );
			return;
		}

		$completed = false;
		$retry = false;
		try {
			$update_completed = static::run_update_file( $next_version, $pending_updates[$next_version], $fresh_install, $class );
			if( $update_completed === false ) {
				$retry = true;
			} else {
				update_option( static::$LAST_UPDATE_OPTION, $next_version, true );
				$completed = true;
			}
		} catch( \Throwable $throwable ) {
			error_log(
				sprintf(
					'Sheyda updater failed at version %s: %s',
					$next_version,
					$throwable->getMessage()
				)
			);
		} finally {
			delete_option( static::$UPDATE_LOCK_OPTION );
		}

		if( !$completed ) {
			if( $retry ) {
				static::schedule_update_event( $next_version, $fresh_install, $cron_delay );
			}
			return;
		}

		$pending_updates = static::get_pending_updates( $next_version );
		if( $pending_updates === false ) {
			return;
		}

		if( empty( $pending_updates ) ) {
			update_option( static::$LAST_UPDATE_OPTION, static::$VERSION, true );
			delete_option( static::get_cron_state_option() );
		} elseif( $fresh_install ) {
			update_option( static::get_cron_state_option(), true, false );
		} else {
			delete_option( static::get_cron_state_option() );
		}
	}

	private static function run_updates( $last_updated_version, $fresh_install ) {
		$pending_updates = static::get_pending_updates( $last_updated_version );
		if( $pending_updates === false ) {
			return;
		}

		foreach( $pending_updates as $version => $filename ) {
			try {
				$class = static::get_update_handler( $version, $filename );
				$run_at_install = property_exists( $class, 'run_at_install' ) && !empty( $class::$run_at_install );
				if( $fresh_install && !$run_at_install ) {
					update_option( static::$LAST_UPDATE_OPTION, $version, true );
					continue;
				}

				$run_in_cron = property_exists( $class, 'run_in_cron' ) && !empty( $class::$run_in_cron );
				if( $run_in_cron ) {
					update_option( static::get_cron_state_option(), $fresh_install, false );
					static::schedule_update_event( $version, $fresh_install, static::get_cron_delay( $class ) );
					return;
				}

				static::run_update_file( $version, $filename, $fresh_install, $class );
				update_option( static::$LAST_UPDATE_OPTION, $version, true );
			} catch( \Throwable $throwable ) {
				error_log(
					sprintf(
						'Sheyda updater failed at version %s: %s',
						$version,
						$throwable->getMessage()
					)
				);
				return;
			}
		}

		update_option( static::$LAST_UPDATE_OPTION, static::$VERSION, true );
		delete_option( static::get_cron_state_option() );
	}

	private static function run_update_file( $version, $filename, $fresh_install, $class ) {
		$run_at_install = property_exists( $class, 'run_at_install' ) && !empty( $class::$run_at_install );
		if( !$fresh_install || $run_at_install ) {
			return $class::update();
		}

		return true;
	}

	private static function get_cron_delay( $class ) {
		return property_exists( $class, 'cron_delay' ) ? $class::$cron_delay : 60;
	}

	private static function get_update_handler( $version, $filename ) {
		$version_filename = str_replace( '.', '_', $version );
		$class = static::$UPDATE_CLASS . $version_filename;

		require_once( $filename );
		if( !class_exists( $class, false ) || !is_callable( [$class, 'update'] ) ) {
			throw new \RuntimeException( sprintf( 'Invalid update handler: %s', $class ) );
		}

		return $class;
	}

	private static function get_pending_updates( $last_updated_version ) {
		if( $last_updated_version === '' ) {
			$last_updated_version = '1.0.0.0';
		}

		if( !is_dir( static::$UPDATE_DIR ) || !is_readable( static::$UPDATE_DIR ) ) {
			error_log( sprintf( 'Sheyda updater: update directory is not readable: %s', static::$UPDATE_DIR ) );
			return false;
		}

		$update_files = glob( static::$UPDATE_DIR . '/V*.php' );
		if( $update_files === false ) {
			error_log( 'Sheyda updater: failed to read update files.' );
			return false;
		}

		$versions = [];
		foreach( $update_files as $filename ) {
			$basename = basename( $filename );
			if( !preg_match( '/^V([0-9]+(?:_[0-9]+)*)\.php$/', $basename, $matches ) ) {
				continue;
			}

			$version = str_replace( '_', '.', $matches[1] );
			if(
				version_compare( $version, $last_updated_version, '>' )
				&& version_compare( $version, static::$VERSION, '<=' )
			) {
				$versions[$version] = $filename;
			}
		}

		uksort( $versions, 'version_compare' );
		return $versions;
	}

	private static function schedule_update_event( $version, $fresh_install, $delay ) {
		$hook = static::get_update_cron_hook();
		$args = [$version, (bool)$fresh_install];
		if( wp_next_scheduled( $hook, $args ) ) {
			return;
		}

		if( !wp_schedule_single_event( time() + $delay, $hook, $args ) && !wp_next_scheduled( $hook, $args ) ) {
			error_log( sprintf( 'Sheyda updater: failed to schedule update event for version %s.', $version ) );
		}
	}

	private static function get_update_cron_hook() {
		return 'mj_updater_run_update_' . md5( static::$LAST_UPDATE_OPTION );
	}

	private static function get_cron_state_option() {
		return static::$LAST_UPDATE_OPTION . '_cron_fresh_install';
	}

	public static function enqueue( $hook ) {
		if( $hook != 'update-core.php' ) return;
		?>
		<style>
			#TB_window.plugin-details-modal:has(iframe[src*="<?php echo static::$NAME ?>"]) {
				border-radius: 32px;
				overflow: hidden;
			}
		</style>
		<?php
	}

	private static function get_update_response() {
		$cache_key = static::$LAST_UPDATE_OPTION;
		if( array_key_exists( $cache_key, self::$cached_update_response ) ) {
			return self::$cached_update_response[$cache_key];
		}

		$request_args = static::$request_args;

		$no_update_response = [
			'need_update'	=> false,
			'file'			=> '',
			'version'		=> '',
			'rtl_url'		=> '',
			'icon'			=> '',
		];
		$received_no_update = false;
		
		foreach( static::$HOSTS as $host ) {
			$url = self::apply_variables( $host['url'] );
			if( empty( $host['method'] ) || strtoupper( $host['method'] ) == 'GET' ) {
				$request = wp_remote_get( $url, $request_args );
			} else {
				$request = wp_remote_post( $url, $request_args );
			}
			
			if ( is_wp_error( $request ) ) {
				continue;
			}
			
			$response_code = wp_remote_retrieve_response_code( $request );
			if ( $response_code !== 200 ) {
				continue;
			}
			
			$response = json_decode( wp_remote_retrieve_body( $request ), true );
			
			if(
				!is_array( $response )
				|| !array_key_exists( 'need_update', $response )
			) {
				continue;
			}

			$need_update = self::to_bool( $response['need_update'] );
			if( !$need_update ) {
				$received_no_update = true;
				continue;
			}

			$version = isset( $response['version'] ) && is_scalar( $response['version'] )
				? sanitize_text_field( (string)$response['version'] )
				: '';
			$file = static::validate_update_url( $response['file'] ?? '', true );

			if(
				!preg_match( '/^[0-9]+(?:\.[0-9]+)*(?:[-+][0-9A-Za-z.-]+)?$/', $version )
				|| !version_compare( $version, static::$VERSION, '>' )
				|| empty( $file )
			) {
				continue;
			}

			self::$cached_update_response[$cache_key] = [
				'need_update'	=> true,
				'file'			=> $file,
				'version'		=> $version,
				'rtl_url'		=> static::validate_update_url( $response['rtl_url'] ?? '' ),
				'icon'			=> static::validate_update_url( $response['icon'] ?? '' ),
			];
			return self::$cached_update_response[$cache_key];
		}

		if( $received_no_update ) {
			self::$cached_update_response[$cache_key] = $no_update_response;
			return self::$cached_update_response[$cache_key];
		}

		return null;
	}

	private static function validate_update_url( $url, $package = false ) {
		if( !is_scalar( $url ) ) return '';

		$url = esc_url_raw( (string)$url, ['http', 'https'] );
		if( empty( $url ) ) return '';

		$parts = wp_parse_url( $url );
		if( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) return '';

		if( strtolower( $parts['host'] ) === 'localhost' ) {
			return $url;
		}

		if( strtolower( $parts['scheme'] ) !== 'https' ) return '';

		if( $package && !wp_http_validate_url( $url ) ) return '';

		return $url;
	}

	private static function get_plugin_filepath() {
		return basename( untrailingslashit( static::$DIR ) ) . '/' . static::$PLUGIN_FILE;
	}

	private static function get_plugin_data() {
		$plugins = get_plugins();
		$plugin_filepath = static::get_plugin_filepath();

		return $plugins[$plugin_filepath] ?? [];
	}

	private static function get_changelog_url() {
		return self::apply_variables( static::$CHANGELOG_URL_TEMPLATE );
	}

	public static function theme_update_checker( $update_themes ) {
		if( static::$TYPE != 'theme' ) return $update_themes;

		$update_response = static::get_update_response();
		if( $update_response === null ) return $update_themes;

		if( !is_object( $update_themes ) ) {
			$update_themes = new \stdClass();
		}
		if( !isset( $update_themes->response ) || !is_array( $update_themes->response ) ) {
			$update_themes->response = [];
		}

		$theme = wp_get_theme( get_template() );
		$stylesheet = $theme->get_stylesheet();

		if( $update_response['need_update'] ) {
			$update_themes->response[$stylesheet] = [
				'id'				=> $update_response['file'],
				'theme'				=> $theme->get( 'Name' ),
				'new_version'		=> $update_response['version'],
				'url'				=> $update_response['rtl_url'],
				'package'			=> $update_response['file'],
				'theme_data'		=> $theme,
				'theme_stylesheet'	=> $stylesheet,
			];
			update_option( static::$UPDATE_NOTICE_OPTION, $update_response, false );
		} else {
			unset( $update_themes->response[$stylesheet] );
			delete_option( static::$UPDATE_NOTICE_OPTION );
		}

		return $update_themes;
	}

	public static function plugin_update_checker( $update_plugins ) {
		if( static::$TYPE != 'plugin' ) return $update_plugins;

		$update_response = static::get_update_response();
		if( $update_response === null ) return $update_plugins;

		if( !is_object( $update_plugins ) ) {
			$update_plugins = new \stdClass();
		}
		if( !isset( $update_plugins->response ) || !is_array( $update_plugins->response ) ) {
			$update_plugins->response = [];
		}

		$plugin_filepath = static::get_plugin_filepath();

		if( $update_response['need_update'] ) {
			$plugin_update_info = new \stdClass();
			$plugin_update_info->id = $update_response['file'];
			$plugin_update_info->slug = static::get_changelog_url();
			$plugin_update_info->plugin = $plugin_filepath;
			$plugin_update_info->new_version = $update_response['version'];
			$plugin_update_info->url = $update_response['rtl_url'];
			$plugin_update_info->package = $update_response['file'];
			$plugin_update_info->plugin_data = static::get_plugin_data();
			$plugin_update_info->plugin_file = $plugin_filepath;
			$plugin_update_info->icons = [
				'default' => $update_response['icon'],
			];

			$update_plugins->response[$plugin_filepath] = $plugin_update_info;
			update_option( static::$UPDATE_NOTICE_OPTION, $update_response, false );
		} else {
			unset( $update_plugins->response[$plugin_filepath] );
			delete_option( static::$UPDATE_NOTICE_OPTION );
		}

		return $update_plugins;
	}

	public static function update_notice() {
		if ( ( static::$TYPE == 'plugin' && !current_user_can( 'update_plugins' ) ) || ( static::$TYPE == 'theme' && !current_user_can( 'update_themes' ) ) ) {
			return;
		}

		$screen = get_current_screen();
		if( $screen && $screen->id == 'update-core' ) return;
		
		$update_response = get_option( static::$UPDATE_NOTICE_OPTION, [] );
		if( empty( $update_response['version'] ) || empty( $update_response['file'] ) ) return;

		if ( version_compare( static::$VERSION, $update_response['version'], '>=' ) ) {
			delete_option( static::$UPDATE_NOTICE_OPTION );
			return;
		}

		if( static::$TYPE == 'theme' ) {
			$theme = wp_get_theme( get_template() );
			$text_domain = $theme->get( 'TextDomain' ) ?: '';
			$name = __( $theme->get( 'Name' ) ?: static::$NAME, $text_domain );
		} else {
			$plugin = static::get_plugin_data();
			$text_domain = $plugin['TextDomain'] ?? '';
			$name = __( $plugin['Name'] ?? static::$NAME, $text_domain );
		}

		$texts = static::texts();

		$message = sprintf( $texts['update_notice'], esc_html( $name ) );
		$message .= '<br><strong>' . $texts['installed_version'] . ':</strong> ' . esc_html( static::$VERSION );
		$message .= '<br><strong>' . $texts['new_version'] . ':</strong> ' . esc_html( $update_response['version'] );

		wp_admin_notice( $message, [
			'type'			=> 'warning',
			'dismissible'	=> false,
			'id'			=> static::$UPDATE_NOTICE_OPTION,
		] );
	}

	public static function plugins_api( $result, $action, $args ) {
		if( $action !== 'plugin_information' || empty( $args->slug ) ) return $result;

		$changelog_url = static::get_changelog_url();
		if( esc_url_raw( $args->slug ) !== esc_url_raw( $changelog_url ) ) return $result;

		$request_args = static::$request_args;
		$request_args['headers']['Accept'] = 'text/html';

		$request = wp_remote_get( $changelog_url, $request_args );
		if( is_wp_error( $request ) || wp_remote_retrieve_response_code( $request ) !== 200 ) return $result;

		$html = wp_remote_retrieve_body( $request );
		if( $html === '' ) return $result;

		$plugin = static::get_plugin_data();
		$update_response = get_option( static::$UPDATE_NOTICE_OPTION, [] );
		$plugin_information = new \stdClass();
		$plugin_information->name = $plugin['Name'] ?? static::$NAME;
		$plugin_information->slug = $args->slug;
		$plugin_information->version = $update_response['version'] ?? static::$VERSION;
		$plugin_information->author = sanitize_text_field( $plugin['Author'] ?? '' );
		$plugin_information->homepage = esc_url_raw( $plugin['PluginURI'] ?? $changelog_url );
		$plugin_information->download_link = static::validate_update_url( $update_response['file'] ?? '', true );
		$plugin_information->sections = [
			'changelog' => $html,
		];

		return $plugin_information;
	}

	public static function after_update( $upgrader, $options ) {
		if ( ! isset( $options['type'], $options['action'] ) || $options['action'] !== 'update' ) return;

		$update_response = get_option( static::$UPDATE_NOTICE_OPTION, [] );
		if ( empty( $update_response['version'] ) ) return;

		if ( static::$TYPE === 'theme' && $options['type'] === 'theme' ) {
			$themes = (array) ( $options['themes'] ?? [] );
			if ( !empty( $options['theme'] ) ) {
				$themes[] = $options['theme'];
			}
			$parent_theme_slug = get_template();
			if ( ! in_array( $parent_theme_slug, $themes, true ) ) return;

			$parent_theme = wp_get_theme( $parent_theme_slug );
			$installed_version = $parent_theme->get( 'Version' );

			if ( version_compare( $installed_version, $update_response['version'], '>=' ) ) {
				delete_option( static::$UPDATE_NOTICE_OPTION );
			}

		} elseif ( static::$TYPE === 'plugin' && $options['type'] === 'plugin' ) {
			$plugins = (array) ( $options['plugins'] ?? [] );
			if ( !empty( $options['plugin'] ) ) {
				$plugins[] = $options['plugin'];
			}
			$plugin_filepath = static::get_plugin_filepath();
			if ( ! in_array( $plugin_filepath, $plugins, true ) ) return;

			$plugin_data = get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin_filepath, false, false );
			$installed_version = $plugin_data['Version'] ?? '';

			if ( ! empty( $installed_version ) && version_compare( $installed_version, $update_response['version'], '>=' ) ) {
				delete_option( static::$UPDATE_NOTICE_OPTION );
			}
		}
	}

	public static function after_theme_switch( $new_name, $new_theme ) {
		if ( static::$TYPE !== 'theme' ) return;

		$parent_theme = wp_get_theme( get_template() );
		$matches = strtolower( $new_theme->get_stylesheet() ) === strtolower( static::$NAME )
				|| strtolower( $new_theme->get_template() )  === strtolower( static::$NAME );

		if ( ! $matches ) return;

		$installed_version = $parent_theme->get( 'Version' );

		$update_response = get_option( static::$UPDATE_NOTICE_OPTION, [] );
		if ( empty( $update_response['version'] ) ) return;

		if ( version_compare( $installed_version, $update_response['version'], '>=' ) ) {
			delete_option( static::$UPDATE_NOTICE_OPTION );
		}
	}

	/**
	 * Convert value to boolean
	 *
	 * @param mixed $value
	 * @return boolean
	 */
	private static function to_bool( $value ) {
		if( is_wp_error( $value ) || is_null( $value ) ) return false;
		if( is_bool( $value ) ) return $value;
		if( !is_scalar( $value ) ) return false;

		$value = strtolower( trim( (string)$value ) );
		if( in_array( $value, ["false", 'no', 'off', '0'] ) ) return false;
		if( in_array( $value, ["true", 'yes', 'on', '1'] ) ) return true;

		return wp_validate_boolean( $value );
	}

	private static function apply_variables( $text ) {
		$variables = [
			'%TYPE%'	=> static::$TYPE,
			'%NAME%'	=> static::$NAME,
			'%VERSION%'	=> static::$VERSION,
		];
		return str_replace( array_keys( $variables ), array_values( $variables ), $text );
	}
}
