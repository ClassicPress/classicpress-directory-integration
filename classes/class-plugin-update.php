<?php

namespace ClassicPress\Directory;

class PluginUpdate {

	use Helpers;

	private $cp_plugins = false;

	public function __construct() {

		// Hook to check for updates
		$update_plugins_hook = 'update_plugins_' . wp_parse_url( \CLASSICPRESS_DIRECTORY_INTEGRATION_URL, PHP_URL_HOST );
		add_filter( $update_plugins_hook, array( $this, 'update_uri_filter' ), 10, 4 );

		// Deal with row meta
		add_filter( 'after_plugin_row', array( $this, 'after_plugin_row' ), 100, 3 );
		add_filter( 'plugins_api_result', array( $this, 'plugin_information' ), 100, 3 );

		// Hooks to refresh directory data
		add_action( 'activated_plugin', array( $this, 'refresh_cp_directory_data' ) );
	}

	public function plugin_information( $result, $action, $args ) {

		if ( 'plugin_information' !== $action || ! is_string( $args->slug ?? null ) ) {
			return $result;
		}
		$plugin_file = $args->slug;
		$installed   = get_plugins();
		$slug        = $this->installed_directory_slug( $plugin_file, $installed[ $plugin_file ]['UpdateURI'] ?? '' );
		if ( '' === $slug ) {
			return $result;
		}

		$data = self::directory_item( 'plugins', $slug );
		if ( is_wp_error( $data ) ) {
			return $result;
		}

		$result = array(
			'active_installs'   => (int) $data['meta']['active_installations'],
			'author'            => $data['meta']['developer_name'],
			'banners'           => $this->get_plugin_images( 'banner', $plugin_file ),
			'description'       => 'false',
			'icons'             => $this->get_plugin_images( 'icon', $plugin_file ),
			'name'              => $data['title']['rendered'],
			'requires_php'      => $data['meta']['requires_php'],
			'screenshots'       => $this->get_plugin_images( 'screenshot', $plugin_file ),
			'sections'          => array(
				'description' => $data['content']['rendered'],
				//'faq'            => 'frequently asked questions',
				//'installation'   => 'installation',
				//'screenshots'    => 'screenshots',
				//'reviews'        => 'reviews',
				//'other_notes'    => 'other notes',
				//'changelog'      => 'changelog',
			),
			'short_description' => $data['excerpt']['rendered'],
			'slug'              => null,           // null so we don't point to WP.org
			'tags'              => explode( ',', $data['meta']['category_names'] ),
			'version'           => $data['meta']['current_version'],
			//'added' => true,                     // date
			//'author_block_count' => true,        // int
			//'author_block_rating' => true,       // int
			//'author_profile' => true,            // url
			//'compatibility' => false,            // empty array?
			//'contributors' => true,              // array( array( [profile], [avatar], [display_name] )
			//'donate_link' => true,               // url
			//'download_link' => true,             // url
			//'downloaded' => false,               // int
			//'homepage' => true,                  // url
			//'last_updated' => true,              // datetime
			//'num_ratings' => 14,                 // int how many ratings
			//'rating' => 50,                      // int rating x 100
			//'ratings' =>[                        // unuseful?
			//  5 => 10,
			//  4 => 4,
			//  3 => 0,
			//  2 => 0,
			//  1 => 0,
			//],                   // array( [5..0] )
			//'requires' => true,                  // version string
			//'support_threads_resolved' => true,  // int
			//'support_threads' => true,           // int
			//'tested' => true,                    // version string
			//'versions' => true,                  // array( [version] url )
		);

		return (object) $result;
	}

	private function get_plugin_images( $type, $plugin_file ) { // phpcs:ignore Generic.Metrics.CyclomaticComplexity.TooHigh
		$images = array();
		$plugin = dirname( $plugin_file );

		if ( ! in_array( $type, array( 'icon', 'banner', 'screenshot' ), true ) ) {
			return $images;
		}

		/**
		 * Filters the folder where we search for icons and banners.
		 *
		 * The filtered path is relative to the plugin's directory
		 *
		 * Example:
		 *  add_filter(
		 *      'cpdi_images_folder_' . basename( __DIR__ ),
		 *      function ( $source ) {
		 *          return '/assets/images';
		 *      }
		 *  );
		 *
		 *
		 * @param string   $source  Original folder path.
		 */
		$folder     = apply_filters( "cpdi_images_folder_{$plugin}", '/images' );
		$image_path = untrailingslashit( WP_PLUGIN_DIR ) . '/' . $plugin . $folder;
		$image_url  = untrailingslashit( WP_PLUGIN_URL ) . '/' . $plugin . $folder;

		$image_qualities = array(
			'icon'   => array( 'default', '1x', '2x' ),
			'banner' => array( 'default', 'low', 'high' ),
		);

		$image_dimensions = array(
			'icon'   => array(
				'default' => '128',
				'1x'      => '128',
				'2x'      => '256',
			),
			'banner' => array(
				'default' => '772x250',
				'low'     => '772x250',
				'high'    => '1544x500',
			),
		);

		if ( $type === 'icon' || $type === 'banner' ) {
			if ( file_exists( $image_path . '/' . $type . '.svg' ) ) {
				foreach ( $image_qualities[ $type ] as $key ) {
					$images[ $key ] = $image_url . '/' . $type . '.svg';
				}
			} else {
				foreach ( array( 'jpg', 'png' ) as $ext ) {
					$all_keys   = $image_qualities[ $type ];
					$last_key   = array_pop( $all_keys );
					$middle_key = array_pop( $all_keys );
					if ( file_exists( $image_path . '/' . $type . '-' . $image_dimensions[ $type ][ $middle_key ] . '.' . $ext ) ) {
						foreach ( $image_qualities[ $type ] as $key ) {
							$images[ $key ] = $image_url . '/' . $type . '-' . $image_dimensions[ $type ][ $middle_key ] . '.' . $ext;
						}
					}
					if ( file_exists( $image_path . '/' . $type . '-' . $image_dimensions[ $type ][ $last_key ] . '.' . $ext ) ) { // phpcs:ignore SlevomatCodingStandard.ControlStructures.EarlyExit.EarlyExitNotUsed
						$images[ $last_key ] = $image_url . '/' . $type . '-' . $image_dimensions[ $type ][ $last_key ] . '.' . $ext;
					}
				}
			}

			return $images;
		}

		if ( $type === 'screenshot' ) {

			if ( file_exists( $image_path ) ) {

				$dir_contents = scandir( $image_path );

				foreach ( $dir_contents as $name ) {
					if ( strpos( strtolower( $name ), 'screenshot' ) === 0 ) { // phpcs:ignore SlevomatCodingStandard.ControlStructures.EarlyExit.EarlyExitNotUsed
						$start                        = strpos( $name, '-' ) + 1;
						$for                          = strpos( $name, '.' ) - $start;
						$screenshot_number            = substr( $name, $start, $for );
						$images[ $screenshot_number ] = $image_url . '/' . $name;
					}
				}

				ksort( $images );

			}
		}

		return $images;
	}

