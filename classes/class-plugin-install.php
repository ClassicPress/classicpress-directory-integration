<?php

namespace ClassicPress\Directory;

require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

class PluginInstall {

	use Helpers;

	private $local_cp_plugins = false;

	private $page = null;

	public function __construct() {
		// Add menu under plugins.
		if ( is_multisite() ) {
			add_action( 'network_admin_menu', array( $this, 'create_menu' ), 100 );
			add_action( 'network_admin_menu', array( $this, 'rename_menu' ) );
		} else {
			add_action( 'admin_menu', array( $this, 'create_menu' ), 100 );
			add_action( 'admin_menu', array( $this, 'rename_menu' ) );
		}
		add_action( 'admin_enqueue_scripts', array( $this, 'styles' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'scripts' ) );
	}

	public function styles( $hook ) {
		if ( $hook !== $this->page ) {
			return;
		}
		wp_enqueue_style( 'classicpress-directory-integration-css', plugins_url( '../styles/directory-integration.css', __FILE__ ), array() );
	}

	public function scripts( $hook ) {
		if ( $hook !== $this->page ) {
			return;
		}
		wp_enqueue_script( 'classicpress-directory-integration-js', plugins_url( '../scripts/directory-integration.js', __FILE__ ), array( 'wp-i18n', 'cp-polyfill' ), false, true );
		wp_set_script_translations( 'classicpress-directory-integration-js', 'classicpress-directory-integration', plugin_dir_path( 'classicpress-directory-integration' ) . 'languages' );
	}

	public function create_menu() {
		if ( ! current_user_can( 'install_plugins' ) ) {
			return;
		}

		$this->page = add_submenu_page(
			'plugins.php',
			esc_html__( 'Install ClassicPress Plugins', 'classicpress-directory-integration' ),
			esc_html__( 'Install CP Plugins', 'classicpress-directory-integration' ),
			'install_plugins',
			'classicpress-directory-integration-plugin-install',
			array( $this, 'render_menu' ),
			2
		);

		add_action( 'load-' . $this->page, array( $this, 'install_action' ) );
	}

