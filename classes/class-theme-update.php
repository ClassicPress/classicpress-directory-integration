<?php

namespace ClassicPress\Directory;

class ThemeUpdate {

	use Helpers;

	private $cp_themes = false;

	public function __construct() {

		// Hook to check for updates
		$update_plugins_hook = 'update_themes_' . wp_parse_url( \CLASSICPRESS_DIRECTORY_INTEGRATION_URL, PHP_URL_HOST );
		add_filter( $update_plugins_hook, array( $this, 'update_uri_filter' ), 10, 4 );
	}

	private static function matches_directory_theme( $uri, $stylesheet ) {
		return $uri === \CLASSICPRESS_DIRECTORY_INTEGRATION_URL . 'themes?byslug=' . $stylesheet;
	}

	// Get all installed ClassicPress themes
	private function get_cp_themes() {

		if ( $this->cp_themes !== false ) {
			return $this->cp_themes;
		}

		$all_themes = wp_get_themes();
		$cp_themes  = array();
		foreach ( $all_themes as $slug => $theme ) {
			if ( ! self::matches_directory_theme( $theme->get( 'UpdateURI' ), $slug ) ) {
				continue;
			}
			$cp_themes[ $slug ] = array(
				'WPSlug'      => $slug,
				'Version'     => $theme->get( 'Version' ),
				'RequiresPHP' => $theme->display( 'RequiresPHP' ),
				'RequiresCP'  => $theme->display( 'RequiresCP' ),
				'PluginURI'   => $theme->display( 'PluginURI' ),
			);
		}

		$this->cp_themes = $cp_themes;
		return $this->cp_themes;
	}

	// Get data from the directory for all installed ClassicPress themes
	private function get_directory_data( $force = false ) {
		return $this->directory_updates( 'themes', $this->get_cp_themes(), $force );
	}

	// Filter to trigger updates using Update URI header
	public function update_uri_filter( $update, $theme_data, $theme_stylesheet, $locales ) {

		// https://developer.wordpress.org/reference/hooks/update_themes_hostname/

		if ( ! self::matches_directory_theme( $theme_data['UpdateURI'] ?? '', $theme_stylesheet ) ) {
			return $update;
		}
		$slug = $theme_stylesheet;

		// Check if we have that theme in installed ones
		$themes = $this->get_cp_themes();

		if ( ! array_key_exists( $slug, $themes ) ) {
			return $update;
		}

		// Check if we have that theme in directory ones
		$dir_data = $this->get_directory_data();
		if ( ! array_key_exists( $slug, $dir_data ) ) {
			return $update;
		}

		$theme = $themes[ $slug ];
		$data  = $dir_data[ $slug ];

		if ( version_compare( $theme['Version'], $data['Version'] ) >= 0 ) {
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
			'slug'         => $theme_stylesheet,
			'version'      => $data['Version'],
			'package'      => $data['Download'],
			'requires_php' => $data['RequiresPHP'],
			'requires_cp'  => $data['RequiresCP'],
			'url'          => 'https://' . wp_parse_url( \CLASSICPRESS_DIRECTORY_INTEGRATION_URL, PHP_URL_HOST ) . '/themes/' . $theme_stylesheet,
		);

		return $update;
	}
}
