<?php

namespace TADL\PageCache;

add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\enqueue_page_picker' );

function enqueue_page_picker( string $hook ): void {
	if ( 'settings_page_' . SETTINGS_SLUG !== $hook || 'settings' !== settings_tab() ) {
		return;
	}
	$plugin  = dirname( __DIR__ ) . '/tadl-page-cache.php';
	$version = '0.4.0';
	wp_enqueue_style( 'tadl-page-cache-picker', plugins_url( 'assets/page-picker.css', $plugin ), array(), $version );
	wp_enqueue_script( 'tadl-page-cache-picker', plugins_url( 'assets/page-picker.js', $plugin ), array(), $version, true );
	wp_localize_script( 'tadl-page-cache-picker', 'tadlPageCachePicker', array(
		'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
		'nonce'         => wp_create_nonce( 'tadl_page_cache_search_pages' ),
		'limit'         => MAX_PATHS,
		'add'           => __( 'Add', 'tadl-page-cache' ),
		'added'         => __( 'Added', 'tadl-page-cache' ),
		'exclude'       => __( 'Exclude', 'tadl-page-cache' ),
		'excluded'      => __( 'Excluded', 'tadl-page-cache' ),
		'remove'        => __( 'Remove', 'tadl-page-cache' ),
		/* translators: %s: title of the page to add. */
		'addPage'       => __( 'Add %s', 'tadl-page-cache' ),
		/* translators: %s: title of the page to exclude from caching. */
		'excludePage'   => __( 'Exclude %s', 'tadl-page-cache' ),
		/* translators: %s: title of a page already in the path list. */
		'addedPage'     => __( '%s is already listed', 'tadl-page-cache' ),
		/* translators: %s: path to remove from the list. */
		'removePath'    => __( 'Remove %s', 'tadl-page-cache' ),
		'loading'       => __( 'Searching…', 'tadl-page-cache' ),
		'minimumSearch' => __( 'Enter at least two characters to search.', 'tadl-page-cache' ),
		'noResults'     => __( 'No matching published pages with cacheable paths.', 'tadl-page-cache' ),
		'searchError'   => __( 'Search is unavailable. Try again or add an exact path.', 'tadl-page-cache' ),
		'invalidPath'   => __( 'Enter an exact public path on this site, such as /about/. Use the path as it appears in the page URL.', 'tadl-page-cache' ),
		'duplicatePath' => __( 'This path is already listed.', 'tadl-page-cache' ),
		/* translators: %d: maximum number of paths in the list. */
		'full'          => sprintf( __( 'You can list up to %d paths. Remove a path to add another.', 'tadl-page-cache' ), MAX_PATHS ),
		'empty'         => __( 'Select a path to save these settings.', 'tadl-page-cache' ),
		'pending'       => __( 'Save your changes to apply these paths.', 'tadl-page-cache' ),
	) );
}

function render_page_picker( array $paths, string $homepage, bool $exclusions = false ): void {
	$prefix = $exclusions ? 'tadl-page-cache-exclusions' : 'tadl-page-cache';
	$search = $prefix . '-search';
	$help   = $prefix . '-picker-help';
	$exact  = $prefix . '-exact';
	$list   = $prefix . '-listed';
	$field  = $exclusions ? 'excluded' : 'paths';
	$manual = $prefix . '-manual';
	?>
	<div id="<?php echo esc_attr( $prefix . '-picker' ); ?>" class="tadl-page-cache-picker" data-homepage="<?php echo esc_attr( $homepage ); ?>">
		<div class="tadl-page-picker-row" data-picker-controls hidden>
			<div class="tadl-page-picker-search">
				<label for="<?php echo esc_attr( $search ); ?>"><?php esc_html_e( 'Search pages', 'tadl-page-cache' ); ?></label>
				<input type="search" id="<?php echo esc_attr( $search ); ?>" data-cache-search class="regular-text" autocomplete="off" maxlength="120" placeholder="<?php esc_attr_e( 'Page title or slug', 'tadl-page-cache' ); ?>" aria-describedby="<?php echo esc_attr( $help ); ?>">
			</div>
			<button type="button" class="button" data-add-homepage><?php echo $exclusions ? esc_html__( 'Exclude homepage', 'tadl-page-cache' ) : esc_html__( 'Add homepage', 'tadl-page-cache' ); ?></button>
		</div>
		<p class="description" id="<?php echo esc_attr( $help ); ?>"><?php echo $exclusions ? esc_html__( 'Leave this list empty to cache every eligible page.', 'tadl-page-cache' ) : esc_html__( 'Choose pages that show the same content to all signed-out visitors.', 'tadl-page-cache' ); ?></p>
		<p class="description tadl-page-picker-status" data-search-status role="status"></p>
		<ul class="tadl-page-picker-list" data-search-results aria-label="<?php esc_attr_e( 'Matching pages', 'tadl-page-cache' ); ?>" hidden></ul>
		<details class="tadl-page-picker-manual" data-exact-path hidden>
			<summary><?php echo $exclusions ? esc_html__( 'Exclude exact path', 'tadl-page-cache' ) : esc_html__( 'Add exact path', 'tadl-page-cache' ); ?></summary>
			<div class="tadl-page-picker-row">
				<div class="tadl-page-picker-search">
					<label for="<?php echo esc_attr( $exact ); ?>"><?php esc_html_e( 'Exact URL path', 'tadl-page-cache' ); ?></label>
					<input type="text" id="<?php echo esc_attr( $exact ); ?>" data-cache-exact class="regular-text code" autocomplete="off" spellcheck="false" maxlength="512" placeholder="/events/">
				</div>
				<button type="button" class="button" data-add-path><?php echo $exclusions ? esc_html__( 'Exclude path', 'tadl-page-cache' ) : esc_html__( 'Add path', 'tadl-page-cache' ); ?></button>
			</div>
		</details>
		<p id="<?php echo esc_attr( $list ); ?>" data-listed-heading <?php if ( ! $paths ) : ?>hidden<?php endif; ?>><strong><?php echo $exclusions ? esc_html__( 'Current exclusions', 'tadl-page-cache' ) : esc_html__( 'Selected paths', 'tadl-page-cache' ); ?></strong></p>
		<p class="description tadl-page-picker-status" data-selection-status role="status"></p>
		<ul class="tadl-page-picker-list" data-selected-paths aria-labelledby="<?php echo esc_attr( $list ); ?>" <?php if ( ! $paths ) : ?>hidden<?php endif; ?>>
			<?php foreach ( $paths as $path ) : ?>
				<li data-path="<?php echo esc_attr( $path ); ?>">
					<code><?php echo esc_html( $path ); ?></code>
				</li>
			<?php endforeach; ?>
		</ul>
		<input type="hidden" data-serialized-paths name="<?php echo esc_attr( $field ); ?>" value="<?php echo esc_attr( implode( "\n", $paths ) ); ?>">
		<noscript>
			<label for="<?php echo esc_attr( $manual ); ?>"><?php esc_html_e( 'Edit paths, one per line', 'tadl-page-cache' ); ?></label>
			<textarea id="<?php echo esc_attr( $manual ); ?>" name="<?php echo esc_attr( $field ); ?>" rows="3" class="large-text code"><?php echo esc_textarea( implode( "\n", $paths ) ); ?></textarea>
		</noscript>
	</div>
	<?php
}
