<?php
defined( 'ABSPATH' ) || exit;

function asteach_epub_editor() {
	return current_user_can( 'manage_options' ) && current_user_can( 'upload_files' );
}

function asteach_epub_books() {
	register_post_type( 'asteach_epub_book', array( 'public' => false, 'label' => 'EPUB reader books' ) );
}
add_action( 'init', 'asteach_epub_books' );

function asteach_epub_book( $id ) {
	$book = $id ? get_post( $id ) : null;
	return $book && 'asteach_epub_book' === $book->post_type && 'private' === $book->post_status ? $book : null;
}

function asteach_epub_import( $file ) {
	if ( ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) !== UPLOAD_ERR_OK || ! is_uploaded_file( $file['tmp_name'] ) ||
		! preg_match( '/\.epub$/iD', $file['name'] ) ) {
		throw new RuntimeException( 'Choose an EPUB within the upload limit shown below.' );
	}
	$index = asteach_epub_index( $file['tmp_name'] );
	$storage = asteach_epub_storage( true );
	require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
	require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
	$filesystem = new WP_Filesystem_Direct( null );
	asteach_epub_verify_storage( $storage, $filesystem );
	$filename = bin2hex( random_bytes( 24 ) ) . '.epub';
	$target = asteach_epub_save_original( $file, $storage, $filename, $filesystem );
	$id = wp_insert_post(
		array(
			'post_type' => 'asteach_epub_book', 'post_status' => 'private',
			'post_title' => wp_slash( sanitize_text_field( $index['title'] ?: pathinfo( $file['name'], PATHINFO_FILENAME ) ) ),
		),
		true
	);
	if ( is_wp_error( $id ) || ! $id ) {
		wp_delete_file( $target );
		throw new RuntimeException( 'WordPress could not save the book record.' );
	}
	if ( ! add_post_meta( $id, '_asteach_epub_record', wp_slash( array( 'filename' => $filename, 'index' => $index, 'storage' => 'uploads-v1' ) ), true ) ) {
		wp_delete_post( $id, true );
		wp_delete_file( $target );
		throw new RuntimeException( 'WordPress could not save the book index.' );
	}
	return $id;
}

