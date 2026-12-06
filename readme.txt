=== asTeach EPUB Reader ===
Contributors: ancorasir
Tags: epub, ebook, education, reader
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Import reflowable and fixed-layout EPUB 3 books and display them directly in WordPress.

== Description ==

Upload a book from Media → EPUB Reader, preview it privately, and place the supplied shortcode in a WordPress Shortcode block. Enable public embedding for books intended for public readers.

* Reflowable books have scrolling sections, adjustable relative text sizing, a table of contents, and in-book links.
* Fixed-layout books have single-page display, fit and zoom controls, and preserve the declared canvas dimensions.
* Supported packaged content includes common images, GIF animation, EPUB CSS and fonts, and browser-supported audio and video. For iPhone playback, use MP4 with H.264 video and AAC audio.
* The reader loads the current reading section and its resources on demand. MP4 and other packaged audio/video can stream in byte ranges. Each original EPUB stays in private storage.
* The plugin uses locally bundled code and WordPress routes. It requires no external reader service, third-party account, or API key.

== Installation ==

1. Install the ZIP through Plugins → Add New Plugin → Upload Plugin and activate it.
2. Verify that your host has the PHP ZIP and DOM extensions. Keep your WordPress uploads on the same origin as the site and allow the server to make anonymous web requests to its own uploads URL.
3. Open Media → EPUB Reader as a site administrator, choose a .epub file and click Import EPUB. The plugin creates an asteach-epub-reader subdirectory in the WordPress uploads directory and verifies that the web server blocks direct requests there.
4. Open Preview. Test navigation, page sizing, and any embedded media before sharing.
5. Copy the supplied shortcode into a Shortcode block. For a public book, publish the page or post and enable Public Embedding in Media → EPUB Reader. Test the page while signed out, or disable Public Embedding to revoke the reader endpoints for the book.

The plugin creates an Apache 2.4-compatible .htaccess rule. On Nginx or other servers that ignore .htaccess, ask your host to block every direct request to the private subdirectory and prevent aliases from serving it. For Nginx with default uploads, use a server rule such as `location ^~ /wp-content/uploads/asteach-epub-reader/ { return 404; }`, adjusting it to your uploads URL. If protection or the anonymous check cannot be verified, import stops before saving the EPUB. Keep this rule in place and verify direct access remains blocked before restoring books after a move or hosting change.

If you previously imported books in a test build with ASTEACH_EPUB_STORAGE, keep that setting and directory for those books. New imports use the protected uploads subdirectory automatically.

== Compatibility ==

The first profile supports DRM-free EPUB 3 with a single package, a reflowable or a fixed XHTML reading order, and numeric viewports in fixed-layout documents. Use EPUBCheck to validate an export independently. This plugin checks its supported profile and resource limits.

The host may allow less than the plugin limit of 128 MiB per upload. The reader also enforces a 512 MiB expanded-archive limit, a 96 MiB per-resource limit, and smaller limits for markup and images/fonts on one page. Additional formats include mixed layouts, standalone SVG reading-order pages, EPUB 2, PDFs, DRM, and EPUBs with font obfuscation. They are outside this release's supported profile.

Publisher scripts, externally hosted resources, embedded frames, nested CSS imports, and outbound book links are disabled. Scripted interactions may be incomplete. The reader preserves packaged animated image formats. Browser autoplay policy and each device's codec support still apply.

== Frequently Asked Questions ==

= Can readers download the original EPUB? =

The plugin does not serve the source EPUB or add an EPUB download button. Public books expose their supported packaged components to the browser. Readers can save rendered or streamed content.

= Can I use Public Embedding for a membership-only book? =

Use Public Embedding only for books that may be read by anyone. The plugin checks native WordPress post status and password protection. Membership and third-party access plugins are outside this profile. Admin previews remain private.

= What happens when the plugin is deactivated? =

Shortcodes stop processing and serving content. Book records and original EPUBs remain intact. Back up the private EPUB directory and WordPress database together.

== Changelog ==

= 0.1.0 =
* Add EPUB 3 import, private preview, shortcode, and opt-in public embedding.
* Add reflowable reading and fixed-layout single-page display.
* Use on-demand package resources and byte-range streaming with the source retained privately.
