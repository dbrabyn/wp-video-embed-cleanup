=== WP Video Embed Cleanup ===
Contributors: davidbrabyn
Tags: vimeo, youtube, embed, performance, cleanup, oembed, classic-editor
Requires at least: 5.0
Tested up to: 6.7
Stable tag: 1.0.0
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Scan and fix Vimeo and YouTube iframe embeds. Converts them to clean URLs for better performance via WordPress oEmbed.

== Description ==

Many users copy embed codes directly from Vimeo or YouTube, which includes iframe markup, responsive wrapper divs, and scripts that hurt page performance. This plugin helps you find and fix these embeds across your entire site.

**What it does:**

* Scans all published posts, pages, and custom post types for video iframe embeds
* Shows detected embed patterns with examples
* Side-by-side diff view: see original vs cleaned content before applying changes
* Converts iframe embeds to clean URLs (e.g., `https://vimeo.com/123456789`)
* WordPress then handles these URLs via oEmbed for optimized playback
* Removes unnecessary Vimeo player.js script tags
* Cleans up responsive wrapper divs (56.25% padding hack)
* Preserves Vimeo unlisted video hash parameters (`?h=abc123`)

**Supported platforms:**

* Vimeo (`player.vimeo.com/video/...`) including unlisted videos
* YouTube (`youtube.com/embed/...`)
* YouTube Privacy Enhanced (`youtube-nocookie.com/embed/...`)

**How to use:**

1. Install and activate the plugin
2. Go to Tools → WP Video Embed Cleanup
3. Review the scan results and detected patterns
4. Click "Details" on any post to preview the before/after diff
5. Apply fixes individually or use "Fix All Posts" for bulk cleanup
6. Deactivate and delete the plugin when done

**Important:** Always backup your database before running bulk fixes.

== Installation ==

1. Upload the plugin files to `/wp-content/plugins/video-embed-cleanup/`
2. Activate the plugin through the 'Plugins' screen in WordPress
3. Go to Tools → WP Video Embed Cleanup to scan your posts

== Frequently Asked Questions ==

= Will this break my videos? =

No. The plugin converts iframe embed codes to plain URLs. WordPress automatically converts these URLs to responsive video embeds via oEmbed.

= Can I preview changes before applying them? =

Yes. Click "Details" next to any post to expand the accordion and see a side-by-side comparison. Problem areas are highlighted in red (original) and green (cleaned).

= What happens to my original content? =

The original iframe code is replaced with the video URL. For example:

**Before:**
`<div style="padding:56.25% 0 0 0;position:relative;"><iframe src="https://player.vimeo.com/video/123456789" ...></iframe></div>`

**After:**
`https://vimeo.com/123456789`

= Does it work with Vimeo unlisted videos? =

Yes. The plugin preserves the hash parameter required for unlisted Vimeo videos:
`https://vimeo.com/123456789?h=abc123`

= Should I keep this plugin active? =

No. This is a one-time cleanup tool. Once you've fixed your embeds, deactivate and delete it.

= How do I prevent this problem in the future? =

Paste video URLs directly in your posts instead of embed codes. Just put the URL on its own line:

* `https://vimeo.com/123456789`
* `https://www.youtube.com/watch?v=abc123`

WordPress will automatically convert these to embedded videos.

= What post types does it scan? =

All public post types that support the editor (posts, pages, and any custom post types with editor support).

== Screenshots ==

1. Scan results showing detected embed patterns and posts with issues
2. Expanded accordion with side-by-side diff view (problems in red, fixes in green)
3. Progress counters tracking remaining and fixed embeds

== Changelog ==

= 1.0.0 =
* Initial release
* Support for Vimeo embeds (including unlisted videos with hash parameter)
* Support for YouTube and YouTube nocookie embeds
* Pattern detection with examples
* Accordion-style side-by-side diff preview
* Synchronized scrolling between diff panels
* Individual fix via AJAX with fade-out animation
* Bulk "Fix All Posts" option
* Progress counters (remaining/fixed)
* Settings to skip confirmation dialogs

== Upgrade Notice ==

= 1.0.0 =
Initial release.
