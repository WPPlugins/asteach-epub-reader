<?php
defined( 'ABSPATH' ) || exit;

function asteach_epub_storage( $create = false ) {
	$uploads = wp_upload_dir( null, false );
	$base = $uploads['basedir'];
	$subdir = '/asteach-epub-reader';
	$path = $base . $subdir;
	if ( $uploads['error'] || ( $create && ! wp_mkdir_p( $path ) ) ) {
		throw new RuntimeException( 'WordPress could not create its EPUB directory under uploads.' );
	}
	$real_base = realpath( $base );
	$real_path = realpath( $path );
	if ( ! $real_base || ! $real_path || ! is_dir( $real_path ) || is_link( $path ) ||
		wp_normalize_path( $real_path ) !== wp_normalize_path( $real_base ) . $subdir ) {
		throw new RuntimeException( 'WordPress could not find a dedicated EPUB directory under uploads.' );
	}

	return array(
		'path' => wp_normalize_path( $real_path ),
		'url' => $uploads['baseurl'] . $subdir,
		'base_path' => wp_normalize_path( $real_base ),
		'base_url' => $uploads['baseurl'],
		'subdir' => $subdir,
	);
}

function asteach_epub_legacy_storage() {
	// Read older private imports in place. New imports always use WordPress uploads.
	$path = defined( 'ASTEACH_EPUB_STORAGE' ) && is_string( ASTEACH_EPUB_STORAGE ) ? realpath( ASTEACH_EPUB_STORAGE ) : false;
	$public = realpath( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserve the exact filesystem path.
	$site = realpath( ABSPATH );
	if ( ! $path || ! $public || ! $site || ! is_dir( $path ) ||
		0 === strpos( wp_normalize_path( $path ) . '/', wp_normalize_path( $public ) . '/' ) ||
		0 === strpos( wp_normalize_path( $path ) . '/', wp_normalize_path( $site ) . '/' ) ) {
		throw new RuntimeException( 'The original EPUB storage directory is unavailable.' );
	}
	return $path;
}

function asteach_epub_upload_origin( $url ) {
	$parts = wp_parse_url( $url );
	if ( ! isset( $parts['scheme'], $parts['host'] ) || ! in_array( $parts['scheme'], array( 'http', 'https' ), true ) ||
		isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
		return null;
	}
	return array( $parts['scheme'], strtolower( $parts['host'] ), $parts['port'] ?? ( 'https' === $parts['scheme'] ? 443 : 80 ) );
}

function asteach_epub_verify_storage( $storage, $filesystem ) {
	$origin = asteach_epub_upload_origin( $storage['base_url'] );
	if ( ! $origin || ! in_array( $origin, array( asteach_epub_upload_origin( home_url() ), asteach_epub_upload_origin( site_url() ) ), true ) ) {
		throw new RuntimeException( 'EPUB uploads require an uploads URL on the WordPress site’s own origin.' );
	}
	if ( ! $filesystem->is_writable( $storage['path'] ) ) {
		throw new RuntimeException( 'WordPress needs write access to the private EPUB directory.' );
	}
	$rules = $storage['path'] . '/.htaccess';
	if ( is_link( $rules ) || ( ! $filesystem->exists( $rules ) && ! $filesystem->put_contents( $rules, "Require all denied\n", 0644 ) ) ) {
		throw new RuntimeException( 'WordPress could not protect its private EPUB directory.' );
	}

	// A public control confirms that the upload URL maps to this filesystem before we trust a denial.
	// A server-readable probe with the same extension proves the web rule denies access.
	$probe = bin2hex( random_bytes( 24 ) ) . '.epub';
	$marker = bin2hex( random_bytes( 24 ) );
	$options = array( 'redirection' => 0, 'timeout' => 4, 'limit_response_size' => 1024 );
	try {
		if ( ! $filesystem->put_contents( $storage['base_path'] . '/' . $probe, $marker, 0644 ) ||
			! $filesystem->put_contents( $storage['path'] . '/' . $probe, $marker, 0644 ) ) {
			throw new RuntimeException( 'WordPress could not create the temporary EPUB storage checks.' );
		}
		$public = wp_safe_remote_get( $storage['base_url'] . '/' . $probe, $options );
		$private = wp_safe_remote_get( $storage['url'] . '/' . $probe, $options );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $public ) || $marker !== wp_remote_retrieve_body( $public ) ||
			! in_array( (int) wp_remote_retrieve_response_code( $private ), array( 403, 404, 410 ), true ) ||
			false !== strpos( wp_remote_retrieve_body( $private ), $marker ) ) {
			throw new RuntimeException( 'WordPress could not verify that the EPUB directory blocks direct web access. See the plugin’s installation instructions.' );
		}
	} finally {
		$filesystem->delete( $storage['base_path'] . '/' . $probe );
		$filesystem->delete( $storage['path'] . '/' . $probe );
	}
}

function asteach_epub_save_original( $file, $storage, $filename, $filesystem ) {
	$destination = static function ( $uploads ) use ( $storage ) {
		$uploads['path'] = $storage['path'];
		$uploads['url'] = $storage['url'];
		$uploads['subdir'] = $storage['subdir'];
		return $uploads;
	};
	$mimes = static function ( $types ) {
		$types['epub'] = 'application/epub+zip';
		return $types;
	};
	$file['name'] = $filename;
	$target = $storage['path'] . '/' . $filename;
	if ( $filesystem->exists( $target ) || is_link( $target ) ) {
		throw new RuntimeException( 'WordPress could not reserve a unique EPUB filename. Please try again.' );
	}
	$saved = '';
	$complete = false;
	add_filter( 'upload_dir', $destination, PHP_INT_MAX );
	// Core also consults get_allowed_mime_types() for the final type check.
	add_filter( 'upload_mimes', $mimes, PHP_INT_MAX );
	try {
		// The plugin form checks its own nonce. All other core checks remain enabled.
		$upload = wp_handle_upload( $file, array( 'test_form' => false, 'mimes' => array( 'epub' => 'application/epub+zip' ) ) );
		$saved = wp_normalize_path( $upload['file'] ?? '' );
		if ( isset( $upload['error'] ) || $target !== $saved || is_link( $target ) || ! is_file( $target ) ) {
			throw new RuntimeException( 'WordPress could not save the original in private EPUB storage.' );
		}
		if ( ! $filesystem->chmod( $target, 0600 ) ) {
			throw new RuntimeException( 'WordPress could not restrict permissions on the original EPUB.' );
		}
		$complete = true;
		return $target;
	} finally {
		remove_filter( 'upload_dir', $destination, PHP_INT_MAX );
		remove_filter( 'upload_mimes', $mimes, PHP_INT_MAX );
		if ( ! $complete ) {
			wp_delete_file_from_directory( $target, $storage['path'] );
			// Core may append a collision suffix. Clean up only this import's generated basename.
			$stem = substr( $filename, 0, -5 );
			if ( dirname( $saved ) === $storage['path'] && preg_match( '/^' . $stem . '-[0-9]+\.epub$/D', basename( $saved ) ) ) {
				wp_delete_file_from_directory( $saved, $storage['path'] );
			}
		}
	}
}