function asteach_epub_admin_page() {
	if ( ! asteach_epub_editor() ) {
		wp_die( 'You need permission to manage EPUB uploads.', '', array( 'response' => 403 ) );
	}
	$notice = '';
	$error = '';
	if ( 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
		check_admin_referer( 'asteach_epub_manage' );
		$action = sanitize_key( $_POST['epub_task'] ?? '' );
		try {
			if ( 'import' === $action ) {
				// The importer verifies the PHP upload, extension and archive before retaining anything.
				$id = asteach_epub_import( $_FILES['epub'] ?? array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				$notice = sprintf( 'Book %d is available for private preview.', $id );
			} elseif ( in_array( $action, array( 'enable', 'disable' ), true ) && ( $book = asteach_epub_book( absint( $_POST['book'] ?? 0 ) ) ) ) {
				if ( 'enable' === $action ) {
					update_post_meta( $book->ID, '_asteach_epub_public', '1' );
				} else {
					delete_post_meta( $book->ID, '_asteach_epub_public' );
				}
				$notice = 'Reader access updated.';
			}
		} catch ( RuntimeException $failure ) {
			$error = $failure->getMessage();
		}
	}
	$books = get_posts( array( 'post_type' => 'asteach_epub_book', 'post_status' => 'private', 'posts_per_page' => -1 ) );
	?>
	<div class="wrap">
		<h1>EPUB Reader</h1>
		<?php if ( $notice ) : ?><div class="notice notice-success"><p><?php echo esc_html( $notice ); ?></p></div><?php endif; ?>
		<?php if ( $error ) : ?><div class="notice notice-error"><p><?php echo esc_html( $error ); ?></p></div><?php endif; ?>
		<p>Import a DRM-free EPUB 3 and preview it before sharing. The original stays in private storage.</p>
		<form method="post" enctype="multipart/form-data">
			<?php wp_nonce_field( 'asteach_epub_manage' ); ?>
			<input type="hidden" name="epub_task" value="import">
			<label for="asteach-epub-upload">EPUB file</label>
			<input type="file" id="asteach-epub-upload" name="epub" accept=".epub,application/epub+zip" required>
			<button class="button button-primary" type="submit">Import EPUB</button>
			<p>Maximum file size <?php echo esc_html( size_format( min( wp_max_upload_size(), ASTEACH_EPUB_MAX_ARCHIVE ) ) ); ?>.</p>
		</form>
		<h2>Imported Books</h2>
		<p>To make a book available to readers, enable public embedding and add its shortcode to a public page or post. Anyone can then retrieve its displayed media.</p>
		<?php if ( ! $books ) : ?><p>No books imported yet.</p><?php else : ?>
			<table class="widefat striped"><thead><tr><th scope="col">Book</th><th scope="col">Layout</th><th scope="col">Preview</th><th scope="col">Shortcode</th><th scope="col">Public Embedding</th></tr></thead><tbody>
			<?php foreach ( $books as $book ) :
				$record = get_post_meta( $book->ID, '_asteach_epub_record', true );
				$fixed = 'pre-paginated' === ( $record['index']['layout'] ?? '' );
				$public = '1' === get_post_meta( $book->ID, '_asteach_epub_public', true );
				?>
				<tr>
					<th scope="row"><?php echo esc_html( $book->post_title ); ?></th>
					<td><?php echo $fixed ? 'Fixed layout' : 'Reflowable'; ?></td>
					<td><a href="<?php echo esc_url( add_query_arg( 'asteach_epub_preview', $book->ID, home_url( '/' ) ) ); ?>">Preview</a></td>
					<td><code>[asteach_epub id="<?php echo esc_attr( $book->ID ); ?>"]</code></td>
					<td>
						<form method="post">
							<?php wp_nonce_field( 'asteach_epub_manage' ); ?>
							<input type="hidden" name="book" value="<?php echo esc_attr( $book->ID ); ?>">
							<button class="button" name="epub_task" value="<?php echo $public ? 'disable' : 'enable'; ?>"><?php echo $public ? 'Disable' : 'Enable'; ?></button>
							<?php echo $public ? 'Enabled' : 'Private'; ?>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody></table>
		<?php endif; ?>
	</div>
	<?php
}

add_action( 'admin_menu', function () {
	add_media_page( 'EPUB Reader', 'EPUB Reader', 'manage_options', 'asteach-epub-reader', 'asteach_epub_admin_page' );
} );

function asteach_epub_public_page( $id, $page ) {
	if ( ! $page || ! in_array( $page->post_type, array( 'post', 'page' ), true ) ||
		'publish' !== $page->post_status || $page->post_password || ! is_post_publicly_viewable( $page ) ||
		'1' !== get_post_meta( $id, '_asteach_epub_public', true ) ) {
		return false;
	}
	$content = preg_replace( '/<!--.*?-->/s', '', $page->post_content );
	preg_match_all( '/' . get_shortcode_regex( array( 'asteach_epub' ) ) . '/s', $content, $matches, PREG_SET_ORDER );
	foreach ( $matches as $match ) {
		$attributes = shortcode_parse_atts( $match[3] );
		if ( '' === $match[1] && '' === $match[6] && (string) $id === ( $attributes['id'] ?? '' ) ) {
			return true;
		}
	}
	return false;
}

function asteach_epub_player( $book, $page_id ) {
	wp_enqueue_style( 'asteach-epub-reader', plugins_url( 'assets/reader.css', __FILE__ ), array(), ASTEACH_EPUB_READER_VERSION );
	wp_enqueue_script_module( 'asteach-epub-reader', plugins_url( 'assets/reader.js', __FILE__ ), array(), ASTEACH_EPUB_READER_VERSION );
	// The public Ajax route uses the front site's origin even when wp-admin has a separate host.
	$ajax_path = wp_parse_url( admin_url( 'admin-ajax.php' ), PHP_URL_PATH );
	$endpoint = add_query_arg(
		array( 'action' => 'asteach_epub_content', 'book' => $book->ID, 'page' => $page_id ),
		$ajax_path
	);
	return sprintf(
		'<section class="asteach-epub-reader" aria-label="%s" data-source="%s"><p role="status">Opening book…</p><noscript><p>This reader uses JavaScript.</p></noscript></section>',
		esc_attr( $book->post_title ),
		esc_url( $endpoint )
	);
}

add_shortcode( 'asteach_epub', function ( $attributes ) {
	$id = $attributes['id'] ?? '';
	$book = is_string( $id ) && ctype_digit( $id ) ? asteach_epub_book( (int) $id ) : null;
	if ( ! $book ) {
		return '<p>This book is unavailable.</p>';
	}
	$page = is_singular( array( 'page', 'post' ) ) ? get_queried_object() : null;
	if ( $page instanceof WP_Post && asteach_epub_public_page( $book->ID, $page ) ) {
		return asteach_epub_player( $book, $page->ID );
	}
	return asteach_epub_editor() ? asteach_epub_player( $book, 0 ) : '<p>This book is unavailable.</p>';
} );

add_action( 'template_redirect', function () {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The preview is read-only and requires administrator permissions.
	if ( ! isset( $_GET['asteach_epub_preview'] ) ) {
		return;
	}
	$id = absint( $_GET['asteach_epub_preview'] );
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	$book = asteach_epub_editor() ? asteach_epub_book( $id ) : null;
	if ( ! $book ) {
		wp_die( 'This book is unavailable.', '', array( 'response' => 404 ) );
	}
	nocache_headers();
	$player = asteach_epub_player( $book, 0 );
	?>
	<!doctype html>
	<html <?php language_attributes(); ?>>
	<head>
		<meta charset="<?php bloginfo( 'charset' ); ?>">
		<meta name="viewport" content="width=device-width, initial-scale=1">
		<title><?php echo esc_html( $book->post_title ); ?> – EPUB Preview</title>
		<?php wp_head(); ?>
	</head>
	<body><main class="asteach-epub-preview">
		<h1><?php echo esc_html( $book->post_title ); ?></h1>
		<?php echo $player; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- asteach_epub_player escapes every dynamic attribute. ?>
	</main><?php wp_footer(); ?></body></html>
	<?php
	exit;
} );

function asteach_epub_byte_range( $header, $length ) {
	if ( ! preg_match( '/^bytes=(\d{0,12})-(\d{0,12})$/D', $header, $parts ) || $length < 1 ) {
		return null;
	}
	if ( '' === $parts[1] ) {
		return (int) $parts[2] > 0 ? array( max( 0, $length - (int) $parts[2] ), $length - 1 ) : null;
	}
	$start = (int) $parts[1];
	$end = '' === $parts[2] ? $length - 1 : min( (int) $parts[2], $length - 1 );
	return $start <= $end ? array( $start, $end ) : null;
}

function asteach_epub_content() {
	$method = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) );
	if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
		header( 'Allow: GET, HEAD' );
		status_header( 405 );
		exit;
	}
	nocache_headers();
	header( 'Cache-Control: private, no-store' );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'X-Robots-Tag: noindex, nofollow' );
	header( "Content-Security-Policy: sandbox; default-src 'none'" );
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Each read checks administrator rights or explicit public embedding and its page binding.
	$id = isset( $_GET['book'] ) && is_string( $_GET['book'] ) ? absint( $_GET['book'] ) : 0;
	$page_id = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? absint( $_GET['page'] ) : 0;
	$book = asteach_epub_book( $id );
	$allowed = $page_id ? asteach_epub_public_page( $id, get_post( $page_id ) ) : asteach_epub_editor();
	if ( ! $book || ! $allowed ) {
		status_header( 404 );
		exit;
	}
	$record = get_post_meta( $id, '_asteach_epub_record', true );
	$index = $record['index'] ?? null;
	if ( ! $index ) {
		status_header( 404 );
		exit;
	}
	if ( ! isset( $_GET['member'] ) ) {
		header( 'Content-Type: application/json; charset=UTF-8' );
		if ( 'GET' === $method ) {
			echo wp_json_encode( $index );
		}
		exit;
	}
	$name = is_string( $_GET['member'] ) ? wp_unslash( $_GET['member'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Match the exact ZIP-member allowlist below.
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
	$type = $index['files'][ $name ] ?? '';
	$filename = $record['filename'] ?? '';
	if ( ! in_array( $type, asteach_epub_types(), true ) || ! preg_match( '/^[0-9a-f]{48}\.epub$/D', $filename ) ) {
		status_header( 404 );
		exit;
	}
	try {
		$location = $record['storage'] ?? 'legacy';
		if ( ! in_array( $location, array( 'uploads-v1', 'legacy' ), true ) ) {
			throw new RuntimeException( 'Unexpected EPUB storage.' );
		}
		$root = 'uploads-v1' === $location ? asteach_epub_storage()['path'] : asteach_epub_legacy_storage();
		$file = $root . '/' . $filename;
		if ( is_link( $file ) ) {
			throw new RuntimeException( 'Unexpected storage redirect.' );
		}
		$zip = asteach_epub_open( $file );
	} catch ( RuntimeException $failure ) {
		status_header( 404 );
		exit;
	}

	$entry = $zip->statName( $name );
	$stream = $entry && $entry['size'] <= ASTEACH_EPUB_MAX_MEMBER ? $zip->getStream( $name ) : false;
	if ( ! $stream ) {
		status_header( 404 );
		exit;
	}
	$length = $entry['size'];
	$start = 0;
	$end = $length - 1;
	if ( in_array( strtok( $type, '/' ), array( 'audio', 'video' ), true ) ) {
		header( 'Accept-Ranges: bytes' );
		if ( isset( $_SERVER['HTTP_RANGE'] ) ) {
			$range = asteach_epub_byte_range( sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ), $length );
			if ( ! $range ) {
				status_header( 416 );
				header( 'Content-Range: bytes */' . $length );
				exit;
			}
			list( $start, $end ) = $range;
			status_header( 206 );
			header( "Content-Range: bytes $start-$end/$length" );
		}
	}
	header( 'Content-Type: ' . ( 'application/xhtml+xml' === $type ? 'text/plain; charset=UTF-8' : $type ) );
	header( 'Content-Length: ' . ( $end - $start + 1 ) );
	while ( ob_get_level() > 0 && ob_end_clean() ) {}
	// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- WP Filesystem does not expose ZIP member streams.
	if ( 'GET' === $method ) {
		for ( $skip = $start; $skip > 0 && ! connection_aborted(); $skip -= strlen( $block ) ) {
			$block = fread( $stream, min( $skip, 262144 ) );
			if ( ! $block ) {
				exit;
			}
		}
		for ( $remaining = $end - $start + 1; $remaining > 0 && ! connection_aborted(); $remaining -= strlen( $block ) ) {
			$block = fread( $stream, min( $remaining, 262144 ) );
			if ( false === $block || '' === $block ) {
				break;
			}
			echo $block; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Send exact bytes with an allowlisted MIME, nosniff and a restrictive sandbox header.
		}
	}
	fclose( $stream );
	// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	$zip->close();
	exit;
}
add_action( 'wp_ajax_asteach_epub_content', 'asteach_epub_content' );
add_action( 'wp_ajax_nopriv_asteach_epub_content', 'asteach_epub_content' );