	public function after_plugin_row( $plugin_file, $plugin_data, $status ) {

		$slug = $this->installed_directory_slug( $plugin_file, $plugin_data['UpdateURI'] ?? '' );
		if ( '' === $slug ) {
			return;
		}

		$dir_data = $this->get_directory_data();

		if ( ! array_key_exists( $slug, $dir_data ) ) {
			return;
		}

		$data   = $dir_data[ $slug ];
		$plugin = $this->get_cp_plugins()[ $slug ];

		if ( version_compare( $plugin['Version'], $data['Version'] ) >= 0 ) {
			// No updates available
			return false;
		}

		$message = '';
		if ( version_compare( classicpress_version(), $data['RequiresCP'] ) === -1 ) {
			// Higher CP version required
			// Translators: %1$s is the plugin latest version. %2$s is the ClassicPress version required by the plugin.
			$message .= sprintf( esc_html__( 'This plugin has not updated to version %1$s because it needs ClassicPress %2$s.', 'classicpress-directory-integration' ), esc_html( $data['Version'] ), esc_html( $data['RequiresCP'] ) );
		}
		if ( version_compare( phpversion(), $data['RequiresPHP'] ) === -1 ) {
			if ( $message !== '' ) {
				$message .= ' ';
			}
			// Translators: %1$s is the plugin latest version. %2$s is the PHP version required by the plugin.
			$message .= sprintf( esc_html__( 'This plugin has not updated to version %1$s because it needs PHP %2$s.', 'classicpress-directory-integration' ), esc_html( $data['Version'] ), esc_html( $data['RequiresPHP'] ) );
		}

		if ( $message === '' ) {
			return;
		}

		echo '<tr class="plugin-update-tr active" id="' . esc_html( $plugin_file ) . '-update" data-slug="' . esc_html( $plugin_file ) . '" data-plugin="' . esc_html( $plugin_file ) . '"><td colspan="3" class="plugin-update colspanchange"><div class="update-message notice inline notice-alt notice-error"><p aria-label="Can not install a newer version.">';
		echo esc_html( $message ) . '</p></div></td></tr>';
	}

	// Force a refresh of local ClassicPress directory data
	public function refresh_cp_directory_data() {
		$this->get_directory_data( true );
	}

	private function get_cp_plugins() {
		if ( false === $this->cp_plugins ) {
			$this->cp_plugins = array_filter( self::directory_plugin_inventory() );
		}
		return $this->cp_plugins;
	}

	private function installed_directory_slug( $plugin_file, $uri ) {
		$slug    = self::directory_plugin_slug( $uri );
		$plugins = $this->get_cp_plugins();
		return ( $plugins[ $slug ]['WPSlug'] ?? null ) === $plugin_file ? $slug : '';
	}

	// Get data from the directory for all installed ClassicPress plugin
	private function get_directory_data( $force = false ) {
		return $this->directory_updates( 'plugins', $this->get_cp_plugins(), $force );
	}

	// Filter to trigger updates using Update URI header
	public function update_uri_filter( $update, $plugin_data, $plugin_file, $locales ) {

		// https://developer.wordpress.org/reference/hooks/update_plugins_hostname/

		$slug = $this->installed_directory_slug( $plugin_file, $plugin_data['UpdateURI'] ?? '' );
		if ( '' === $slug ) {
			return $update;
		}

		// Check if we have that plugin in directory ones
		$dir_data = $this->get_directory_data();
		if ( ! array_key_exists( $slug, $dir_data ) ) {
			return $update;
		}

		$plugin = $this->get_cp_plugins()[ $slug ];
		$data   = $dir_data[ $slug ];

		if ( version_compare( $plugin['Version'], $data['Version'] ) >= 0 ) {
			// No updates available
			return $update;
		}
		if ( version_compare( classicpress_version(), $data['RequiresCP'] ) === -1 ) {
			// Higher CP version required
			return $update;
		}
		if ( version_compare( phpversion(), $data['RequiresPHP'] ) === -1 ) {
			// Higher PHP version required
			return $update;
		}

		$update = array(
			'slug'         => $plugin_file,
			'version'      => $data['Version'],
			'package'      => $data['Download'],
			'requires_php' => $data['RequiresPHP'],
			'requires_cp'  => $data['RequiresCP'],
			'banners'      => $this->get_plugin_images( 'banner', $plugin_file ),
			'icons'        => $this->get_plugin_images( 'icon', $plugin_file ),

		);

		return $update;
	}
}
