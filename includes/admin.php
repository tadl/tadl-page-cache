<?php

namespace TADL\PageCache;

require_once __DIR__ . '/cache-policy.php';
require_once __DIR__ . '/contents.php';
require_once __DIR__ . '/page-picker.php';
require_once __DIR__ . '/page-search.php';
require_once __DIR__ . '/tester-admin.php';
require_once __DIR__ . '/wp-config.php';

const SETTINGS_SLUG = 'tadl-page-cache';

add_action( 'admin_bar_menu', __NAMESPACE__ . '\\add_toolbar_button', 90 );
add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\enqueue_toolbar_styles' );
add_action( 'wp_enqueue_scripts', __NAMESPACE__ . '\\enqueue_toolbar_styles' );

function drop_in_path(): string {
	return WP_CONTENT_DIR . '/advanced-cache.php';
}

function owns_drop_in(): bool {
	$file = drop_in_path();
	return ! is_link( $file ) && is_file( $file ) &&
		@file_get_contents( $file, false, null, 0, 4096 ) === file_get_contents( __DIR__ . '/advanced-cache.php' );
}

function install_drop_in(): bool {
	$target = drop_in_path();
	if ( is_link( $target ) || file_exists( $target ) ) {
		return owns_drop_in();
	}
	$runtime = WP_PLUGIN_DIR . '/tadl-page-cache/includes/runtime.php';
	if ( realpath( $runtime ) !== realpath( __DIR__ . '/runtime.php' ) ) {
		return false;
	}
	$source = file_get_contents( __DIR__ . '/advanced-cache.php' );
	$staged = @tempnam( WP_CONTENT_DIR, '.tadl-page-cache-' );
	if ( false === $source || false === $staged ) {
		return false;
	}
	try {
		// A hard link publishes the complete file only if no other drop-in owns this path.
		return strlen( $source ) === @file_put_contents( $staged, $source ) &&
			@chmod( $staged, 0644 ) && @link( $staged, $target );
	} finally {
		@unlink( $staged );
	}
}

function remove_drop_in(): bool {
	return ! owns_drop_in() || @unlink( drop_in_path() );
}

function disable(): bool {
	$directory = cache_directory();
	if ( null === $directory ) {
		return remove_drop_in();
	}
	$disabled = lock_cache( $directory, static function () use ( $directory ): bool {
		$disabled = ! is_file( $directory . '/settings.json' ) || @unlink( $directory . '/settings.json' );
		if ( $disabled ) {
			@unlink( $directory . '/settings.json.tmp' );
			for ( $slot = 0; $slot < MAX_PATHS; ++$slot ) {
				@unlink( entry_path( $directory, $slot ) );
				@unlink( entry_path( $directory, $slot ) . '.tmp' );
			}
		}
		return remove_drop_in() && $disabled;
	} );
	if ( ! $disabled ) {
		remove_drop_in();
	}
	return $disabled;
}

function site_url_parts(): ?array {
	$home = wp_parse_url( get_option( 'home' ) );
	if ( ! is_array( $home ) || ! isset( $home['scheme'], $home['host'] ) ||
		! in_array( $home['scheme'], array( 'http', 'https' ), true ) || isset( $home['user'] ) ||
		isset( $home['pass'] ) || isset( $home['query'] ) || isset( $home['fragment'] ) ) {
		return null;
	}
	return $home;
}

