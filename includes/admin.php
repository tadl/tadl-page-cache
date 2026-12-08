<?php

namespace TADL\PageCache;

require_once __DIR__ . '/contents.php';
require_once __DIR__ . '/tester-admin.php';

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

function settings_from_input( string $paths, string $seconds ): ?array {
	$home = site_url_parts();
	if ( null === $home || ! preg_match( '/\A[0-9]{2,3}\z/', $seconds ) || strlen( $paths ) > MAX_SETTINGS ) {
		return null;
	}
	$root = rtrim( $home['path'] ?? '', '/' );
	$list = array_values( array_unique( array_filter( array_map( 'trim', preg_split( '/\R/', $paths ) ) ) ) );
	$ttl  = (int) $seconds;
	if ( $ttl < 15 || $ttl > MAX_TTL || ! $list || count( $list ) > MAX_PATHS ) {
		return null;
	}
	foreach ( $list as $path ) {
		if ( ! public_path( $path ) || ( '' !== $root && 0 !== strpos( $path, $root . '/' ) ) ) {
			return null;
		}
	}
	$origin = strtolower( $home['scheme'] . '://' . $home['host'] );
	if ( isset( $home['port'] ) ) {
		$origin .= ':' . $home['port'];
	}
	return array( 'origin' => $origin, 'paths' => $list, 'ttl' => $ttl );
}

function enable( array $state ): bool {
	if ( ! WP_CACHE || is_multisite() || ( defined( 'TADL_PAGE_CACHE_DISABLED' ) && TADL_PAGE_CACHE_DISABLED ) ) {
		return false;
	}
	$directory = cache_directory( true );
	if ( null === $directory ) {
		return false;
	}
	return lock_cache( $directory, static function () use ( $directory, $state ): bool {
		$installed = owns_drop_in();
		if ( ! install_drop_in() ) {
			return false;
		}
		if ( save_state( $directory, $state ) ) {
			return true;
		}
		if ( ! $installed ) {
			remove_drop_in();
		}
		return false;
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

function settings_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$directory = cache_directory();
	$state     = null === $directory ? null : read_state( $directory );
	$active    = owns_drop_in() && null !== $state;
	$home      = site_url_parts();
	$default   = rtrim( $home['path'] ?? '', '/' ) . '/';
	$notice    = isset( $_GET['cache_status'] ) && is_string( $_GET['cache_status'] ) ? sanitize_key( wp_unslash( $_GET['cache_status'] ) ) : '';
	$messages  = array(
		'saved'   => __( 'Page cache enabled and settings saved.', 'tadl-page-cache' ),
		'purged'  => __( 'Page cache cleared.', 'tadl-page-cache' ),
		'off'     => __( 'Page cache disabled.', 'tadl-page-cache' ),
		'invalid' => __( 'Use 15–300 seconds and up to 64 exact URL paths on this site.', 'tadl-page-cache' ),
		'error'   => __( 'The cache settings could not be changed. Check the configuration and file permissions.', 'tadl-page-cache' ),
	);
	$blocked   = ! WP_CACHE || is_multisite() || ( defined( 'TADL_PAGE_CACHE_DISABLED' ) && TADL_PAGE_CACHE_DISABLED ) ||
		( ( file_exists( drop_in_path() ) || is_link( drop_in_path() ) ) && ! owns_drop_in() ) || ! defined( 'TADL_PAGE_CACHE_DIR' );
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'TADL Page Cache', 'tadl-page-cache' ); ?></h1>
		<?php if ( isset( $messages[ $notice ] ) ) : ?>
			<div class="notice <?php echo in_array( $notice, array( 'error', 'invalid' ), true ) ? 'notice-error' : 'notice-success'; ?>"><p><?php echo esc_html( $messages[ $notice ] ); ?></p></div>
		<?php endif; ?>
		<?php if ( $blocked ) : ?>
			<p><?php esc_html_e( 'Page caching is unavailable. Check WP_CACHE, TADL_PAGE_CACHE_DIR, the emergency bypass, and the active advanced-cache.php drop-in.', 'tadl-page-cache' ); ?></p>
		<?php else : ?>
			<p><?php echo $active ? esc_html__( 'Page caching is enabled.', 'tadl-page-cache' ) : esc_html__( 'Page caching is disabled.', 'tadl-page-cache' ); ?></p>
		<?php endif; ?>
		<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
			<input type="hidden" name="action" value="tadl_page_cache">
			<?php wp_nonce_field( 'tadl_page_cache' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="tadl-page-cache-paths"><?php esc_html_e( 'Public paths', 'tadl-page-cache' ); ?></label></th>
					<td>
						<textarea name="paths" rows="8" class="large-text code" id="tadl-page-cache-paths" aria-describedby="tadl-page-cache-paths-help"><?php echo esc_textarea( implode( "\n", $state['paths'] ?? array( $default ) ) ); ?></textarea>
						<p class="description" id="tadl-page-cache-paths-help"><?php esc_html_e( 'Enter one exact URL path per line. Only include pages that show the same content to all signed-out visitors. Use the canonical trailing slash.', 'tadl-page-cache' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="tadl-page-cache-ttl"><?php esc_html_e( 'Lifetime in seconds', 'tadl-page-cache' ); ?></label></th>
					<td><input type="number" name="ttl" min="15" max="300" id="tadl-page-cache-ttl" value="<?php echo esc_attr( $state['ttl'] ?? DEFAULT_TTL ); ?>"></td>
				</tr>
			</table>
			<p class="submit">
				<button class="button button-primary" name="operation" value="save" <?php disabled( $blocked ); ?>><?php echo $active ? esc_html__( 'Save changes', 'tadl-page-cache' ) : esc_html__( 'Enable page cache', 'tadl-page-cache' ); ?></button>
				<?php if ( $active ) : ?>
					<button class="button" name="operation" value="purge"><?php esc_html_e( 'Clear cache', 'tadl-page-cache' ); ?></button>
					<button class="button" name="operation" value="disable"><?php esc_html_e( 'Disable page cache', 'tadl-page-cache' ); ?></button>
				<?php endif; ?>
			</p>
		</form>
		<?php render_cache_tester( $default ); ?>
		<?php render_contents( $directory, $active && ! $blocked ? $state : null ); ?>
	</div>
	<?php
}

function handle_settings(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You cannot manage the page cache.', 'tadl-page-cache' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'tadl_page_cache' );
	$operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? wp_unslash( $_POST['operation'] ) : '';
	$notice    = 'error';
	switch ( $operation ) {
		case 'save':
			$paths = isset( $_POST['paths'] ) && is_string( $_POST['paths'] ) ? wp_unslash( $_POST['paths'] ) : '';
			$ttl   = isset( $_POST['ttl'] ) && is_string( $_POST['ttl'] ) ? wp_unslash( $_POST['ttl'] ) : '';
			$state = settings_from_input( $paths, $ttl );
			if ( null === $state ) {
				$notice = 'invalid';
			} elseif ( enable( $state ) ) {
				$notice = 'saved';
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
	wp_safe_redirect( add_query_arg( array( 'page' => SETTINGS_SLUG, 'cache_status' => $notice ), admin_url( 'options-general.php' ) ) );
	exit;
}
