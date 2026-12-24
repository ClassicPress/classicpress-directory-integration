<?php

namespace ClassicPress\Directory;

require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

class ThemeInstall {


	use Helpers;

	private $page = null;

	public function __construct() {
		// Add Menu Items.
		if ( is_multisite() ) {
			add_action( 'network_admin_menu', array( $this, 'create_menu' ), 100 );
			add_action( 'network_admin_menu', array( $this, 'rename_menu' ) );
		} else {
			add_action( 'admin_menu', array( $this, 'create_menu' ), 100 );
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
		if ( ! current_user_can( 'install_themes' ) ) {
			return;
		}

		$this->page = add_submenu_page(
			'themes.php',
			esc_html__( 'ClassicPress Themes', 'classicpress-directory-integration' ),
			esc_html__( 'Install CP Themes', 'classicpress-directory-integration' ),
			'install_themes',
			'classicpress-directory-integration-theme-install',
			array( $this, 'render_menu' ),
			2
		);

		add_action( 'load-' . $this->page, array( $this, 'install_action' ) );
	}

	public function rename_menu() {
		global $submenu;
		foreach ( $submenu['themes.php'] as $key => $value ) {
			if ( $value[2] !== 'theme-install.php' ) {
				continue;
			}
			$submenu['themes.php'][ $key ][0] = esc_html__( 'Install WP Themes', 'classicpress-directory-integration' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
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
	public static function do_directory_request( $args = array(), $type = 'themes' ) {
		return self::request_directory( self::sanitize_args( $args ), $type );
	}

	private static function request_directory( $args, $type ) {
		if ( 'themes' !== $type ) {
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
		$other_notices = get_transient( 'cpdi_ti_notices' );
		$notice        = is_string( $other_notices ) ? $other_notices : '';
		$failure_style = $failure ? 'notice-error' : 'notice-success';
		$notice       .= '<div class="notice ' . $failure_style . ' is-dismissible">';
		$notice       .= '    <p>' . esc_html( $message ) . '</p>';
		$notice       .= '</div>';
		set_transient( 'cpdi_ti_notices', $notice, \HOUR_IN_SECONDS );
	}

	// Display notices
	private function display_notices() {
		$notices = get_transient( 'cpdi_ti_notices' );
		if ( ! is_string( $notices ) ) {
			return;
		}
		// This contains html formatted from 'add_notice' function that uses 'esc_html'.
		echo $notices; //phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		delete_transient( 'cpdi_ti_notices' );
	}

	// Deal with installation requests
	public function install_action() {

		if ( ! isset( $_GET['action'] ) || 'install' !== $_GET['action'] ) {
			return;
		}
		if ( is_multisite() !== is_network_admin() || ! current_user_can( 'install_themes' ) ) {
			return;
		}
		if ( ! isset( $_GET['slug'] ) || ! is_string( $_GET['slug'] ) ) {
			return;
		}

		$slug  = sanitize_key( wp_unslash( $_GET['slug'] ) );
		$nonce = 'cpdi-install-theme_' . $slug;
		check_admin_referer( $nonce );

		$catalog_url = remove_query_arg( array( 'action', 'slug', '_wpnonce' ) );

		$item = self::directory_item( 'themes', $slug, true );
		if ( is_wp_error( $item ) ) {
			$this->add_notice( $item->get_error_message(), true );
			wp_safe_redirect( $catalog_url );
			exit;
		}

		$skin = new \Theme_Installer_Skin(
			array(
				'title' => esc_html__( 'Install Theme', 'classicpress-directory-integration' ),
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
		$this->show_directory_install( new \Theme_Upgrader( $skin ), $item['meta']['download_link'], $catalog_url );
	}

	// Render "CP Themes" menu
	public function render_menu() {
	 // phpcs:ignore Generic.Metrics.CyclomaticComplexity.TooHigh
		// Load local themes information
		$local_cp_themes = wp_get_themes();
		$stylesheet      = get_stylesheet();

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
		$result = self::request_directory( $args, 'themes' );
		if ( false === $result['success'] ) {
			$this->add_notice( $result['error'], true );
		}

		// Set up variables
		$themes = $result['response'] ?? array();
		$pages  = $result['total-pages'] ?? 0;

		if ( $result['success'] && array() === $themes ) {
			$this->add_notice( esc_html__( 'No themes found.', 'classicpress-directory-integration' ), true );
		}

		// Display notices
		$this->display_notices();
		?>

		<div class="wrap plugin-install-tab">
			<h1 class="wp-heading-inline"><?php echo esc_html__( 'Themes', 'classicpress-directory-integration' ); ?></h1>
			<h2 class="screen-reader-text"><?php echo esc_html__( 'Themes list', 'classicpress-directory-integration' ); ?></h2>

			<!-- Search form -->
			<div class="cp-plugin-search-form">
				<form method="GET" action="<?php echo esc_url( add_query_arg( array( 'page' => 'classicpress-directory-integration-theme-install' ), remove_query_arg( array( 'getpage' ) ) ) ); ?>">
					<fieldset class="cp-plugin-search-box">
						<label for="searchfor" class="screen-reader-text"><?php echo esc_html__( 'Search for a theme', 'classicpress-directory-integration' ); ?></label>
						<input type="hidden" name="searchingfor" value="<?php echo esc_html( $searching ); ?>">
						<input type="search" id="searchfor" name="searchfor" class="wp-filter-search" <?php echo $searching !== '' ? 'value="' . esc_html( $searching ) . '" ' : ''; ?>placeholder="<?php echo esc_html__( 'Search for a theme...', 'classicpress-directory-integration' ); ?>">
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
					foreach ( $themes as $theme ) {
						$slug           = $theme['meta']['slug'];
						$content        = self::unwrap_markdown_headings( $theme['content']['rendered'] );
						$vetted         = 'passing' === $theme['meta']['cpcs_status'] ? '<span class="vetted-theme dashicons dashicons-shield"></span>' : '';
						$vetted_article = 'passing' === $theme['meta']['cpcs_status'] ? ' vetted-theme' : '';
						?>
						<article class="cp-plugin-card<?php echo esc_attr( $vetted_article ); ?>" id="cp-plugin-id-<?php echo esc_attr( $slug ); ?>">
							<header class="cp-plugin-card-header">
								<h3>
								<?php
								echo esc_html( $theme['title']['rendered'] );
								echo wp_kses_post( $vetted );
								?>
								</h3>
								<div class="cp-plugin-author"><?php echo wp_kses( sprintf( __( 'By <b>%1$s</b>.', 'classicpress-directory-integration' ), $theme['meta']['developer_name'] ), array( 'b' => array() ) ); ?></div>
							</header>
							<div class="cp-plugin-card-body">
								<div class="cp-plugin-description"><?php echo wp_kses_post( $theme['excerpt']['rendered'] ); ?></div>
							</div>
							<footer class="cp-plugin-card-footer" data-content="<?php echo esc_attr( $content ); ?>">
								<div class="cp-plugin-installs"><?php echo esc_html( $theme['meta']['active_installations'] === '' ? 0 : $theme['meta']['active_installations'] ) . esc_html__( ' Active Installations', 'classicpress-directory-integration' ); ?></div>
								<div class="cp-plugin-actions">
									<a href="https://directory.classicpress.net/themes/<?php echo esc_attr( $slug ); ?>" target="_blank" class="button link-txt"><?php esc_html_e( 'More Details', 'classicpress-directory-integration' ); ?></a>
									<?php
									if ( ! array_key_exists( $slug, $local_cp_themes ) ) {
										echo '<a href="' . esc_url(
											wp_nonce_url(
												add_query_arg(
													array(
														'action' => 'install',
														'slug' => $slug,
													)
												),
												'cpdi-install-theme_' . $slug
											)
										) . '" class="button install-now">' . esc_html__( 'Install', 'classicpress-directory-integration' ) . '</a>';
									}
									if ( isset( $local_cp_themes[ $slug ] ) && $local_cp_themes[ $slug ]->exists() ) {
										$local_theme = $local_cp_themes[ $slug ];
										if ( is_network_admin() ) {
											if ( $local_theme->is_allowed( 'network' ) ) {
												echo '<span class="button cp-plugin-installed" tabindex="0">' . esc_html__( 'Network Enabled', 'classicpress-directory-integration' ) . '</span>';
											} elseif ( current_user_can( 'manage_network_themes' ) ) {
												$url = add_query_arg(
													array(
														'action' => 'enable',
														'theme'  => rawurlencode( $slug ),
													),
													network_admin_url( 'themes.php' )
												);
												echo '<a href="' . esc_url( wp_nonce_url( $url, 'enable-theme_' . $slug ) ) . '" class="button button-primary">' . esc_html__( 'Network Enable', 'classicpress-directory-integration' ) . '</a>';
											}
										} elseif ( $slug === $stylesheet ) {
											echo '<span class="button cp-plugin-installed" tabindex="0">' . esc_html__( 'Active', 'classicpress-directory-integration' ) . '</span>';
										} elseif ( current_user_can( 'switch_themes' ) && $local_theme->is_allowed() ) {
											$url = add_query_arg(
												array(
													'action'     => 'activate',
													'stylesheet' => rawurlencode( $slug ),
												),
												admin_url( 'themes.php' )
											);
											echo '<a href="' . esc_url( wp_nonce_url( $url, 'switch-theme_' . $slug ) ) . '" class="button button-primary">' . esc_html__( 'Activate', 'classicpress-directory-integration' ) . '</a>';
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

				<nav aria-label="<?php esc_attr_e( 'theme search results navigation', 'classicpress-directory-integration' ); ?>">
					<ul class="cp-plugins-pagination">
						<?php
						$previous = 0;
						foreach ( self::directory_page_links( $page, $pages ) as $x ) {
							if ( $x - $previous > 1 ) {
								echo '<li aria-hidden="true">&hellip;</li>';
							}
							$previous = $x;

							$current_page = ( $x === $page ) ? ' cp-current-page" aria-current="page' : '';
							$link         = '<a href="' . esc_url_raw( add_query_arg( array( 'getpage' => $x ), remove_query_arg( array( 'getpage', 'searchingfor' ) ) ) ) . '">' . (int) $x . '</a>';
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