function settings_from_input( string $paths, string $seconds, string $scope = 'selected', string $excluded = '', string $bypass_query = '1', string $query_names = '' ): ?array {
	$home = site_url_parts();
	if ( null === $home || ! preg_match( '/\A[0-9]{2,3}\z/', $seconds ) ||
		! in_array( $scope, array( 'all', 'selected' ), true ) || ! in_array( $bypass_query, array( '0', '1' ), true ) ) {
		return null;
	}
	$root = rtrim( $home['path'] ?? '', '/' ) . '/';
	if ( ! valid_path( $root ) ) {
		return null;
	}
	$selected = settings_path_list( $paths, $root );
	$excluded = settings_path_list( $excluded, $root );
	$ttl      = (int) $seconds;
	if ( $ttl < 15 || $ttl > MAX_TTL || null === $selected || null === $excluded || ( 'selected' === $scope && ! $selected ) ) {
		return null;
	}
	$cache_query = '0' === $bypass_query;
	$names       = array();
	if ( $cache_query ) {
		if ( strlen( $query_names ) > 1024 ) {
			return null;
		}
		$names = array_values( array_unique( preg_split( '/[\s,]+/', $query_names, -1, PREG_SPLIT_NO_EMPTY ) ) );
		if ( ! $names || count( $names ) > MAX_QUERY_NAMES || count( array_filter( $names, __NAMESPACE__ . '\\public_query_name' ) ) !== count( $names ) ) {
			return null;
		}
	}
	$origin = strtolower( $home['scheme'] . '://' . $home['host'] );
	if ( isset( $home['port'] ) ) {
		$origin .= ':' . $home['port'];
	}
	return array(
		'origin'      => $origin,
		'root'        => $root,
		'scope'       => $scope,
		'paths'       => $selected,
		'excluded'    => $excluded,
		'cache_query' => $cache_query,
		'query_names' => $names,
		'ttl'         => $ttl,
	);
}

function settings_path_list( string $paths, string $root ): ?array {
	if ( strlen( $paths ) > MAX_SETTINGS ) {
		return null;
	}
	$list = array_values( array_unique( array_filter( array_map( 'trim', preg_split( '/\R/', $paths ) ), 'strlen' ) ) );
	if ( count( $list ) > MAX_PATHS ) {
		return null;
	}
	foreach ( $list as $path ) {
		if ( ! public_path( $path ) || 0 !== strpos( $path, $root ) ) {
			return null;
		}
	}
	return $list;
}

function enable( array $state, ?string &$failure = null ): bool {
	$failure = 'error';
	if ( is_multisite() || ( defined( 'TADL_PAGE_CACHE_DISABLED' ) && TADL_PAGE_CACHE_DISABLED ) ) {
		return false;
	}
	$needs_config = ! WP_CACHE;
	if ( $needs_config && 'editable' !== wp_cache_config_status() ) {
		$failure = 'config';
		return false;
	}
	$directory = cache_directory( true );
	if ( null === $directory ) {
		return false;
	}
	return lock_cache( $directory, static function () use ( $directory, $state, $needs_config, &$failure ): bool {
		$file     = $directory . '/settings.json';
		$previous = null;
		if ( $needs_config && ( file_exists( $file ) || is_link( $file ) ) ) {
			$previous = ! is_link( $file ) && is_file( $file ) ? @file_get_contents( $file, false, null, 0, MAX_SETTINGS + 1 ) : false;
			if ( false === $previous || strlen( $previous ) > MAX_SETTINGS ) {
				return false;
			}
		}
		$installed = owns_drop_in();
		if ( ! install_drop_in() ) {
			return false;
		}
		$saved = save_state( $directory, $state );
		if ( $saved && $needs_config && ! ensure_wp_cache( $directory ) ) {
			// Publish wp-config.php last, so a failed edit can leave all saved options as they were.
			$restored = null === $previous ? @unlink( $file ) : replace_file( $file, $previous );
			$failure  = $restored ? 'config' : 'error';
			$saved    = false;
		}
		if ( ! $saved && ! $installed ) {
			remove_drop_in();
		}
		return $saved;
	} );
}

function toolbar_available(): bool {
	if ( ! is_admin_bar_showing() || ! current_user_can( 'manage_options' ) || ! WP_CACHE || is_multisite() ||
		( defined( 'TADL_PAGE_CACHE_DISABLED' ) && TADL_PAGE_CACHE_DISABLED ) || ! owns_drop_in() ) {
		return false;
	}
	$directory = cache_directory();
	return null !== $directory && null !== read_state( $directory );
}

