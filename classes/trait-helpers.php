<?php

namespace ClassicPress\Directory;

trait Helpers {

	/** Unwrap the Directory's Markdown heading containers in one pass. */
	private static function unwrap_markdown_headings( $html ) {
		$opening = '<div class="markdown-heading">';
		$closing = '</div>';
		$result  = '';
		$offset  = 0;
		while ( false !== ( $start = strpos( $html, $opening, $offset ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$content = $start + strlen( $opening );
			$end     = strpos( $html, $closing, $content );
			if ( false === $end ) {
				break;
			}
			$result .= substr( $html, $offset, $start - $offset ) . substr( $html, $content, $end - $content );
			$offset  = $end + strlen( $closing );
		}
		return $result . substr( $html, $offset );
	}

	/** Completed aggregate HTTP requests, including failures, for this PHP execution. */
	private $directory_attempts = array();
	private $directory_cache    = array();

	private static function invalid_directory_response() {
		return new \WP_Error( 'cpdi_invalid_response', __( 'The ClassicPress Directory returned an incomplete or invalid response.', 'classicpress-directory-integration' ) );
	}

	private static function fetch_directory_records( $endpoint, $include_site_id = false ) {
		$response = wp_remote_get( $endpoint, array( 'user-agent' => classicpress_user_agent( $include_site_id ) ) );
		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'cpdi_unavailable', __( 'Could not connect to the ClassicPress Directory. Please try again later.', 'classicpress-directory-integration' ) );
		}

		$status = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			if ( ! is_int( $status ) || $status < 100 || $status > 599 ) {
				return self::invalid_directory_response();
			}
			return new \WP_Error(
				'cpdi_http_error',
				// Translators: %s is the HTTP status code.
				sprintf( __( 'The ClassicPress Directory returned HTTP status %s.', 'classicpress-directory-integration' ), $status )
			);
		}

		$body = wp_remote_retrieve_body( $response );
		// Associative decoding alone cannot distinguish an empty object from an empty list.
		if ( ! is_string( $body ) || '[' !== substr( ltrim( $body ), 0, 1 ) ) {
			return self::invalid_directory_response();
		}
		$records = json_decode( $body, true );
		if ( ! is_array( $records ) ) {
			return self::invalid_directory_response();
		}

