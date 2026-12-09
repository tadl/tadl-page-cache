<?php

use function TADL\PageCache\cache_directory;
use function TADL\PageCache\editable_wp_cache_config;
use function TADL\PageCache\ensure_wp_cache;
use function TADL\PageCache\remove_managed_cache_config;
use function TADL\PageCache\wp_cache_config_source;
use function TADL\PageCache\wp_cache_config_status;
use function TADL\PageCache\wp_cache_config_without_managed_lines;
use function TADL\PageCache\write_wp_cache_config;

function check( bool $condition, string $description ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $description );
	}
}

function wp_is_file_mod_allowed( string $context ): bool {
	check( 'tadl_page_cache_config' === $context, 'Use the plugin-specific WordPress file modification context.' );
	return $GLOBALS['allow_file_modifications'];
}

require __DIR__ . '/../includes/store.php';
require __DIR__ . '/../includes/wp-config.php';

$config = <<<'CONFIG'
<?php
// WP_CACHE is optional here.
define( 'DB_NAME', 'synthetic' );
define( 'WP_CACHE_KEY_SALT', 'synthetic:' );
$table_prefix = 'test_';
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require ABSPATH . 'wp-settings.php';
CONFIG;

$managed = "define( 'WP_CACHE', true ); // TADL Page Cache";
$enabled = str_replace( 'require ABSPATH', $managed . "\nrequire ABSPATH", $config );
check( $enabled === wp_cache_config_source( $config ), 'Insert exactly one marked definition and preserve all existing bytes.' );
$crlf = str_replace( "\n", "\r\n", $config );
check( str_replace( "\n", "\r\n", $enabled ) === wp_cache_config_source( $crlf ), 'Preserve CRLF line endings.' );
check( $config === wp_cache_config_without_managed_lines( $enabled ), 'Remove an exact marked definition and preserve all other bytes.' );
check( $crlf === wp_cache_config_without_managed_lines( str_replace( "\n", "\r\n", $enabled ) ), 'Preserve CRLF on removal.' );
$legacy = str_replace( ' // TADL Page Cache', '', $enabled );
foreach ( array(
	$legacy,
	str_replace( 'true ); // TADL', 'false ); // TADL', $enabled ),
	str_replace( $managed, $managed . ' (retained by site admin)', $enabled ),
	str_replace( $managed, $managed . "\n" . $managed, $enabled ),
	str_replace( $managed, $managed . "\ndefine( 'WP_CACHE', false );", $enabled ),
	str_replace( $managed, $managed . "\ndefine( 'WP_' . 'CACHE', false );", $enabled ),
	str_replace( $managed, "/*\n" . $managed . "\n*/", $enabled ),
	str_replace( $managed, "\$fixture_message = \"before\n" . $managed . "\nafter\";", $enabled ),
	str_replace( $managed, "// Managed by synthetic automation.\n" . $managed, $enabled ),
) as $unowned ) {
	check( null === wp_cache_config_without_managed_lines( $unowned ), 'Preserve unmarked, altered, ambiguous, or managed settings.' );
}
$quoted_base = "/var/cache/library's cache";
$dir_line    = "define( 'TADL_PAGE_CACHE_DIR', '/var/cache/library\\'s cache' ); // TADL Page Cache";
$with_dir    = str_replace( 'require ABSPATH', $dir_line . "\nrequire ABSPATH", $enabled );
check( $with_dir === wp_cache_config_source( $config, true, $quoted_base ), 'Insert both settings and escape the custom path as a PHP literal.' );
check( $with_dir === wp_cache_config_source( $enabled, false, $quoted_base ), 'Add a cache directory while preserving an existing gate.' );
check( $config === wp_cache_config_without_managed_lines( $with_dir, true, $quoted_base ), 'Remove both exact managed definitions.' );
check( $enabled === wp_cache_config_without_managed_lines( $with_dir, false, $quoted_base ), 'A foreign drop-in protects WP_CACHE but permits removal of the owned directory.' );
check( null === wp_cache_config_source( $with_dir, false, '/other-cache' ), 'An existing directory setting must never be overwritten.' );
check( null === wp_cache_config_source( $config, false, "/tmp/control\npath" ), 'A custom directory must not introduce new lines.' );
$without_bootstrap = substr( $config, 0, strrpos( $config, 'require ABSPATH' ) );
foreach ( array( "require_once( ABSPATH . 'wp-settings.php' );", "require_once __DIR__ . '/wp-settings.php';" ) as $bootstrap ) {
	check( null !== wp_cache_config_source( $without_bootstrap . $bootstrap ), 'Accept the conventional require_once forms.' );
}
$local_secret_read = "define( 'REDIS_TEST_SECRET', trim( file_get_contents( '/run/secrets/example-key' ) ) );";
check( null !== wp_cache_config_source( $without_bootstrap . $local_secret_read . "\nrequire ABSPATH . 'wp-settings.php';" ), 'Support configs that read credentials from a literal local file.' );
foreach ( array(
	"define( 'WP_CACHE', false );",
	'const WP_CACHE = false;',
	"if ( ! defined( 'WP_CACHE' ) ) { define( 'WP_CACHE', getenv( 'WP_CACHE' ) ); }",
	"define( 'WP_' . 'CACHE', false );",
	'define( $constant_name, false );',
	"require __DIR__ . '/managed-settings.php';",
	"include __DIR__ . '/managed-settings.php';",
	"define( 'REDIS_TEST_SECRET', trim( file_get_contents( 'https://example.org/key' ) ) );",
	"define( 'REDIS_TEST_SECRET', trim( file_get_contents( \$secret_path ) ) );",
	"if ( false ) { eval( 'synthetic' ); }",
	"if ( false ) { call_user_func( 'define', 'WP_' . 'CACHE', false ); }",
	"if ( false ) { ( 'define' )( 'WP_' . 'CACHE', false ); }",
	"/* Managed by a fixture configuration service. */",
	"/* Do not modify this file. */",
	'if ( false )',
	'echo ',
) as $unsupported ) {
	check( null === wp_cache_config_source( $without_bootstrap . $unsupported . "\nrequire ABSPATH . 'wp-settings.php';" ), 'Reject managed, unsafe, or conditional config.' );
}
check( null === wp_cache_config_source( $without_bootstrap ), 'Refuse to guess where an unknown config loads WordPress.' );
check( null === wp_cache_config_source( $config . "\n!!" ), 'Reject invalid PHP.' );
check( null === wp_cache_config_source( $enabled ), 'Repeated insertions must preserve an existing definition.' );

