<?php
defined( 'ABSPATH' ) || exit;

const ASTEACH_EPUB_MAX_ARCHIVE = 128 * 1024 * 1024;
const ASTEACH_EPUB_MAX_MEMBER = 96 * 1024 * 1024;
const ASTEACH_EPUB_MAX_MARKUP = 4 * 1024 * 1024;

function asteach_epub_member_path( $base, $href ) {
	if ( ! is_string( $href ) || preg_match( '~^[a-z][a-z0-9+.\-]*:|^/|[?#]~i', $href ) ) {
		throw new RuntimeException( 'The EPUB contains an unsupported resource URL.' );
	}
	$parts = '' === $base || '.' === $base ? array() : explode( '/', $base );
	foreach ( explode( '/', $href ) as $segment ) {
		$segment = rawurldecode( $segment );
		if ( '.' === $segment ) {
			continue;
		}
		if ( '..' === $segment && $parts ) {
			array_pop( $parts );
			continue;
		}
		if ( '' === $segment || '..' === $segment || preg_match( '~[\x00-\x1F\x7F/\\\\?#:]~', $segment ) ) {
			throw new RuntimeException( 'The EPUB contains an unsafe resource path.' );
		}
		$parts[] = $segment;
	}
	return implode( '/', $parts );
}

function asteach_epub_read_xml( $zip, $name, $allow_html_doctype = false ) {
	$entry = $zip->statName( $name );
	if ( ! $entry || $entry['size'] > ASTEACH_EPUB_MAX_MARKUP ) {
		throw new RuntimeException( 'A required EPUB document is missing or too large.' );
	}
	$data = $zip->getFromName( $name );
	if ( $allow_html_doctype ) {
		$data = preg_replace( '/<!DOCTYPE\s+html\s*>/i', '', $data );
	}
	if ( ! preg_match( '//u', $data ) || strpos( $data, "\0" ) !== false || preg_match( '/<!DOCTYPE|<!ENTITY/i', $data ) ) {
		throw new RuntimeException( 'A required EPUB document uses unsupported XML declarations or encoding.' );
	}
	$document = new DOMDocument();
	if ( ! @$document->loadXML( $data, LIBXML_NONET | LIBXML_COMPACT ) ) {
		throw new RuntimeException( 'A required EPUB document is invalid XML.' );
	}
	return $document;
}

function asteach_epub_types() {
	return array(
		'application/xhtml+xml', 'text/css', 'image/jpeg', 'image/png', 'image/gif',
		'image/webp', 'image/svg+xml', 'image/avif', 'font/woff', 'font/woff2', 'font/ttf', 'font/otf',
		'application/vnd.ms-opentype', 'application/font-woff', 'audio/mpeg', 'audio/mp4',
		'audio/ogg', 'video/mp4', 'video/webm', 'text/vtt',
	);
}

function asteach_epub_open( $path ) {
	if ( ! class_exists( 'ZipArchive' ) || ! class_exists( 'DOMDocument' ) ) {
		throw new RuntimeException( 'This host must enable the PHP ZIP and DOM extensions.' );
	}
	$zip = new ZipArchive();
	if ( true !== $zip->open( $path, ZipArchive::RDONLY ) ) {
		throw new RuntimeException( 'The selected file is not a readable EPUB archive.' );
	}
	return $zip;
}

