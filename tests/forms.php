<?php

use function TADL\PageCache\eligible_html;

function check( bool $condition, string $description ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $description );
	}
}

function get_option( string $name ): string {
	check( 'blog_charset' === $name, 'The HTML API should only need the fixture charset.' );
	return 'UTF-8';
}

$includes = rtrim( $argv[1] ?? '', '/' ) . '/wp-includes/';
if ( ! is_file( $includes . 'html-api/class-wp-html-tag-processor.php' ) ) {
	fwrite( STDERR, "Usage: php tests/forms.php /path/to/wordpress\n" );
	exit( 1 );
}
foreach ( array(
	'compat.php',
	'plugin.php',
	'formatting.php',
	'kses.php',
	'utf8.php',
	'class-wp-token-map.php',
	'html-api/html5-named-character-references.php',
	'html-api/class-wp-html-attribute-token.php',
	'html-api/class-wp-html-span.php',
	'html-api/class-wp-html-text-replacement.php',
	'html-api/class-wp-html-decoder.php',
	'html-api/class-wp-html-tag-processor.php',
) as $file ) {
	if ( is_file( $includes . $file ) ) {
		require_once $includes . $file;
	}
}
require_once __DIR__ . '/../includes/runtime.php';

$document = '<!DOCTYPE html><title>Library</title>';
foreach ( array(
	'<form role="search" method="get" action="/"></form>',
	'<form method="GET" action="https://example.org/search"><input type="hidden" name="branch" value="north"></form>',
	'<form><input name="s"><button>Search</button></form>',
	'<!-- <form method="post"></form> --><script>const label = "<form method=post>";</script>',
) as $markup ) {
	check( eligible_html( $document . $markup, $reason, $expires, $offset ) && null === $offset, 'Public GET forms can be stored without a timestamp refresh.' );
}
foreach ( array(
	'<form method="post"></form>',
	'<form title="Quoted text: method=get" method="post"></form>',
	'<form method=get><button formmethod=POST>Send</button></form>',
) as $markup ) {
	check( ! eligible_html( $document . $markup, $reason ) && array( 'code' => 'page_form' ) === $reason, 'An unknown POST form stays dynamic.' );
}
check( ! eligible_html( $document . '<form><input title=">" name="secret" type=password></form>', $reason ) &&
	array( 'code' => 'page_token' ) === $reason, 'Password fields stay dynamic.' );
check( ! eligible_html( $document . '<form><input name="_wpnonce" value="synthetic"></form>', $reason ) &&
	array( 'code' => 'page_token' ) === $reason, 'A GET form with a security token stays dynamic.' );

$timestamp = (string) time();
$banner    = <<<HTML
<!-- Mailchimp Top Bar v1.7.8 - https://wordpress.org/plugins/mailchimp-top-bar/ -->
<div id="mailchimp-top-bar">
	<div class="mctb-bar">
		<form method="post">
			<input type="email" name="email">
			<input type="text" name="email_confirm" value="">
			<input type="submit" value="Subscribe">
			<input type="hidden" name="_mctb" value="1">
			<input type="hidden" name="_mctb_no_js" value="1">
			<input type="hidden" name="_mctb_timestamp" value="$timestamp">
		</form>
	</div>
</div>
<!-- / Mailchimp Top Bar -->
HTML;
check( ! eligible_html( $document . $banner ), 'Copied Mailchimp markup requires the active integration.' );
class Synthetic_Mailchimp_Bar {}
class_alias( Synthetic_Mailchimp_Bar::class, 'MailChimp\TopBar\Bar' );
define( 'MAILCHIMP_TOP_BAR_VERSION', '1.7.8' );
$body = $document . '<p>' . $timestamp . '</p><form><input name="s"></form>' . $banner;
check( eligible_html( $body, $reason, $expires, $offset ) && null !== $offset &&
	strpos( $body, 'value="' . $timestamp ) + strlen( 'value="' ) === $offset, 'Refresh only the timestamp attribute in the stock banner.' );
foreach ( array(
	$banner . '<form method="post"></form>',
	str_replace( '<form method="post">', '<form method="post" action="/signup/">', $banner ),
	str_replace( 'name="_mctb_no_js"', 'name="custom_token"', $banner ),
	str_replace( 'type="email" name="email"', 'type="email" name="email" value="alice@example.com"', $banner ),
	str_replace( $timestamp, (string) ( (int) $timestamp - 60 ), $banner ),
) as $markup ) {
	check( ! eligible_html( $document . $markup, $reason, $expires, $offset ) && null === $offset, 'Unrecognized or stale form markup stays dynamic.' );
}
echo "Form checks passed.\n";