$fixture = realpath( sys_get_temp_dir() ) . '/tadl-wp-config-' . bin2hex( random_bytes( 8 ) );
$root    = $fixture . '/wordpress';
$private = $fixture . '/private';
$path    = $root . '/wp-config.php';
$other   = $root . '/other.php';
mkdir( $fixture, 0700 );
mkdir( $root, 0700 );
mkdir( $private, 0700 );
define( 'ABSPATH', $root . '/' );
$_SERVER['DOCUMENT_ROOT']             = $root;
$GLOBALS['allow_file_modifications'] = true;
$directory                            = cache_directory( true, $private );
check( is_string( $directory ), 'Create a private cache site directory.' );

try {
	file_put_contents( $root . '/wp-settings.php', "<?php\n// Synthetic WordPress bootstrap.\n" );
	file_put_contents( $path, $config );
	chmod( $path, 0640 );
	file_put_contents( $fixture . '/wp-config.php', "<?php\nrequire ABSPATH . 'wp-settings.php';\n" );
	require $fixture . '/wp-config.php';
	check( 'manual' === wp_cache_config_status( $private ), 'A loaded parent config and an unused local file must never be edited.' );
	check( ! ensure_wp_cache( $directory, $private ), 'An unused local file cannot be edited by a direct call.' );
	require $path;
	check( 'editable' === wp_cache_config_status( $private ), 'Recognize the loaded, ordinary and writable config.' );
	check( ! ensure_wp_cache( $private, $private ), 'Reject staging outside the exact private site directory.' );
	check( null === editable_wp_cache_config( $root ), 'Never stage config bytes inside the document root.' );

	$GLOBALS['allow_file_modifications'] = false;
	check( 'manual' === wp_cache_config_status( $private ) && ! ensure_wp_cache( $directory, $private ), 'Respect the WordPress file modification policy.' );
	$GLOBALS['allow_file_modifications'] = true;

	$stale = editable_wp_cache_config( $directory );
	$edit  = str_replace( "'synthetic'", "'elsewhere'", $config );
	file_put_contents( $path, $edit );
	check( ! write_wp_cache_config( $stale, $directory ) && $edit === file_get_contents( $path ), 'A concurrent edit must not be overwritten.' );
	file_put_contents( $path, $config );

	rename( $path, $other );
	symlink( $other, $path );
	check( 'manual' === wp_cache_config_status( $private ) && ! ensure_wp_cache( $directory, $private ), 'Refuse a symlink in place of the loaded config.' );
	unlink( $path );
	link( $other, $path );
	check( 'manual' === wp_cache_config_status( $private ) && ! ensure_wp_cache( $directory, $private ), 'Refuse multiply linked shared config files.' );
	unlink( $other );

	$before = stat( $path );
	$custom = "define( 'TADL_PAGE_CACHE_DIR', " . var_export( $private, true ) . ' ); // TADL Page Cache';
	$both   = str_replace( 'require ABSPATH', $custom . "\nrequire ABSPATH", $enabled );
	check( ensure_wp_cache( $directory, $private ), 'Write both missing definitions into the actual config.' );
	clearstatcache( true, $path );
	$after = stat( $path );
	check( $both === file_get_contents( $path ) && $before['ino'] !== $after['ino'], 'Install the exact edited config with atomic replacement.' );
	foreach ( array( 'uid', 'gid', 'mode' ) as $key ) {
		check( $before[ $key ] === $after[ $key ], 'Preserve ownership and permissions.' );
	}
	check( ! ensure_wp_cache( $directory, $private ), 'The same process may retry before reload. It must never duplicate the settings.' );
	define( 'WP_CACHE', true );
	check( 'ready' === wp_cache_config_status() && ensure_wp_cache( $directory ), 'An active WP_CACHE flag needs no file modifications.' );

	file_put_contents( $path, $legacy );
	check( 'editable' === wp_cache_config_status( $private ), 'An active WP_CACHE flag can coexist with a new directory setting.' );
	check( ensure_wp_cache( $directory, $private ), 'Add a directory setting without rewriting a pre-existing gate.' );
	define( 'TADL_PAGE_CACHE_DIR', $private );
	check( 'manual' === wp_cache_config_status( $private ) && ! ensure_wp_cache( $directory, $private ), 'A configured directory must never be replaced.' );
	check( remove_managed_cache_config( $directory ) && $legacy === file_get_contents( $path ), 'Keep an unmarked gate and remove the exact marked directory setting.' );

	file_put_contents( $path, $legacy );
	check( ! remove_managed_cache_config( $directory ) && $legacy === file_get_contents( $path ), 'An unmarked or legacy WP_CACHE setting must be preserved.' );
	file_put_contents( $path, $both );
	check( remove_managed_cache_config( $directory, false ) && $enabled === file_get_contents( $path ), 'A foreign drop-in must keep its WP_CACHE gate.' );
	$new_setting = "define( 'WP_DEBUG', false );\n";
	$modified    = str_replace( 'require ABSPATH', $new_setting . 'require ABSPATH', $both );
	file_put_contents( $path, $modified );
	$GLOBALS['allow_file_modifications'] = false;
	check( ! remove_managed_cache_config( $directory ) && $modified === file_get_contents( $path ), 'Removal respects the WordPress file modification policy.' );
	$GLOBALS['allow_file_modifications'] = true;
	check( ! remove_managed_cache_config( $private ), 'Removal must stage in the private site directory.' );
	$before = stat( $path );
	check( remove_managed_cache_config( $directory ), 'Remove the exact marked settings on uninstall.' );
	clearstatcache( true, $path );
	$after = stat( $path );
	check( str_replace( 'require ABSPATH', $new_setting . 'require ABSPATH', $config ) === file_get_contents( $path ) &&
		$before['ino'] !== $after['ino'], 'Remove the marked line atomically and preserve config edits made after setup.' );
	foreach ( array( 'uid', 'gid', 'mode' ) as $key ) {
		check( $before[ $key ] === $after[ $key ], 'Preserve ownership and permissions on removal.' );
	}
	check( ! remove_managed_cache_config( $directory ), 'Retrying after removal must leave the file alone.' );
	check( array() === glob( $directory . '/.tadl-wp-config-*' ) && array() === glob( $root . '/.tadl-wp-config-*' ), 'Leave no staging files or backups.' );
} finally {
	@unlink( $other );
	unlink( $path );
	unlink( $root . '/wp-settings.php' );
	unlink( $fixture . '/wp-config.php' );
	rmdir( $directory );
	rmdir( $private );
	rmdir( $root );
	rmdir( $fixture );
}

echo "WordPress cache configuration checks passed.\n";
