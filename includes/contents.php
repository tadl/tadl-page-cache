<?php

namespace TADL\PageCache;

require_once __DIR__ . '/entry-metadata.php';

function cache_contents( string $directory, array $state ): array {
	$now      = time();
	$contents = array( 'cached' => 0, 'bytes' => 0, 'entries' => array() );

	for ( $slot = 0; $slot < MAX_PATHS; ++$slot ) {
		$path     = $state['paths'][ $slot ] ?? null;
		$selected = is_string( $path ) && valid_path( $path );
		$file     = entry_path( $directory, $slot );
		$metadata = null;
		if ( ! is_link( $file ) && is_file( $file ) ) {
			$contents['bytes'] += (int) @filesize( $file );
			$stream = $selected ? @fopen( $file, 'rb' ) : false;
			if ( false !== $stream ) {
				$metadata = read_entry_metadata( $stream );
				fclose( $stream );
			}
		}
		if ( ! $selected ) {
			continue;
		}

		// A slot can still contain data from before a purge or a change to the path list.
		if ( null === $metadata || $state['generation'] !== $metadata['generation'] || null === replayable_headers( $metadata['headers'] ) ) {
			$metadata = null;
			$status   = 'empty';
		} elseif ( $metadata['expires'] <= $now ) {
			$status = 'expired';
		} else {
			$status = 'cached';
			++$contents['cached'];
		}
		$contents['entries'][] = array(
			'path'    => $path,
			'status'  => $status,
			'mtime'   => $metadata['mtime'] ?? null,
			'expires' => $metadata['expires'] ?? null,
			'bytes'   => $metadata['file_size'] ?? null,
		);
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
	?>
	<p><?php
		printf(
			/* translators: 1: number of cached pages, 2: total file size. */
			esc_html( _n( '%1$s page cached. Cache files use %2$s.', '%1$s pages cached. Cache files use %2$s.', $contents['cached'], 'tadl-page-cache' ) ),
			esc_html( number_format_i18n( $contents['cached'] ) ),
			esc_html( size_format( $contents['bytes'], 1 ) )
		);
	?></p>
	<?php if ( $contents['entries'] ) : ?>
		<div style="overflow-x: auto">
			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Path', 'tadl-page-cache' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'tadl-page-cache' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Age', 'tadl-page-cache' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Expires', 'tadl-page-cache' ); ?></th>
						<th scope="col"><?php esc_html_e( 'File size', 'tadl-page-cache' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $contents['entries'] as $entry ) : ?>
					<tr>
						<th scope="row"><code style="overflow-wrap: anywhere"><?php echo esc_html( $entry['path'] ); ?></code></th>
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
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	<?php endif; ?>
	<?php
}