function add_toolbar_button( \WP_Admin_Bar $toolbar ): void {
	if ( ! toolbar_available() ) {
		return;
	}
	$status = isset( $_GET['tadl_page_cache_status'] ) && is_string( $_GET['tadl_page_cache_status'] ) ? wp_unslash( $_GET['tadl_page_cache_status'] ) : '';
	$messages = array(
		'purged' => __( 'Page cache cleared.', 'tadl-page-cache' ),
		'error'  => __( 'Page cache could not be cleared.', 'tadl-page-cache' ),
	);
	$icons = array( 'purged' => 'dashicons-yes-alt', 'error' => 'dashicons-warning' );
	ob_start();
	?>
	<form class="tadl-page-cache-toolbar" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="tadl_page_cache">
		<input type="hidden" name="operation" value="toolbar_purge">
		<?php wp_nonce_field( 'tadl_page_cache' ); ?>
		<button type="submit">
			<span class="dashicons <?php echo esc_attr( $icons[ $status ] ?? 'dashicons-update' ); ?>" aria-hidden="true"></span>
			<span class="tadl-page-cache-toolbar-label"><?php esc_html_e( 'Clear Page Cache', 'tadl-page-cache' ); ?></span>
		</button>
		<?php if ( isset( $messages[ $status ] ) ) : ?>
			<span class="tadl-page-cache-toolbar-status" role="status"><?php echo esc_html( $messages[ $status ] ); ?></span>
		<?php endif; ?>
	</form>
	<?php
	$toolbar->add_node( array(
		'id'    => 'tadl-clear-page-cache',
		'title' => ob_get_clean(),
		'meta'  => array( 'tabindex' => -1 ),
	) );
}

function enqueue_toolbar_styles(): void {
	if ( ! toolbar_available() ) {
		return;
	}
	wp_add_inline_style( 'admin-bar', <<<'CSS'
#wpadminbar #wp-admin-bar-tadl-clear-page-cache > .ab-item {
	padding: 0;
}
#wpadminbar .tadl-page-cache-toolbar,
#wpadminbar .tadl-page-cache-toolbar button {
	display: flex;
	align-items: center;
	height: 100%;
	margin: 0;
}
#wpadminbar .tadl-page-cache-toolbar button {
	gap: 4px;
	padding: 0 8px;
	border: 0;
	background: transparent;
	box-shadow: none;
	color: inherit;
	cursor: pointer;
}
#wpadminbar .tadl-page-cache-toolbar button:focus-visible {
	outline: 2px solid currentColor;
	outline-offset: -2px;
}
#wpadminbar .tadl-page-cache-toolbar .dashicons {
	width: 20px;
	height: 20px;
	font: 20px/1 dashicons;
}
#wpadminbar .tadl-page-cache-toolbar-status {
	padding-inline-end: 8px;
	white-space: nowrap;
}
@media screen and (max-width: 782px) {
	#wpadminbar li#wp-admin-bar-tadl-clear-page-cache {
		display: block;
	}
	#wpadminbar .tadl-page-cache-toolbar button {
		justify-content: center;
		min-width: 44px;
	}
	#wpadminbar .tadl-page-cache-toolbar-label,
	#wpadminbar .tadl-page-cache-toolbar-status {
		position: absolute;
		width: 1px;
		height: 1px;
		padding: 0;
		overflow: hidden;
		clip-path: inset(50%);
	}
}
CSS
	);
}

function settings_tab(): string {
	$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? wp_unslash( $_GET['tab'] ) : '';
	return in_array( $tab, array( 'contents', 'tester' ), true ) ? $tab : 'settings';
}

