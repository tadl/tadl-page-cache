<?php

namespace TADL\PageCache;

require_once __DIR__ . '/cache-policy.php';
require_once __DIR__ . '/entry-metadata.php';

function contents_entry( string $path, int $now, ?array $metadata = null ): array {
	return array(
		'path'    => $path,
		'status'  => null === $metadata ? 'empty' : ( $metadata['expires'] <= $now ? 'expired' : 'cached' ),
		'mtime'   => $metadata['mtime'] ?? null,
		'expires' => $metadata['expires'] ?? null,
		'bytes'   => $metadata['file_size'] ?? null,
	);
}

function cache_contents( string $directory, array $state ): array {
	$now       = time();
	$all       = 'all' === ( $state['scope'] ?? 'selected' );
	$query     = true === ( $state['cache_query'] ?? false );
	$keyed     = uses_hashed_entries( $state );
	$paths     = configured_paths( $state );
	$path_rows = array();
	$contents  = array( 'cached' => 0, 'cached_variants' => 0, 'bytes' => 0, 'entries' => array() );
	if ( ! $all ) {
		foreach ( $paths as $path ) {
			if ( is_string( $path ) && valid_path( $path ) ) {
				$path_rows[ $path ]['base'] = contents_entry( $path, $now );
			}
		}
	}

	for ( $slot = 0; $slot < MAX_PATHS; ++$slot ) {
		$file = entry_path( $directory, $slot );
		if ( is_link( $file ) || ! is_file( $file ) ) {
			continue;
		}
		$contents['bytes'] += (int) @filesize( $file );
		$stream = @fopen( $file, 'rb' );
		if ( false === $stream ) {
			continue;
		}
		$metadata = read_entry_metadata( $stream );
		fclose( $stream );

		// A slot can still contain data from before a purge or a change to the path list.
		if ( null === $metadata || $state['generation'] !== $metadata['generation'] || null === replayable_headers( $metadata['headers'] ) ) {
			continue;
		}
		$key = $metadata['key'] ?? null;
		if ( ! $keyed ) {
			$path = $paths[ $slot ] ?? null;
			if ( null === $key && is_string( $path ) && isset( $path_rows[ $path ] ) ) {
				$path_rows[ $path ]['base'] = contents_entry( $path, $now, $metadata );
			}
			continue;
		}
		$path   = $metadata['path'] ?? null;
		$target = is_string( $path ) && valid_path( $path ) ? cache_request_target( $path, $state ) : null;
		if ( null === $target || ! is_string( $key ) || ! preg_match( '/\A[0-9a-f]{64}\z/', $key ) || ! in_array( $slot, cache_slots( $key ), true ) ) {
			continue;
		}
		$variant = true === ( $metadata['has_query'] ?? false );
		if ( $variant && $query && $target['key'] !== $key ) {
			$path_rows[ $path ]['variants'][ $key ] = contents_entry( $path, $now, $metadata ) + array( 'variant' => true );
		} elseif ( ! $variant && $target['key'] === $key ) {
			$path_rows[ $path ]['base'] = contents_entry( $path, $now, $metadata );
		}
	}
	if ( $all ) {
		ksort( $path_rows, SORT_STRING );
	}
	foreach ( $path_rows as $rows ) {
		if ( isset( $rows['base'] ) ) {
			$contents['entries'][] = $rows['base'];
			$contents['cached']   += (int) ( 'cached' === $rows['base']['status'] );
		}
		foreach ( $rows['variants'] ?? array() as $row ) {
			$contents['entries'][]        = $row;
			$contents['cached_variants'] += (int) ( 'cached' === $row['status'] );
		}
	}
	return $contents;
}