function asteach_epub_index( $path ) {
	if ( ! is_file( $path ) || filesize( $path ) > ASTEACH_EPUB_MAX_ARCHIVE ) {
		throw new RuntimeException( 'The EPUB exceeds the reader’s 128 MiB upload limit.' );
	}
	$zip = asteach_epub_open( $path );
	try {
		$total = 0;
		$seen = array();
		if ( $zip->numFiles > 4000 ) {
			throw new RuntimeException( 'This EPUB contains too many files.' );
		}
		for ( $i = 0; $i < $zip->numFiles; ++$i ) {
			$entry = $zip->statIndex( $i );
			$name = $entry['name'];
			if ( isset( $seen[ $name ] ) || ( $entry['encryption_method'] ?? 0 ) || $entry['size'] > ASTEACH_EPUB_MAX_MEMBER ) {
				throw new RuntimeException( 'The EPUB contains a duplicate, encrypted or oversized file.' );
			}
			$seen[ $name ] = true;
			$total += $entry['size'];
			if ( $total > 512 * 1024 * 1024 ) {
				throw new RuntimeException( 'The expanded EPUB exceeds the reader’s 512 MiB limit.' );
			}
		}
		if ( ! isset( $seen['mimetype'] ) || $zip->statName( 'mimetype' )['size'] !== 20 || 'application/epub+zip' !== $zip->getFromName( 'mimetype' ) ) {
			throw new RuntimeException( 'The archive does not identify itself as an EPUB.' );
		}
		if ( isset( $seen['META-INF/encryption.xml'] ) ) {
			throw new RuntimeException( 'Export an EPUB without DRM or obfuscated fonts for this reader.' );
		}
		$container = asteach_epub_read_xml( $zip, 'META-INF/container.xml' );
		$roots = $container->getElementsByTagNameNS( 'urn:oasis:names:tc:opendocument:xmlns:container', 'rootfile' );
		if ( 1 !== $roots->length ) {
			throw new RuntimeException( 'The reader requires a single EPUB package.' );
		}
		$package_path = asteach_epub_member_path( '', $roots->item( 0 )->getAttribute( 'full-path' ) );
		$package = asteach_epub_read_xml( $zip, $package_path );
		$root = $package->documentElement;
		$opf = 'http://www.idpf.org/2007/opf';
		if ( 'package' !== $root->localName || $opf !== $root->namespaceURI || ! preg_match( '/^3(?:\.\d+)?$/D', $root->getAttribute( 'version' ) ) ) {
			throw new RuntimeException( 'Export the book as EPUB 3.' );
		}
		$metadata = $root->getElementsByTagNameNS( $opf, 'metadata' )->item( 0 );
		$manifest = $root->getElementsByTagNameNS( $opf, 'manifest' )->item( 0 );
		$spine = $root->getElementsByTagNameNS( $opf, 'spine' )->item( 0 );
		if ( ! $metadata || ! $manifest || ! $spine ) {
			throw new RuntimeException( 'The EPUB package is missing metadata, a manifest or a reading order.' );
		}
		$direction = 'rtl' === $spine->getAttribute( 'page-progression-direction' ) ? 'rtl' : 'ltr';
		$layout = 'reflowable';
		foreach ( $metadata->getElementsByTagNameNS( $opf, 'meta' ) as $meta ) {
			if ( 'rendition:layout' === $meta->getAttribute( 'property' ) && ! $meta->hasAttribute( 'refines' ) ) {
				$layout = trim( $meta->textContent );
			}
		}
		if ( ! in_array( $layout, array( 'pre-paginated', 'reflowable' ), true ) ) {
			throw new RuntimeException( 'The EPUB specifies an unsupported page layout.' );
		}
		$files = array();
		$sizes = array();
		$ids = array();
		$warnings = array();
		$nav = '';
		foreach ( $manifest->getElementsByTagNameNS( $opf, 'item' ) as $item ) {
			$href = $item->getAttribute( 'href' );
			$type = $item->getAttribute( 'media-type' );
			$id = $item->getAttribute( 'id' );
			$flags = preg_split( '/\s+/', $item->getAttribute( 'properties' ), -1, PREG_SPLIT_NO_EMPTY );
			if ( '' === $id || array_key_exists( $id, $ids ) ) {
				throw new RuntimeException( 'An EPUB resource identifier is missing or duplicated.' );
			}
			$ids[ $id ] = null;
			if ( preg_match( '~^(?:[a-z][a-z0-9+.\-]*:|//)~i', $href ) || in_array( 'remote-resources', $flags, true ) ) {
				$warnings['remote'] = 'External resources are disabled. Use media packaged in the EPUB.';
				if ( preg_match( '~^(?:[a-z][a-z0-9+.\-]*:|//)~i', $href ) ) {
					continue;
				}
			}
			if ( in_array( 'scripted', $flags, true ) ) {
				$warnings['scripts'] = 'Publisher scripts are disabled. Script-driven interactions may be incomplete.';
			}
			$name = asteach_epub_member_path( dirname( $package_path ), $href );
			if ( ! in_array( $type, asteach_epub_types(), true ) ) {
				continue;
			}
			if ( ! isset( $seen[ $name ] ) || isset( $files[ $name ] ) || ( in_array( $type, array( 'application/xhtml+xml', 'text/css', 'image/svg+xml' ), true ) && $zip->statName( $name )['size'] > ASTEACH_EPUB_MAX_MARKUP ) ) {
				throw new RuntimeException( 'A declared EPUB file is missing, duplicated or too large.' );
			}
			$ids[ $id ] = $name;
			$files[ $name ] = $type;
			$sizes[ $name ] = $zip->statName( $name )['size'];
			if ( in_array( 'nav', $flags, true ) && 'application/xhtml+xml' === $type ) {
				if ( $nav ) {
					throw new RuntimeException( 'The EPUB declares more than one navigation document.' );
				}
				asteach_epub_read_xml( $zip, $name, true );
				$nav = $name;
			}
		}
		$sections = array();
		$anchors = array();
		foreach ( $spine->getElementsByTagNameNS( $opf, 'itemref' ) as $item ) {
			$name = $ids[ $item->getAttribute( 'idref' ) ] ?? '';
			$flags = preg_split( '/\s+/', $item->getAttribute( 'properties' ), -1, PREG_SPLIT_NO_EMPTY );
			$override = array_intersect( $flags, array( 'rendition:layout-reflowable', 'rendition:layout-pre-paginated' ) );
			if ( $override && array_values( $override ) !== array( 'rendition:layout-' . $layout ) ) {
				throw new RuntimeException( 'Mixed fixed-layout and reflowable EPUBs are outside this reader’s supported formats.' );
			}
			if ( 'application/xhtml+xml' !== ( $files[ $name ] ?? '' ) || isset( $anchors[ $name ] ) ) {
				throw new RuntimeException( 'The reading order must list distinct XHTML documents.' );
			}
			$doc = asteach_epub_read_xml( $zip, $name, true );
			$dimension = array();
			if ( 'pre-paginated' === $layout ) {
				foreach ( $doc->getElementsByTagName( 'meta' ) as $meta ) {
					$viewport = $meta->getAttribute( 'content' );
					if ( 'viewport' === $meta->getAttribute( 'name' ) &&
						preg_match( '/\bwidth\s*=\s*([0-9]+(?:\.[0-9]+)?)/i', $viewport, $width ) &&
						preg_match( '/\bheight\s*=\s*([0-9]+(?:\.[0-9]+)?)/i', $viewport, $height ) ) {
						$dimension = array( 'width' => (float) $width[1], 'height' => (float) $height[1] );
						break;
					}
				}
				if ( ! $dimension || min( $dimension ) < 1 || max( $dimension ) > 32768 ) {
					throw new RuntimeException( 'Every fixed-layout page needs a supported numeric viewport.' );
				}
			}
			if ( 'html' !== $doc->documentElement->localName || 'http://www.w3.org/1999/xhtml' !== $doc->documentElement->namespaceURI || ! $doc->getElementsByTagNameNS( 'http://www.w3.org/1999/xhtml', 'body' )->length ) {
				throw new RuntimeException( 'A reading-order document is missing a valid XHTML body.' );
			}
			if ( $doc->getElementsByTagName( 'script' )->length ) {
				$warnings['scripts'] = 'Publisher scripts are disabled. Script-driven interactions may be incomplete.';
			}
			$anchors[ $name ] = true;
			$label = $doc->getElementsByTagName( 'title' )->item( 0 );
			$sections[] = array_merge(
				array( 'path' => $name, 'label' => $label ? trim( $label->textContent ) : '' ),
				$dimension
			);
		}
		if ( ! $sections ) {
			throw new RuntimeException( 'The EPUB reading order is empty.' );
		}
		$title = $metadata->getElementsByTagNameNS( 'http://purl.org/dc/elements/1.1/', 'title' )->item( 0 );
		preg_match( '/^.{0,200}/us', $title ? trim( $title->textContent ) : '', $short_title );
		return array(
			'title' => $short_title[0] ?? '',
			'layout' => $layout, 'direction' => $direction, 'sections' => $sections,
			'files' => $files, 'sizes' => $sizes, 'nav' => $nav, 'warnings' => array_values( $warnings ),
		);
	} finally {
		$zip->close();
	}
}
