# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.0.0] - 2024-12-05

### Added
- Initial release
- Scan all published posts, pages, and custom post types for video iframe embeds
- Pattern detection with examples showing detected embed types
- Support for Vimeo embeds (`player.vimeo.com/video/...`)
- Support for Vimeo unlisted videos (preserves `?h=` hash parameter)
- Support for YouTube embeds (`youtube.com/embed/...`)
- Support for YouTube Privacy Enhanced embeds (`youtube-nocookie.com/embed/...`)
- Responsive wrapper div detection and cleanup (56.25% padding hack)
- Vimeo player.js script tag removal
- Accordion-style UI with side-by-side diff preview
- Synchronized scrolling between original and cleaned content panels
- Syntax highlighting: red for problems, green for fixes
- Individual post fix via AJAX with fade-out animation
- Bulk "Fix All Posts" option with confirmation
- Progress counters showing remaining and fixed embeds
- Settings panel with option to skip confirmation dialogs
- Nonce verification and capability checks for security