function render_contents( ?string $directory, ?array $state ): void {
	?>
	<h2><?php esc_html_e( 'Contents', 'tadl-page-cache' ); ?></h2>
	<?php
	if ( null === $directory || null === $state ) {
		?>
		<p><?php esc_html_e( 'Enable the page cache to see its contents.', 'tadl-page-cache' ); ?></p>
		<?php
		return;
	}
	$contents = cache_contents( $directory, $state );
	$statuses = array(
		'cached'  => __( 'Cached', 'tadl-page-cache' ),
		'expired' => __( 'Expired', 'tadl-page-cache' ),
		'empty'   => __( 'Not cached', 'tadl-page-cache' ),
	);
	$now         = time();
	$date_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
	$all         = 'all' === ( $state['scope'] ?? 'selected' );
	$seen_paths  = array();
	?>
	<p><?php
		printf(
			/* translators: 1: number of cached pages, 2: total file size. */
			esc_html( _n( '%1$s page cached. Cache files use %2$s.', '%1$s pages cached. Cache files use %2$s.', $contents['cached'], 'tadl-page-cache' ) ),
			esc_html( number_format_i18n( $contents['cached'] ) ),
			esc_html( size_format( $contents['bytes'], 1 ) )
		);
		if ( $contents['cached_variants'] > 0 ) {
			printf(
				/* translators: %s: number of fresh query variants. */
				' ' . esc_html( _n( '%s query variant cached.', '%s query variants cached.', $contents['cached_variants'], 'tadl-page-cache' ) ),
				esc_html( number_format_i18n( $contents['cached_variants'] ) )
			);
		}
	?></p>
	<?php if ( $contents['entries'] ) : ?>
		<?php if ( $all ) : ?>
			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<input type="hidden" name="action" value="tadl_page_cache">
				<input type="hidden" name="operation" value="exclude">
				<?php wp_nonce_field( 'tadl_page_cache' ); ?>
		<?php endif; ?>
		<div style="overflow-x: auto">
			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Path', 'tadl-page-cache' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'tadl-page-cache' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Age', 'tadl-page-cache' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Expires', 'tadl-page-cache' ); ?></th>
						<th scope="col"><?php esc_html_e( 'File size', 'tadl-page-cache' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Actions', 'tadl-page-cache' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $contents['entries'] as $entry ) :
					$path = $entry['path'];
					?>
					<tr>
						<th scope="row">
							<code style="overflow-wrap: anywhere"><?php echo esc_html( $path ); ?></code>
							<?php if ( ! empty( $entry['variant'] ) ) : ?>
								<br><span class="description"><?php esc_html_e( 'Query variant', 'tadl-page-cache' ); ?></span>
							<?php endif; ?>
						</th>
						<td><?php echo esc_html( $statuses[ $entry['status'] ] ); ?></td>
						<td><?php echo null === $entry['mtime'] ? '—' : esc_html( human_time_diff( min( $entry['mtime'], $now ), $now ) ); ?></td>
						<td>
							<?php if ( null === $entry['expires'] ) : ?>
								—
							<?php else : ?>
								<time datetime="<?php echo esc_attr( gmdate( DATE_W3C, $entry['expires'] ) ); ?>"><?php echo esc_html( wp_date( $date_format, $entry['expires'] ) ); ?></time>
							<?php endif; ?>
						</td>
						<td><?php echo null === $entry['bytes'] ? '—' : esc_html( size_format( $entry['bytes'], 1 ) ); ?></td>
						<td>
							<?php if ( empty( $entry['variant'] ) ) :
								$test_url = add_query_arg( array(
									'page'                      => 'tadl-page-cache',
									'tab'                       => 'tester',
									'tadl_page_cache_test_path' => $path,
								), admin_url( 'options-general.php' ) );
								/* translators: %s: page path. */
								$test_label = sprintf( __( 'Test %s', 'tadl-page-cache' ), $path );
								?>
								<a class="button button-small" href="<?php echo esc_url( $test_url ); ?>" aria-label="<?php echo esc_attr( $test_label ); ?>"><?php esc_html_e( 'Test', 'tadl-page-cache' ); ?></a>
							<?php endif; ?>
							<?php if ( $all && ! isset( $seen_paths[ $path ] ) ) :
								$seen_paths[ $path ] = true;
								/* translators: %s: page path. */
								$exclude_label = sprintf( __( 'Do not cache %s', 'tadl-page-cache' ), $path );
								?>
								<button type="submit" class="button button-small" name="exclude_path" value="<?php echo esc_attr( $path ); ?>" aria-label="<?php echo esc_attr( $exclude_label ); ?>"><?php esc_html_e( 'Do not cache', 'tadl-page-cache' ); ?></button>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php if ( $all ) : ?>
			</form>
		<?php endif; ?>
	<?php endif; ?>
	<?php
}