	public function rename_menu() {
		if ( ! current_user_can( 'install_plugins' ) ) {
			return;
		}

		global $submenu;
		foreach ( $submenu['plugins.php'] as $key => $value ) {
			if ( $value[2] !== 'plugin-install.php' ) {
				continue;
			}
			$submenu['plugins.php'][ $key ][0] = esc_html__( 'Install WP Plugins', 'classicpress-directory-integration' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	// Get locally installed plugins by their unambiguous Directory identity.
	private function get_local_cp_plugins() {
		if ( false === $this->local_cp_plugins ) {
			$this->local_cp_plugins = self::directory_plugin_inventory();
		}
		return $this->local_cp_plugins;
	}

	// Validate and sanitize args for quering the ClassicPress Directory
	public static function sanitize_args( $args ) {
		foreach ( $args as $key => $value ) {
			$sanitized = false;
			switch ( $key ) {
				case 'per_page':
				case 'page':
					$args[ $key ] = (int) $value;
					$sanitized    = true;
					break;
				case 'byslug':
					$args[ $key ] = preg_replace( '/[^A-Za-z0-9_-]/', '', is_string( $value ) ? $value : '' );
					$sanitized    = true;
					break;
				case 'search':
					$args[ $key ] = self::directory_search_text( $value );
					$sanitized    = true;
					break;
				case '_fields':
					$args[ $key ] = preg_replace( '/[^A-Za-z0-9_,-]/', '', is_string( $value ) ? $value : '' );
					$sanitized    = true;
					break;
			}
			if ( $sanitized ) {
				continue;
			}
			unset( $args[ $key ] );
		}
		return $args;
	}

	// Query the ClassicPress Directory
	public static function do_directory_request( $args = array(), $type = 'plugins' ) {
		return self::request_directory( self::sanitize_args( $args ), $type );
	}

	private static function request_directory( $args, $type ) {
		if ( ! in_array( $type, array( 'plugins', 'themes' ), true ) ) {
			return array(
				'success' => false,
				'error'   => self::invalid_directory_response()->get_error_message(),
			);
		}

		if ( isset( $args['byslug'] ) ) {
			$fields = $args['_fields'] ?? '';
			$item   = self::directory_item( $type, $args['byslug'], 'meta,title' === $fields );
			return is_wp_error( $item )
				? array(
					'success' => false,
					'error'   => $item->get_error_message(),
				)
				: array(
					'success'     => true,
					'total-pages' => 1,
					'total-items' => 1,
					'response'    => array( $item ),
				);
		}

		$endpoint = \CLASSICPRESS_DIRECTORY_INTEGRATION_URL . $type . '?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
		$result   = self::directory_page( $endpoint, $args['page'] ?? 1, $args['per_page'] ?? 10 );
		return is_wp_error( $result )
			? array(
				'success' => false,
				'error'   => $result->get_error_message(),
			)
			: $result;
	}

	// Enqueue a notice
	private function add_notice( $message, $failure = false ) {
		$other_notices = get_transient( 'cpdi_pi_notices' );
		$notice        = is_string( $other_notices ) ? $other_notices : '';
		$failure_style = $failure ? 'notice-error' : 'notice-success';
		$notice       .= '<div class="notice ' . $failure_style . ' is-dismissible">';
		$notice       .= '    <p>' . esc_html( $message ) . '</p>';
		$notice       .= '</div>';
		set_transient( 'cpdi_pi_notices', $notice, \HOUR_IN_SECONDS );
	}

	// Display notices
	private function display_notices() {
		$notices = get_transient( 'cpdi_pi_notices' );
		if ( ! is_string( $notices ) ) {
			return;
		}
		// This contains html formatted from 'add_notice' function that uses 'esc_html'.
		echo $notices; //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		delete_transient( 'cpdi_pi_notices' );
	}

	// Deal with installation requests
	public function install_action() {

		if ( ! isset( $_GET['action'] ) || 'install' !== $_GET['action'] ) {
			return;
		}
		if ( is_multisite() !== is_network_admin() || ! current_user_can( 'install_plugins' ) ) {
			return;
		}
		if ( ! isset( $_GET['slug'] ) || ! is_string( $_GET['slug'] ) ) {
			return;
		}

		$slug  = sanitize_key( wp_unslash( $_GET['slug'] ) );
		$nonce = 'cpdi-install-plugin_' . $slug;
		check_admin_referer( $nonce );

		$catalog_url = remove_query_arg( array( 'action', 'slug', '_wpnonce' ) );

		$local_cp_plugins = $this->get_local_cp_plugins();
		if ( array_key_exists( $slug, $local_cp_plugins ) && ! isset( $local_cp_plugins[ $slug ] ) ) {
			$item = new \WP_Error( 'cpdi_ambiguous_plugin', __( 'Multiple installed plugins use this Directory listing.', 'classicpress-directory-integration' ) );
		} else {
			$item = self::directory_item( 'plugins', $slug, true );
		}

		if ( is_wp_error( $item ) ) {
			$this->add_notice( $item->get_error_message(), true );
			wp_safe_redirect( $catalog_url );
			exit;
		}

		$skin = new \Plugin_Installer_Skin(
			array(
				'title' => esc_html__( 'Install Plugin', 'classicpress-directory-integration' ),
				'url'   => add_query_arg(
					array(
						'action' => 'install',
						'slug'   => $slug,
					),
					$catalog_url
				),
				'nonce' => $nonce,
			)
		);
		$this->show_directory_install( new \Plugin_Upgrader( $skin ), $item['meta']['download_link'], $catalog_url );
	}

	// Render "Install CP plugins" menu
	public function render_menu() {
	 // phpcs:ignore Generic.Metrics.CyclomaticComplexity.TooHigh
		// Load local plugins information
		$local_cp_plugins = $this->get_local_cp_plugins();

		// Set age number if empty
		// We check nonces only on activations and installations.
		// In this function nothing is modified.
		$page = isset( $_REQUEST['getpage'] ) ? (int) $_REQUEST['getpage'] : 1; //phpcs:ignore WordPress.Security.NonceVerification.Recommended

		// Query the directory
		$args = array(
			'per_page' => 12,
			'page'     => $page,
		);

		if ( isset( $_REQUEST['searchfor'] ) ) { //phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$args['search'] = is_string( $_REQUEST['searchfor'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['searchfor'] ) ) : ''; //phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		// Reset paginations for new searches
		$searching = $args['search'] ?? '';
		if ( isset( $_REQUEST['searchingfor'] ) ) { //phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$previous_search = is_string( $_REQUEST['searchingfor'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['searchingfor'] ) ) : ''; //phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( $previous_search !== $searching ) {
				$args['page'] = 1;
			}
		}

		$page   = $args['page'];
		$result = self::request_directory( $args, 'plugins' );
		if ( false === $result['success'] ) {
			$this->add_notice( $result['error'], true );
		}

		// Set up variables
		$plugins = $result['response'] ?? array();
		$pages   = $result['total-pages'] ?? 0;

		if ( $result['success'] && array() === $plugins ) {
			$this->add_notice( esc_html__( 'No plugins found.', 'classicpress-directory-integration' ), true );
		}

		// Display notices
		$this->display_notices();
		?>

		<div class="wrap plugin-install-tab">
			<h1 class="wp-heading-inline"><?php echo esc_html__( 'Plugins', 'classicpress-directory-integration' ); ?></h1>
			<h2 class="screen-reader-text"><?php echo esc_html__( 'Plugins list', 'classicpress-directory-integration' ); ?></h2>

			<!-- Search form -->
			<div class="cp-plugin-search-form">
				<form method="GET" action="<?php echo esc_url( add_query_arg( array( 'page' => 'classicpress-directory-integration-plugin-install' ), remove_query_arg( array( 'getpage' ) ) ) ); ?>">
					<fieldset class="cp-plugin-search-box">
						<label for="searchfor" class="screen-reader-text" ><?php echo esc_html__( 'Search for plugins', 'classicpress-directory-integration' ); ?></label>
						<input type="hidden" name="searchingfor" value="<?php echo esc_html( $searching ); ?>">
						<input type="search" id="searchfor" name="searchfor" class="wp-filter-search" <?php echo $searching !== '' ? 'value="' . esc_html( $searching ) . '" ' : ''; ?>placeholder="<?php echo esc_html__( 'Search for a plugin...', 'classicpress-directory-integration' ); ?>">
						<?php
						foreach ( (array) $_GET as $key => $val ) { //phpcs:ignore WordPress.Security.NonceVerification.Recommended
							if ( in_array( $key, array( 'searchfor', 'getpage', 'searchingfor' ) ) ) {
								continue;
							}
							echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_html( $val ) . '" />';
						}
						?>
					</fieldset>
				</form>
			</div>
			<hr class="wp-header-end">

			<div class="cp-plugins-page">
				<div class="cp-plugin-cards">
					<?php
					foreach ( $plugins as $plugin ) {
						$slug           = $plugin['meta']['slug'];
						$content        = self::unwrap_markdown_headings( $plugin['content']['rendered'] );
						$vetted         = 'passing' === $plugin['meta']['cpcs_status'] ? '<span class="dashicons dashicons-shield"></span>' : '';
						$vetted_article = 'passing' === $plugin['meta']['cpcs_status'] ? ' vetted-plugin' : '';
						?>
						<article class="cp-plugin-card<?php echo esc_attr( $vetted_article ); ?>" id="cp-plugin-id-<?php echo esc_attr( $slug ); ?>">
							<header class="cp-plugin-card-header">
								<h3>
								<?php
								echo esc_html( $plugin['title']['rendered'] );
								echo wp_kses_post( $vetted );
								?>
								</h3>
								<div class="cp-plugin-author"><?php echo wp_kses( sprintf( __( 'By <b>%1$s</b>.', 'classicpress-directory-integration' ), $plugin['meta']['developer_name'] ), array( 'b' => array() ) ); ?></div>
							</header>
							<div class="cp-plugin-card-body">
								<div class="cp-plugin-description"><?php echo wp_kses_post( $plugin['excerpt']['rendered'] ); ?></div>
							</div>
							<footer class="cp-plugin-card-footer" data-content="<?php echo esc_attr( $content ); ?>">
								<div class="cp-plugin-installs"><?php echo esc_html( $plugin['meta']['active_installations'] === '' ? 0 : $plugin['meta']['active_installations'] ) . esc_html__( ' Active Installations', 'classicpress-directory-integration' ); ?></div>
								<div class="cp-plugin-actions">
									<a href="https://directory.classicpress.net/plugins/<?php echo esc_attr( $slug ); ?>" target="_blank" class="button link-txt"><?php esc_html_e( 'More Details', 'classicpress-directory-integration' ); ?></a>
									<?php
									if ( ! array_key_exists( $slug, $local_cp_plugins ) ) {
										echo '<a href="' . esc_url(
											wp_nonce_url(
												add_query_arg(
													array(
														'action' => 'install',
														'slug' => $slug,
													)
												),
												'cpdi-install-plugin_' . $slug
											)
										) . '" class="button install-now">' . esc_html__( 'Install', 'classicpress-directory-integration' ) . '</a>';
									}
									if ( array_key_exists( $slug, $local_cp_plugins ) && ! isset( $local_cp_plugins[ $slug ] ) ) {
										echo '<span class="button disabled" aria-disabled="true">' . esc_html__( 'Multiple installed matches', 'classicpress-directory-integration' ) . '</span>';
									} elseif ( isset( $local_cp_plugins[ $slug ] ) ) {
										$plugin_file = $local_cp_plugins[ $slug ]['WPSlug'];
										$is_active   = is_network_admin() ? is_plugin_active_for_network( $plugin_file ) : is_plugin_active( $plugin_file );
										if ( $is_active ) {
											$label = is_network_admin() ? __( 'Network Active', 'classicpress-directory-integration' ) : __( 'Active', 'classicpress-directory-integration' );
											echo '<span class="button cp-plugin-installed" tabindex="0">' . esc_html( $label ) . '</span>';
										} elseif ( ( ! is_multisite() || is_network_admin() || ! is_network_only_plugin( $plugin_file ) )
											&& current_user_can( 'activate_plugins' ) && current_user_can( 'activate_plugin', $plugin_file ) ) {
											$url   = add_query_arg(
												array(
													'action' => 'activate',
													'plugin' => rawurlencode( $plugin_file ),
												),
												self_admin_url( 'plugins.php' )
											);
											$label = is_network_admin() ? __( 'Network Activate', 'classicpress-directory-integration' ) : __( 'Activate', 'classicpress-directory-integration' );
											echo '<a href="' . esc_url( wp_nonce_url( $url, 'activate-plugin_' . $plugin_file ) ) . '" class="button button-primary">' . esc_html( $label ) . '</a>';
										}
									}
									?>
								</div>
							</footer>
						</article>
						<?php
					}
					?>
				</div>

				<nav aria-label="<?php esc_attr_e( 'Plugin search results navigation', 'classicpress-directory-integration' ); ?>">
					<ul class="cp-plugins-pagination">
						<?php
						$previous = 0;
						foreach ( self::directory_page_links( $page, $pages ) as $x ) {
							if ( $x - $previous > 1 ) {
								echo '<li aria-hidden="true">&hellip;</li>';
							}
							$previous = $x;

							$current_page = ( $x === $page ) ? ' cp-current-page" aria-current="page' : '';
							$link         = '<a href="' . esc_url( add_query_arg( array( 'getpage' => $x ), remove_query_arg( array( 'getpage', 'searchingfor' ) ) ) ) . '">' . (int) $x . '</a>';
							echo '<li class="cp-search-page-item' . wp_kses_post( $current_page ) . '">' . wp_kses_post( $link ) . '</li>';
						}
						?>
					</ul>
				</nav>


			</div>
		</div>

		<?php
	} // End of render_menu()
}