		return array(
			'records'  => $records,
			'response' => $response,
		);
	}

	private static function string_fields( $record, $fields ) {
		if ( ! is_array( $record ) ) {
			return false;
		}
		foreach ( $fields as $field ) {
			if ( ! is_string( $record[ $field ] ?? null ) ) {
				return false;
			}
		}
		return true;
	}

	private static function directory_slug( $slug ) {
		return is_string( $slug ) && '' !== $slug && sanitize_key( $slug ) === $slug;
	}

	/** Read the Directory identity already resolved by get_plugin_data(). */
	private static function directory_plugin_slug( $uri ) {
		$prefix = \CLASSICPRESS_DIRECTORY_INTEGRATION_URL . 'plugins?byslug=';
		if ( ! is_string( $uri ) || 0 !== strpos( $uri, $prefix ) ) {
			return '';
		}
		$slug = substr( $uri, strlen( $prefix ) );
		return self::directory_slug( $slug ) ? $slug : '';
	}

	private static function directory_plugin_inventory() {
		$inventory = array();
		foreach ( get_plugins() as $file => $plugin ) {
			// Directory packages must have their own plugin directory.
			if ( '.' === dirname( $file ) ) {
				continue;
			}
			$slug = self::directory_plugin_slug( $plugin['UpdateURI'] ?? '' );
			if ( '' === $slug ) {
				continue;
			}
			// A repeated Directory slug must not select any of the local files.
			$inventory[ $slug ] = array_key_exists( $slug, $inventory )
				? null
				: array(
					'WPSlug'  => $file,
					'Name'    => $plugin['Name'],
					'Version' => $plugin['Version'],
				);
		}
		return $inventory;
	}

	/** Let the native skin render the filesystem form, errors and completion actions. */
	private function show_directory_install( $upgrader, $package, $catalog_url ) {
		require_once ABSPATH . 'wp-admin/admin-header.php';
		$upgrader->install( $package );
		printf(
			'<p><a href="%s">%s</a></p>',
			esc_url( $catalog_url ),
			esc_html__( 'Return to the ClassicPress Directory', 'classicpress-directory-integration' )
		);
		require_once ABSPATH . 'wp-admin/admin-footer.php';
		exit;
	}

	private static function directory_search_text( $value ) {
		return is_string( $value ) ? sanitize_text_field( $value ) : '';
	}

	private static function count_value( $value ) {
		if ( ! is_int( $value ) && ( ! is_string( $value ) || 1 !== preg_match( '/^[0-9]+$/D', $value ) ) ) {
			return false;
		}
		return filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
	}

	private static function valid_install_count( $value ) {
		return '' === $value || false !== self::count_value( $value );
	}

	private static function valid_card( $record ) {
		$meta = $record['meta'] ?? null;
		return self::string_fields( $meta, array( 'slug', 'cpcs_status', 'developer_name' ) )
			&& self::directory_slug( $meta['slug'] )
			&& self::valid_install_count( $meta['active_installations'] ?? null )
			&& self::string_fields( $record['title'] ?? null, array( 'rendered' ) )
			&& self::string_fields( $record['content'] ?? null, array( 'rendered' ) )
			&& self::string_fields( $record['excerpt'] ?? null, array( 'rendered' ) );
	}

	private static function directory_item( $type, $slug, $for_install = false ) {
		if ( ! self::directory_slug( $slug ) ) {
			return self::invalid_directory_response();
		}
		$endpoint = \CLASSICPRESS_DIRECTORY_INTEGRATION_URL . $type . '?byslug=' . rawurlencode( $slug );
		if ( $for_install ) {
			$endpoint .= '&_fields=meta,title';
		}
		$result = self::fetch_directory_records( $endpoint, ! $for_install );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$records = $result['records'];
		if ( array() === $records ) {
			return new \WP_Error( 'cpdi_item_not_found', __( 'The requested item was not found in the ClassicPress Directory.', 'classicpress-directory-integration' ) );
		}
		$total = wp_remote_retrieve_header( $result['response'], 'x-wp-total' );
		$item  = $records[0];
		if ( 1 !== count( $records ) || ( '' !== $total && 1 !== self::count_value( $total ) )
			|| ( $item['meta']['slug'] ?? null ) !== $slug
			|| ! self::string_fields( $item['title'] ?? null, array( 'rendered' ) ) ) {
			return self::invalid_directory_response();
		}

		if ( $for_install ) {
			$package = $item['meta']['download_link'] ?? null;
			if ( ! is_string( $package ) || '' === trim( $package ) ) {
				return new \WP_Error( 'cpdi_missing_package', __( 'The ClassicPress Directory did not provide an installation package.', 'classicpress-directory-integration' ) );
			}
		} elseif ( ! self::string_fields( $item['meta'], array( 'developer_name', 'requires_php', 'category_names', 'current_version' ) )
			|| ! self::valid_install_count( $item['meta']['active_installations'] ?? null )
			|| ! self::string_fields( $item['content'] ?? null, array( 'rendered' ) )
			|| ! self::string_fields( $item['excerpt'] ?? null, array( 'rendered' ) ) ) {
			return self::invalid_directory_response();
		}
		return $item;
	}

	private static function directory_page( $endpoint, $page, $per_page ) {
		if ( $page < 1 || $per_page < 1 ) {
			return self::invalid_directory_response();
		}
		$result = self::fetch_directory_records( $endpoint );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$records = $result['records'];
		$count   = count( $records );
		if ( $count > $per_page ) {
			return self::invalid_directory_response();
		}

		$seen = array();
		foreach ( $records as $record ) {
			if ( ! self::valid_card( $record ) || isset( $seen[ $record['meta']['slug'] ] ) ) {
				return self::invalid_directory_response();
			}
			$seen[ $record['meta']['slug'] ] = true;
		}

		$total = self::count_value( wp_remote_retrieve_header( $result['response'], 'x-wp-total' ) );
		$pages = self::count_value( wp_remote_retrieve_header( $result['response'], 'x-wp-totalpages' ) );
		// Keep valid cards visible even when the response cannot supply trustworthy page links.
		if ( false === $total || false === $pages
			|| ( 0 === $total ? 0 : 1 + intdiv( $total - 1, $per_page ) ) !== $pages
			|| ( 0 === $pages && 0 !== $count )
			|| ( $pages > 0 && ( $page > $pages || min( $per_page, $total - ( $page - 1 ) * $per_page ) !== $count ) ) ) {
			$pages = 0;
			$total = $count;
		}

		return array(
			'success'     => true,
			'total-pages' => $pages,
			'total-items' => $total,
			'response'    => $records,
		);
	}

	/** Keep the first and last pages and the neighbours of the current page. */
	private static function directory_page_links( $page, $pages ) {
		if ( $pages < 2 ) {
			return array();
		}
		$start = max( 1, $page - 2 );
		$end   = $page + min( 2, $pages - $page );
		return array_unique( array_merge( array( 1 ), range( $start, $end ), array( $pages ) ) );
	}

	private static function valid_update_record( $record ) {
		return self::string_fields( $record, array( 'Download', 'Version', 'RequiresPHP', 'RequiresCP' ) )
			&& '' !== trim( $record['Download'] )
			&& '' !== trim( $record['Version'] )
			&& self::valid_install_count( $record['active_installs'] ?? null );
	}

	private static function valid_directory_cache( $cache, $inventory ) {
		if ( ! is_array( $cache ) || ! is_array( $cache['slugs'] ?? null ) || ! is_array( $cache['records'] ?? null ) ) {
			return false;
		}
		$covered = array();
		foreach ( $cache['slugs'] as $slug ) {
			if ( ! self::directory_slug( $slug ) ) {
				return false;
			}
			$covered[ $slug ] = true;
		}
		if ( array_diff_key( $inventory, $covered ) ) {
			return false;
		}
		foreach ( $cache['records'] as $slug => $record ) {
			if ( ! isset( $covered[ $slug ] ) || ! self::valid_update_record( $record ) ) {
				return false;
			}
		}
		return true;
	}

	private function directory_updates( $type, $inventory, $force ) {
		if ( array() === $inventory ) {
			return array();
		}
		$slugs = array_map( 'strval', array_keys( $inventory ) );
		sort( $slugs, SORT_STRING );
		$endpoint  = \CLASSICPRESS_DIRECTORY_INTEGRATION_URL . $type . '?byslug=' . implode( ',', array_map( 'rawurlencode', $slugs ) ) . '&_fields=meta';
		$key       = get_current_blog_id() . ':' . $endpoint;
		$transient = 'cpdi_directory_data_' . $type;
		$attempt   = $this->directory_attempts[ $key ] ?? null;

		if ( is_array( $attempt ) ) {
			return $attempt;
		}
		if ( ! $force ) {
			if ( ! array_key_exists( $key, $this->directory_cache ) ) {
				$cached = get_transient( $transient );

				$this->directory_cache[ $key ] = self::valid_directory_cache( $cached, $inventory ) ? array_intersect_key( $cached['records'], $inventory ) : null;
			}
			if ( is_array( $this->directory_cache[ $key ] ) ) {
				return $this->directory_cache[ $key ];
			}
		}
		if ( is_wp_error( $attempt ) ) {
			return array();
		}

		$result = self::fetch_directory_records( $endpoint, true );
		$data   = is_wp_error( $result ) ? $result : self::directory_update_map( $result['records'], $inventory );

		$this->directory_attempts[ $key ] = $data;
		if ( is_wp_error( $data ) ) {
			return array();
		}

		// Record coverage even when the Directory returned no matching records.
		set_transient(
			$transient,
			array(
				'slugs'   => $slugs,
				'records' => $data,
			),
			3 * HOUR_IN_SECONDS
		);
		return $data;
	}

	private static function directory_update_map( $records, $inventory ) {
		$data = array();
		if ( count( $records ) > count( $inventory ) ) {
			return self::invalid_directory_response();
		}
		foreach ( $records as $record ) {
			$meta = $record['meta'] ?? null;
			$slug = $meta['slug'] ?? null;
			if ( ! self::directory_slug( $slug ) || ! isset( $inventory[ $slug ] ) || isset( $data[ $slug ] ) ) {
				return self::invalid_directory_response();
			}
			$entry = array(
				'Download'        => $meta['download_link'] ?? null,
				'Version'         => $meta['current_version'] ?? null,
				'RequiresPHP'     => $meta['requires_php'] ?? null,
				'RequiresCP'      => $meta['requires_cp'] ?? null,
				'active_installs' => $meta['active_installations'] ?? null,
			);
			if ( ! self::valid_update_record( $entry ) ) {
				return self::invalid_directory_response();
			}
			$data[ $slug ] = $entry;
		}
		return $data;
	}
}