function settings_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$directory = cache_directory();
	$state     = null === $directory ? null : read_state( $directory );
	$configured = owns_drop_in() && null !== $state;
	$home      = site_url_parts();
	$default   = rtrim( $home['path'] ?? '', '/' ) . '/';
	$tab       = settings_tab();
	$tabs      = array(
		'settings' => __( 'Settings', 'tadl-page-cache' ),
		'contents' => __( 'Contents', 'tadl-page-cache' ),
		'tester'   => __( 'Cache tester', 'tadl-page-cache' ),
	);
	$notice    = isset( $_GET['cache_status'] ) && is_string( $_GET['cache_status'] ) ? sanitize_key( wp_unslash( $_GET['cache_status'] ) ) : '';
	$blocked   = is_multisite() || ( defined( 'TADL_PAGE_CACHE_DISABLED' ) && TADL_PAGE_CACHE_DISABLED ) ||
		( ( file_exists( drop_in_path() ) || is_link( drop_in_path() ) ) && ! owns_drop_in() ) || ! defined( 'TADL_PAGE_CACHE_DIR' );
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'TADL Page Cache', 'tadl-page-cache' ); ?></h1>
		<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Page cache sections', 'tadl-page-cache' ); ?>">
			<?php foreach ( $tabs as $name => $label ) : ?>
				<?php
				$args = array( 'page' => SETTINGS_SLUG );
				if ( 'settings' !== $name ) {
					$args['tab'] = $name;
				}
				$url = add_query_arg( $args, admin_url( 'options-general.php' ) );
				?>
				<a href="<?php echo esc_url( $url ); ?>" class="nav-tab<?php echo $tab === $name ? ' nav-tab-active' : ''; ?>" <?php if ( $tab === $name ) : ?>aria-current="page"<?php endif; ?>><?php echo esc_html( $label ); ?></a>
			<?php endforeach; ?>
		</nav>
		<?php render_settings_notice( $notice ); ?>
		<?php if ( 'contents' === $tab ) : ?>
			<?php render_contents( $directory, WP_CACHE && $configured && ! $blocked ? $state : null ); ?>
		<?php elseif ( 'tester' === $tab ) : ?>
			<?php render_cache_tester( $default ); ?>
		<?php else : ?>
			<?php render_cache_settings( $state, $default, $configured, $blocked ); ?>
		<?php endif; ?>
	</div>
	<?php
}

function render_settings_notice( string $notice ): void {
	$messages = array(
		'saved'           => __( 'Page cache enabled and settings saved.', 'tadl-page-cache' ),
		'purged'          => __( 'Page cache cleared.', 'tadl-page-cache' ),
		'off'             => __( 'Page cache disabled.', 'tadl-page-cache' ),
		'invalid'         => __( 'Check your cache settings. Use a lifetime of 15–300 seconds, exact paths on this site, and approved public parameter names if query caching is enabled.', 'tadl-page-cache' ),
		'error'           => __( 'The cache settings could not be changed. Check the configuration and file permissions.', 'tadl-page-cache' ),
		'config'          => __( 'WordPress could not enable WP_CACHE automatically. Check wp-config.php or ask your host to enable it.', 'tadl-page-cache' ),
		'excluded'        => __( 'The selected path now bypasses the page cache. The other cached entries are still available.', 'tadl-page-cache' ),
		'exclusion_limit' => __( 'The exclusion list is full. Remove an exclusion in Settings before adding another.', 'tadl-page-cache' ),
		'exclude_error'   => __( 'The path could not be excluded. Check that the cache is enabled and the path is listed in Contents.', 'tadl-page-cache' ),
	);
	if ( ! isset( $messages[ $notice ] ) ) {
		return;
	}
	$path = isset( $_GET['excluded_path'] ) && is_string( $_GET['excluded_path'] ) ? wp_unslash( $_GET['excluded_path'] ) : '';
	if ( 'excluded' === $notice && public_path( $path ) ) {
		/* translators: %s: excluded URL path. */
		$messages['excluded'] = sprintf( __( '%s now bypasses the page cache. The other cached entries are still available.', 'tadl-page-cache' ), $path );
	}
	$class = in_array( $notice, array( 'error', 'config', 'invalid', 'exclusion_limit', 'exclude_error' ), true ) ? 'notice-error' : 'notice-success';
	?>
	<div class="notice <?php echo esc_attr( $class ); ?>"><p><?php echo esc_html( $messages[ $notice ] ); ?></p></div>
	<?php
}

function render_cache_settings( ?array $state, string $default, bool $configured, bool $blocked ): void {
	$scope  = $state['scope'] ?? ( null === $state ? 'all' : 'selected' );
	$bypass = empty( $state['cache_query'] );
	$active = WP_CACHE && $configured;
	$config = $blocked ? '' : wp_cache_config_status();
	$label  = __( 'Enable page cache', 'tadl-page-cache' );
	if ( $active ) {
		$label = __( 'Save changes', 'tadl-page-cache' );
	} elseif ( 'editable' === $config && null !== $state ) {
		$label = __( 'Restore page cache', 'tadl-page-cache' );
	}
	?>
	<?php if ( $blocked ) : ?>
		<p><?php esc_html_e( 'Page caching is unavailable. Check TADL_PAGE_CACHE_DIR, the emergency bypass, and the active advanced-cache.php drop-in.', 'tadl-page-cache' ); ?></p>
	<?php elseif ( 'manual' === $config ) : ?>
		<p><?php esc_html_e( 'Set WP_CACHE to true in wp-config.php before enabling the page cache. WordPress could not safely update the file automatically.', 'tadl-page-cache' ); ?></p>
	<?php elseif ( 'editable' === $config ) : ?>
		<p><?php esc_html_e( 'Enabling the page cache will add the missing WP_CACHE setting to wp-config.php.', 'tadl-page-cache' ); ?></p>
	<?php else : ?>
		<p><?php echo $active ? esc_html__( 'Page caching is enabled.', 'tadl-page-cache' ) : esc_html__( 'Page caching is disabled.', 'tadl-page-cache' ); ?></p>
	<?php endif; ?>
	<form id="tadl-page-cache-settings" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
		<input type="hidden" name="action" value="tadl_page_cache">
		<?php wp_nonce_field( 'tadl_page_cache' ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row" id="tadl-page-cache-coverage"><?php esc_html_e( 'Cache coverage', 'tadl-page-cache' ); ?></th>
				<td>
					<fieldset aria-labelledby="tadl-page-cache-coverage">
						<label><input type="radio" name="scope" value="all" <?php checked( $scope, 'all' ); ?>> <?php esc_html_e( 'All public pages', 'tadl-page-cache' ); ?></label><br>
						<label><input type="radio" name="scope" value="selected" <?php checked( $scope, 'selected' ); ?>> <?php esc_html_e( 'Selected pages', 'tadl-page-cache' ); ?></label>
					</fieldset>
					<p class="description"><?php esc_html_e( 'After saving, eligible pages are cached as signed-out visitors request them.', 'tadl-page-cache' ); ?></p>
				</td>
			</tr>
			<tr data-cache-scope="selected">
				<th scope="row"><?php esc_html_e( 'Public paths', 'tadl-page-cache' ); ?></th>
				<td>
					<?php render_page_picker( null === $state ? array( $default ) : configured_paths( $state ), $default ); ?>
				</td>
			</tr>
			<tr data-cache-scope="all">
				<th scope="row"><?php esc_html_e( 'Excluded paths', 'tadl-page-cache' ); ?></th>
				<td>
					<?php render_page_picker( $state['excluded'] ?? array(), $default, true ); ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Query strings', 'tadl-page-cache' ); ?></th>
				<td>
					<input type="hidden" name="bypass_query" value="0">
					<label><input type="checkbox" name="bypass_query" value="1" <?php checked( $bypass ); ?>> <?php esc_html_e( 'Bypass URLs with GET parameters', 'tadl-page-cache' ); ?></label>
				</td>
			</tr>
			<tr data-cache-query-names>
				<th scope="row"><label for="tadl-page-cache-query-names"><?php esc_html_e( 'Approved GET parameters', 'tadl-page-cache' ); ?></label></th>
				<td>
					<input type="text" name="query_names" id="tadl-page-cache-query-names" class="regular-text code" maxlength="1024" value="<?php echo esc_attr( implode( ', ', $state['query_names'] ?? array() ) ); ?>" autocomplete="off" spellcheck="false" aria-describedby="tadl-page-cache-query-help">
					<p class="description" id="tadl-page-cache-query-help"><?php esc_html_e( 'When GET parameter bypass is off, enter public parameter names separated by commas. Each full URL gets its own cache entry. URLs with any other parameter stay dynamic.', 'tadl-page-cache' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="tadl-page-cache-ttl"><?php esc_html_e( 'Lifetime in seconds', 'tadl-page-cache' ); ?></label></th>
				<td><input type="number" name="ttl" min="15" max="300" id="tadl-page-cache-ttl" value="<?php echo esc_attr( $state['ttl'] ?? DEFAULT_TTL ); ?>"></td>
			</tr>
		</table>
		<p class="submit">
			<button class="button button-primary" name="operation" value="save" <?php disabled( $blocked || 'manual' === $config ); ?>><?php echo esc_html( $label ); ?></button>
			<?php if ( $configured ) : ?>
				<button class="button" name="operation" value="purge" formnovalidate><?php esc_html_e( 'Clear cache', 'tadl-page-cache' ); ?></button>
				<button class="button" name="operation" value="disable" formnovalidate><?php esc_html_e( 'Disable page cache', 'tadl-page-cache' ); ?></button>
			<?php endif; ?>
		</p>
	</form>
	<?php
}

function handle_settings(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You cannot manage the page cache.', 'tadl-page-cache' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'tadl_page_cache' );
	$operation = posted_setting( 'operation' );
	$notice    = 'error';
	$args      = array( 'page' => SETTINGS_SLUG );
	switch ( $operation ) {
		case 'save':
			$state = settings_from_input(
				posted_setting( 'paths' ),
				posted_setting( 'ttl' ),
				posted_setting( 'scope', 'selected' ),
				posted_setting( 'excluded' ),
				posted_setting( 'bypass_query', '1' ),
				posted_setting( 'query_names' )
			);
			if ( null === $state ) {
				$notice = 'invalid';
			} else {
				// Keep a legacy store still in OPcache from writing a positional list for hashed entries.
				if ( uses_hashed_entries( $state ) ) {
					$state['selected_paths'] = $state['paths'];
					unset( $state['paths'] );
				}
				$notice = enable( $state, $failure ) ? 'saved' : $failure;
			}
			break;
		case 'exclude':
			$path        = posted_setting( 'exclude_path' );
			$notice      = function_exists( __NAMESPACE__ . '\\exclude_cached_path' ) ? exclude_cached_path( $path ) : 'error';
			$args['tab'] = 'contents';
			if ( 'excluded' === $notice ) {
				$args['excluded_path'] = rawurlencode( $path );
			} elseif ( 'error' === $notice ) {
				$notice = 'exclude_error';
			}
			break;
		case 'toolbar_purge':
		case 'purge':
			$notice = purge() ? 'purged' : 'error';
			break;
		case 'disable':
			$notice = disable() ? 'off' : 'error';
			break;
	}
	$referer = 'toolbar_purge' === $operation ? wp_get_referer() : false;
	if ( $referer ) {
		wp_safe_redirect( add_query_arg( 'tadl_page_cache_status', $notice, $referer ), 303 );
		exit;
	}
	$args['cache_status'] = $notice;
	wp_safe_redirect( add_query_arg( $args, admin_url( 'options-general.php' ) ), 303 );
	exit;
}

function posted_setting( string $name, string $default = '' ): string {
	$value = $_POST[ $name ] ?? $default;
	return is_string( $value ) ? wp_unslash( $value ) : '';
}
