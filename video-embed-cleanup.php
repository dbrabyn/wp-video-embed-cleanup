<?php
/**
 * Plugin Name: WP Video Embed Cleanup
 * Plugin URI: https://github.com/yourusername/wp-video-embed-cleanup
 * Description: Scan and fix Vimeo and YouTube iframe embeds in your posts. Converts them to clean URLs on seperate lines for correct WordPress Classic Editor oEmbed.
 * Version: 1.0.0
 * Author: David Brabyn
 * Author URI: https://9wdigital.com
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wp-video-embed-cleanup
 */

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

define('VEC_VERSION', '1.0.0');

/**
 * Plugin Update Checker - Enable automatic updates from GitHub
 */
require __DIR__ . '/plugin-update-checker/plugin-update-checker.php';
use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

$vecUpdateChecker = PucFactory::buildUpdateChecker(
    'https://github.com/OWNER/REPO/',  // TODO: Replace with your GitHub repo URL
    __FILE__,
    'wp-video-embed-cleanup'
);
$vecUpdateChecker->setBranch('main');

/**
 * AJAX handler to save settings
 */
add_action('wp_ajax_vec_save_settings', function() {
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => __('Unauthorized', 'wp-video-embed-cleanup')]);
    }

    if (!wp_verify_nonce($_POST['_wpnonce'], 'vec_save_settings')) {
        wp_send_json_error(['message' => __('Invalid nonce', 'wp-video-embed-cleanup')]);
    }

    update_option('vec_skip_confirm_fix', isset($_POST['skip_fix']) && $_POST['skip_fix'] === '1');

    wp_send_json_success();
});

/**
 * AJAX handler to fix a single post
 */
add_action('wp_ajax_vec_fix_post', function() {
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => __('Unauthorized', 'wp-video-embed-cleanup')]);
    }

    if (!isset($_POST['_wpnonce']) || !isset($_POST['post_id'])) {
        wp_send_json_error(['message' => __('Missing parameters', 'wp-video-embed-cleanup')]);
    }

    $post_id = intval($_POST['post_id']);

    if (!wp_verify_nonce($_POST['_wpnonce'], 'vec_fix_' . $post_id)) {
        wp_send_json_error(['message' => __('Security check failed', 'wp-video-embed-cleanup')]);
    }

    $post = get_post($post_id);
    if (!$post) {
        wp_send_json_error(['message' => __('Post not found', 'wp-video-embed-cleanup')]);
    }

    $original = $post->post_content;
    $cleaned = vec_clean_embeds($original);

    $result = wp_update_post([
        'ID' => $post_id,
        'post_content' => $cleaned
    ]);

    if (is_wp_error($result)) {
        wp_send_json_error(['message' => $result->get_error_message()]);
    }

    wp_send_json_success([
        'message' => __('Fixed!', 'wp-video-embed-cleanup'),
        'post_id' => $post_id,
        'permalink' => get_permalink($post_id),
        'edit_link' => get_edit_post_link($post_id, 'raw')
    ]);
});

/**
 * Add admin menu under Tools
 */
add_action('admin_menu', function() {
    add_management_page(
        __('Video Embed Cleanup', 'wp-video-embed-cleanup'),
        __('Video Embed Cleanup', 'wp-video-embed-cleanup'),
        'manage_options',
        'wp-video-embed-cleanup',
        'vec_admin_page'
    );
});

/**
 * Main admin page
 */
function vec_admin_page() {
    ?>
    <div class="wrap">
        <h1><?php esc_html_e('Video Embed Cleanup', 'wp-video-embed-cleanup'); ?></h1>
        <p style="font-size:1.2em;width:75ch;"><?php esc_html_e('Scan the content editors of your posts, pages and custom post types for Vimeo and YouTube iframe embeds and convert them to clean URLs for correct video embedding in Classic Editor WordPress (pasting the URL on a new, empty line in the Content Editor where the video should appear).', 'wp-video-embed-cleanup'); ?></p>

        <?php
        $action = isset($_GET['vec_action']) ? sanitize_text_field($_GET['vec_action']) : 'scan';

        switch ($action) {
            case 'fix_all':
                if (isset($_GET['_wpnonce']) && wp_verify_nonce($_GET['_wpnonce'], 'vec_fix_all')) {
                    vec_fix_all_posts();
                } else {
                    echo '<div class="notice notice-error"><p>' . esc_html__('Security check failed.', 'wp-video-embed-cleanup') . '</p></div>';
                }
                break;

            default:
                vec_scan_posts();
                break;
        }
        ?>
    </div>
    <?php
}

/**
 * Scan all posts for video embeds
 */
function vec_scan_posts() {
    global $wpdb;

    // Get all public post types that support editor
    $post_types = get_post_types(['public' => true], 'names');
    $post_types_with_editor = array_filter($post_types, function($type) {
        return post_type_supports($type, 'editor');
    });
    $post_types_sql = "'" . implode("','", array_map('esc_sql', $post_types_with_editor)) . "'";

    // Count total posts scanned
    $total_scanned = $wpdb->get_var("
        SELECT COUNT(*)
        FROM {$wpdb->posts}
        WHERE post_status = 'publish'
        AND post_type IN ($post_types_sql)
    ");

    $posts = $wpdb->get_results("
        SELECT ID, post_title, post_content, post_type
        FROM {$wpdb->posts}
        WHERE post_status = 'publish'
        AND post_type IN ($post_types_sql)
        AND (
            post_content LIKE '%player.vimeo.com%'
            OR post_content LIKE '%youtube.com/embed%'
            OR post_content LIKE '%youtube-nocookie.com/embed%'
            OR post_content LIKE '%youtu.be%'
        )
        ORDER BY post_date DESC
    ");

    // Filter to only posts with actual iframe embeds
    $posts_with_issues = [];
    foreach ($posts as $post) {
        $analysis = vec_analyze_content($post->post_content);
        if ($analysis['has_issues']) {
            $posts_with_issues[] = [
                'post' => $post,
                'analysis' => $analysis
            ];
        }
    }

    if (empty($posts_with_issues)) {
        echo '<div class="notice notice-success"><p>' . esc_html__('No video iframe embeds found. All posts are using clean URLs.', 'wp-video-embed-cleanup') . '</p></div>';
        return;
    }

    // Summary
    $total_iframes = 0;
    foreach ($posts_with_issues as $item) {
        $total_iframes += $item['analysis']['total_iframes'];
    }

    $total_posts = count($posts_with_issues);

    // Pattern examples (show before posts list for context)
    vec_show_pattern_examples($posts, $total_scanned);

    // Check settings
    $skip_confirm_fix = get_option('vec_skip_confirm_fix', false);

    // Number of columns (for colspan)
    $col_count = 6; // Post, Type, Video IDs, Issues, Details, View

    // Posts table
    echo '<h2 style="margin-top:30px;">' . esc_html__('Posts to Fix', 'wp-video-embed-cleanup') . '</h2>';

    // Progress counter header
    echo '<div class="vec-status-bar" style="display:flex;align-items:center;gap:2rem;margin:20px 0;">';
    echo '<div class="vec-counters" style="display:flex;gap:20px;font-size:14px;">';
    echo '<span>' . esc_html__('Bad embeds remaining:', 'wp-video-embed-cleanup') . ' <span id="vec-remaining-count"><strong>' . esc_html($total_posts) . '</strong></span></span>';
    echo '<span id="vec-fixed-wrapper" style="display:none;">' . esc_html__('Embeds fixed:', 'wp-video-embed-cleanup') . ' <span id="vec-fixed-count"><strong>0</strong></span></span>';
    echo '</div>';
    echo '</div>';

    // Success message container (hidden by default)
    echo '<div id="vec-all-done" class="notice notice-success" style="display:none;"><p>' . esc_html__('All done! No more embeds to fix.', 'wp-video-embed-cleanup') . '</p></div>';
    echo '<table class="widefat fixed striped vec-posts-table">';
    echo '<thead><tr>';
    echo '<th>' . esc_html__('Post', 'wp-video-embed-cleanup') . '</th>';
    echo '<th>' . esc_html__('Type', 'wp-video-embed-cleanup') . '</th>';
    echo '<th>' . esc_html__('Video IDs', 'wp-video-embed-cleanup') . '</th>';
    echo '<th>' . esc_html__('Issues', 'wp-video-embed-cleanup') . '</th>';
    echo '<th>' . esc_html__('Details', 'wp-video-embed-cleanup') . '</th>';
    echo '<th>' . esc_html__('View in frontend', 'wp-video-embed-cleanup') . '</th>';
    echo '</tr></thead>';
    echo '<tbody>';

    foreach ($posts_with_issues as $item) {
        $post = $item['post'];
        $analysis = $item['analysis'];
        $original = $post->post_content;
        $cleaned = vec_clean_embeds($original);
        $fix_nonce = wp_create_nonce('vec_fix_' . $post->ID);

        // Main row
        echo '<tr class="vec-post-row" data-post-id="' . esc_attr($post->ID) . '">';
        echo '<td><a href="' . esc_url(get_edit_post_link($post->ID)) . '" target="_blank">' . esc_html($post->post_title) . '</a></td>';
        echo '<td>' . esc_html($post->post_type) . '</td>';
        echo '<td style="font-family:monospace;font-size:12px;">' . esc_html(implode(', ', array_slice($analysis['video_ids'], 0, 5)));
        if (count($analysis['video_ids']) > 5) {
            echo ' <em>+' . (count($analysis['video_ids']) - 5) . ' more</em>';
        }
        echo '</td>';
        echo '<td>';
        foreach ($analysis['issues'] as $issue => $count) {
            $bg = '#ffeeba';
            echo '<span style="background:' . $bg . ';padding:2px 6px;margin-right:4px;border-radius:3px;font-size:12px;">' . esc_html($issue) . ' (' . $count . ')</span>';
        }
        echo '</td>';
        echo '<td>';
        echo '<button type="button" class="button button-small vec-toggle-btn" data-post-id="' . esc_attr($post->ID) . '"><span class="vec-toggle-icon">▶</span> ' . esc_html__('Details', 'wp-video-embed-cleanup') . '</button>';
        echo '</td>';
        echo '<td>';
        echo '<a href="' . esc_url(get_permalink($post->ID)) . '" target="_blank">' . esc_html__('View post', 'wp-video-embed-cleanup') . '</a>';
        echo '</td>';
        echo '</tr>';

        // Accordion row (hidden by default)
        echo '<tr class="vec-accordion" data-post-id="' . esc_attr($post->ID) . '" style="display:none;">';
        echo '<td colspan="' . $col_count . '" style="padding:0;background:#fafafa;border-top:none;">';
        echo '<div class="vec-accordion-content" style="padding:15px 20px;">';

        // Post-specific info line
        echo '<div class="vec-accordion-info" style="margin-bottom:15px;font-size:13px;color:#555;">';
        echo '<span><strong>' . esc_html__('Size:', 'wp-video-embed-cleanup') . '</strong> ' . number_format(strlen($original)) . ' → ' . number_format(strlen($cleaned)) . ' ' . esc_html__('chars', 'wp-video-embed-cleanup') . '</span>';
        echo '</div>';

        // Side-by-side diff panels
        echo '<div class="vec-diff-container" data-post-id="' . esc_attr($post->ID) . '">';

        // Original content panel
        echo '<div class="vec-diff-panel">';
        echo '<h4 style="margin:0 0 8px 0;font-size:13px;">' . esc_html__('Original Content', 'wp-video-embed-cleanup') . '</h4>';
        echo '<div class="vec-diff-content vec-diff-original" data-post-id="' . esc_attr($post->ID) . '">';
        echo vec_highlight_problems($original);
        echo '</div>';
        echo '</div>';

        // Cleaned content panel
        echo '<div class="vec-diff-panel">';
        echo '<h4 style="margin:0 0 8px 0;font-size:13px;">' . esc_html__('Cleaned Content', 'wp-video-embed-cleanup') . '</h4>';
        echo '<div class="vec-diff-content vec-diff-cleaned" data-post-id="' . esc_attr($post->ID) . '">';
        echo vec_highlight_replacements($cleaned);
        echo '</div>';
        echo '</div>';

        echo '</div>'; // .vec-diff-container

        // Action buttons
        echo '<div class="vec-accordion-actions" style="margin-top:15px;display:flex;gap:10px;">';
        echo '<button type="button" class="button button-primary vec-apply-btn" data-post-id="' . esc_attr($post->ID) . '" data-nonce="' . esc_attr($fix_nonce) . '">' . esc_html__('Apply Fix', 'wp-video-embed-cleanup') . '</button>';
        echo '<button type="button" class="button vec-close-btn" data-post-id="' . esc_attr($post->ID) . '">' . esc_html__('Close', 'wp-video-embed-cleanup') . '</button>';
        echo '</div>';

        echo '</div>'; // .vec-accordion-content
        echo '</td>';
        echo '</tr>';
    }

    echo '</tbody></table>';

    // Accordion CSS
    ?>
    <style>
        /* Diff container - responsive */
        .vec-diff-container {
            display: flex;
            flex-direction: column;
            gap: 15px;
        }
        @media (min-width: 992px) {
            .vec-diff-container {
                flex-direction: row;
                gap: 15px;
            }
            .vec-diff-panel {
                flex: 1;
                min-width: 0;
            }
        }
        .vec-diff-content {
            background: #fff;
            border: 1px solid #ccc;
            padding: 12px;
            height: 200px;
            overflow: auto;
            font-family: monospace;
            font-size: 2;
            white-space: pre-wrap;
            word-break: break-all;
        }
        /* Row transitions */
        .vec-post-row,
        .vec-accordion {
            transition: opacity 0.5s ease, background 0.3s ease;
        }
        .vec-post-row.vec-fixed {
            background: #f0fff0 !important;
        }
        .vec-post-row.vec-fading,
        .vec-accordion.vec-fading {
            opacity: 0;
        }
        /* Toggle button styling */
        .vec-toggle-btn {
            min-width: 90px;
        }
        .vec-toggle-icon {
            display: inline-block;
            transition: transform 0.2s ease;
        }
        .vec-toggle-btn.vec-open .vec-toggle-icon {
            transform: rotate(90deg);
        }
        /* Accordion info on mobile */
        @media (max-width: 600px) {
            .vec-accordion-info {
                flex-direction: column;
                gap: 5px !important;
            }
        }
    </style>
    <?php

    // JavaScript for toggle, fix, fade-out, and counters
    ?>
    <script>
    (function() {
        var skipConfirm = <?php echo $skip_confirm_fix ? 'true' : 'false'; ?>;
        var remainingCount = <?php echo $total_posts; ?>;
        var fixedCount = 0;

        // Update counter display
        function updateCounters() {
            document.getElementById('vec-remaining-count').textContent = remainingCount;
            document.getElementById('vec-fixed-count').textContent = fixedCount;
            if (fixedCount > 0) {
                document.getElementById('vec-fixed-wrapper').style.display = '';
            }
            if (remainingCount === 0) {
                document.getElementById('vec-all-done').style.display = 'block';
            }
        }

        // Close accordion
        function closeAccordion(postId) {
            var toggleBtn = document.querySelector('.vec-toggle-btn[data-post-id="' + postId + '"]');
            var accordion = document.querySelector('.vec-accordion[data-post-id="' + postId + '"]');
            if (toggleBtn) {
                toggleBtn.classList.remove('vec-open');
            }
            if (accordion) {
                accordion.style.display = 'none';
            }
        }

        // Toggle accordion
        document.querySelectorAll('.vec-toggle-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var postId = this.dataset.postId;
                var accordion = document.querySelector('.vec-accordion[data-post-id="' + postId + '"]');

                if (accordion.style.display === 'none') {
                    // Close any other open accordions
                    document.querySelectorAll('.vec-accordion').forEach(function(acc) {
                        if (acc.dataset.postId !== postId) {
                            acc.style.display = 'none';
                            var otherBtn = document.querySelector('.vec-toggle-btn[data-post-id="' + acc.dataset.postId + '"]');
                            if (otherBtn) otherBtn.classList.remove('vec-open');
                        }
                    });
                    accordion.style.display = 'table-row';
                    this.classList.add('vec-open');

                    // Scroll to first highlighted problem
                    var diffPanel = accordion.querySelector('.vec-diff-original');
                    var firstMark = diffPanel.querySelector('mark');
                    if (firstMark && diffPanel) {
                        // Small delay to ensure accordion is rendered
                        setTimeout(function() {
                            var panelTop = diffPanel.getBoundingClientRect().top + diffPanel.scrollTop;
                            var markTop = firstMark.offsetTop;
                            // Scroll so the mark is near the top with some padding
                            diffPanel.scrollTop = markTop - 20;
                        }, 50);
                    }
                } else {
                    accordion.style.display = 'none';
                    this.classList.remove('vec-open');
                }
            });
        });

        // Close button
        document.querySelectorAll('.vec-close-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                closeAccordion(this.dataset.postId);
            });
        });

        // Apply fix button
        document.querySelectorAll('.vec-apply-btn').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var postId = this.dataset.postId;
                var nonce = this.dataset.nonce;
                var applyBtn = this;
                var postRow = document.querySelector('.vec-post-row[data-post-id="' + postId + '"]');
                var accordion = document.querySelector('.vec-accordion[data-post-id="' + postId + '"]');

                if (!skipConfirm && !confirm('<?php echo esc_js(__('Fix this post? This will update the database.', 'wp-video-embed-cleanup')); ?>')) {
                    return;
                }

                // Show loading state
                applyBtn.disabled = true;
                applyBtn.textContent = '<?php echo esc_js(__('Fixing...', 'wp-video-embed-cleanup')); ?>';

                fetch(ajaxurl, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: 'action=vec_fix_post&post_id=' + postId + '&_wpnonce=' + nonce
                })
                .then(function(response) { return response.json(); })
                .then(function(data) {
                    if (data.success) {
                        // Update counters
                        remainingCount--;
                        fixedCount++;
                        updateCounters();

                        // Close accordion first
                        closeAccordion(postId);

                        // Mark row as fixed briefly
                        postRow.classList.add('vec-fixed');

                        // After short delay, fade out and remove
                        setTimeout(function() {
                            postRow.classList.add('vec-fading');
                            accordion.classList.add('vec-fading');

                            setTimeout(function() {
                                postRow.remove();
                                accordion.remove();
                            }, 500);
                        }, 300);
                    } else {
                        applyBtn.disabled = false;
                        applyBtn.textContent = '<?php echo esc_js(__('Apply Fix', 'wp-video-embed-cleanup')); ?>';
                        alert('<?php echo esc_js(__('Error fixing post', 'wp-video-embed-cleanup')); ?>');
                    }
                })
                .catch(function() {
                    applyBtn.disabled = false;
                    applyBtn.textContent = '<?php echo esc_js(__('Apply Fix', 'wp-video-embed-cleanup')); ?>';
                    alert('<?php echo esc_js(__('Error fixing post', 'wp-video-embed-cleanup')); ?>');
                });
            });
        });

        // Synchronized scrolling between diff panels
        document.querySelectorAll('.vec-diff-container').forEach(function(container) {
            var postId = container.dataset.postId;
            var original = container.querySelector('.vec-diff-original');
            var cleaned = container.querySelector('.vec-diff-cleaned');
            var isSyncing = false;

            function syncScroll(source, target) {
                if (isSyncing) return;
                isSyncing = true;
                target.scrollTop = source.scrollTop;
                target.scrollLeft = source.scrollLeft;
                isSyncing = false;
            }

            original.addEventListener('scroll', function() {
                syncScroll(original, cleaned);
            });

            cleaned.addEventListener('scroll', function() {
                syncScroll(cleaned, original);
            });
        });
    })();
    </script>
    <?php

    // Fix All button
    $fix_all_url = wp_nonce_url(
        admin_url('tools.php?page=video-embed-cleanup&vec_action=fix_all'),
        'vec_fix_all'
    );
    echo '<p style="margin-top:20px;">';
    echo '<a href="' . esc_url($fix_all_url) . '" class="button button-primary" onclick="return confirm(\'' . esc_js(__('Are you sure you want to fix all posts? This will update the database. Make a backup first!', 'wp-video-embed-cleanup')) . '\');">';
    esc_html_e('Fix All Posts', 'wp-video-embed-cleanup');
    echo '</a>';
    echo '</p>';

    // Settings section
    echo '<h2 style="margin-top:30px;">' . esc_html__('Settings', 'wp-video-embed-cleanup') . '</h2>';
    echo '<div style="display:flex;flex-direction:column;gap:10px;">';
    echo '<label>';
    echo '<input type="checkbox" id="vec-skip-confirm-fix" ' . checked($skip_confirm_fix, true, false) . '> ';
    echo esc_html__('Skip confirmation dialogs when applying fixes', 'wp-video-embed-cleanup');
    echo '</label>';
    echo '</div>';
    echo '<p style="margin-top:15px;">';
    echo '<button type="button" id="vec-save-settings" class="button button-primary">' . esc_html__('Save Settings', 'wp-video-embed-cleanup') . '</button>';
    echo '</p>';

    // JavaScript to save settings
    echo '<script>
        document.getElementById("vec-save-settings").addEventListener("click", function() {
            var btn = this;
            btn.disabled = true;
            btn.textContent = "' . esc_js(__('Saving...', 'wp-video-embed-cleanup')) . '";

            var skipFix = document.getElementById("vec-skip-confirm-fix").checked ? 1 : 0;

            fetch(ajaxurl, {
                method: "POST",
                headers: {"Content-Type": "application/x-www-form-urlencoded"},
                body: "action=vec_save_settings&skip_fix=" + skipFix + "&_wpnonce=' . wp_create_nonce('vec_save_settings') . '"
            })
            .then(function(response) { return response.json(); })
            .then(function(data) {
                if (data.success) {
                    location.reload();
                } else {
                    btn.disabled = false;
                    btn.textContent = "' . esc_js(__('Save Settings', 'wp-video-embed-cleanup')) . '";
                    alert("' . esc_js(__('Error saving settings', 'wp-video-embed-cleanup')) . '");
                }
            })
            .catch(function() {
                btn.disabled = false;
                btn.textContent = "' . esc_js(__('Save Settings', 'wp-video-embed-cleanup')) . '";
                alert("' . esc_js(__('Error saving settings', 'wp-video-embed-cleanup')) . '");
            });
        });
    </script>';
}

/**
 * Show examples of detected patterns
 */
function vec_show_pattern_examples($posts, $total_scanned) {
    $all_patterns = [];

    foreach ($posts as $post) {
        $patterns = vec_detect_patterns($post->post_content);
        foreach ($patterns as $pattern) {
            $key = $pattern['type'];
            if (!isset($all_patterns[$key])) {
                $all_patterns[$key] = [
                    'count' => 0,
                    'example' => $pattern['example']
                ];
            }
            $all_patterns[$key]['count']++;
        }
    }

    if (empty($all_patterns)) {
        return;
    }

    echo '<h2 style="margin-top:30px;">' . sprintf(
        /* translators: %s: number of posts scanned */
        esc_html__('Embed Patterns Detected from %s posts scanned', 'wp-video-embed-cleanup'),
        '<strong>' . esc_html(number_format($total_scanned)) . '</strong>'
    ) . '</h2>';

    echo '<table class="widefat fixed striped">';
    echo '<thead><tr>';
    echo '<th style="width:200px;">' . esc_html__('Pattern Type', 'wp-video-embed-cleanup') . '</th>';
    echo '<th style="width:60px;">' . esc_html__('Count', 'wp-video-embed-cleanup') . '</th>';
    echo '<th>' . esc_html__('Example', 'wp-video-embed-cleanup') . '</th>';
    echo '</tr></thead>';
    echo '<tbody>';

    foreach ($all_patterns as $type => $info) {
        echo '<tr>';
        echo '<td>' . esc_html($type) . '</td>';
        echo '<td>' . esc_html($info['count']) . '</td>';
        echo '<td><code style="font-size:12px;word-break:break-all;">' . esc_html(substr($info['example'], 0, 150)) . '...</code></td>';
        echo '</tr>';
    }

    echo '</tbody></table>';
}

/**
 * Analyze content for video embeds
 */
function vec_analyze_content($content) {
    $video_ids = [];
    $issues = [];
    $total_iframes = 0;

    // Vimeo iframes
    if (preg_match_all('/<iframe[^>]*player\.vimeo\.com\/video\/(\d+)[^>]*>/i', $content, $matches)) {
        $video_ids = array_merge($video_ids, array_map(function($id) { return 'vimeo:' . $id; }, $matches[1]));
        $issues['Vimeo iframe'] = count($matches[0]);
        $total_iframes += count($matches[0]);
    }

    // YouTube iframes (youtube.com/embed)
    if (preg_match_all('/<iframe[^>]*youtube\.com\/embed\/([a-zA-Z0-9_-]+)[^>]*>/i', $content, $matches)) {
        $video_ids = array_merge($video_ids, array_map(function($id) { return 'yt:' . $id; }, $matches[1]));
        $issues['YouTube iframe'] = count($matches[0]);
        $total_iframes += count($matches[0]);
    }

    // YouTube nocookie iframes
    if (preg_match_all('/<iframe[^>]*youtube-nocookie\.com\/embed\/([a-zA-Z0-9_-]+)[^>]*>/i', $content, $matches)) {
        $video_ids = array_merge($video_ids, array_map(function($id) { return 'yt:' . $id; }, $matches[1]));
        $issues['YouTube nocookie iframe'] = count($matches[0]);
        $total_iframes += count($matches[0]);
    }

    // Vimeo player.js scripts
    if (preg_match_all('/<script[^>]*player\.vimeo\.com[^>]*>/i', $content, $matches)) {
        $issues['Vimeo script'] = count($matches[0]);
    }

    return [
        'video_ids' => array_unique($video_ids),
        'issues' => $issues,
        'total_iframes' => $total_iframes,
        'has_issues' => $total_iframes > 0
    ];
}

/**
 * Detect embed patterns for display
 */
function vec_detect_patterns($content) {
    $patterns = [];

    // Vimeo responsive wrapper
    if (preg_match('/<div[^>]*style=["\'][^"\']*padding[^"\']*56\.25%[^"\']*["\'][^>]*>.*?<iframe[^>]*vimeo/is', $content, $match)) {
        $patterns[] = [
            'type' => 'Vimeo responsive wrapper + iframe',
            'example' => $match[0]
        ];
    }

    // Vimeo standalone iframe
    if (preg_match('/<iframe[^>]*player\.vimeo\.com[^>]*>/i', $content, $match)) {
        $patterns[] = [
            'type' => 'Vimeo iframe',
            'example' => $match[0]
        ];
    }

    // YouTube responsive wrapper
    if (preg_match('/<div[^>]*style=["\'][^"\']*padding[^"\']*56\.25%[^"\']*["\'][^>]*>.*?<iframe[^>]*youtube/is', $content, $match)) {
        $patterns[] = [
            'type' => 'YouTube responsive wrapper + iframe',
            'example' => $match[0]
        ];
    }

    // YouTube standalone iframe
    if (preg_match('/<iframe[^>]*youtube\.com\/embed[^>]*>/i', $content, $match)) {
        $patterns[] = [
            'type' => 'YouTube iframe',
            'example' => $match[0]
        ];
    }

    // YouTube nocookie iframe
    if (preg_match('/<iframe[^>]*youtube-nocookie\.com\/embed[^>]*>/i', $content, $match)) {
        $patterns[] = [
            'type' => 'YouTube nocookie iframe',
            'example' => $match[0]
        ];
    }

    // Vimeo script
    if (preg_match('/<script[^>]*player\.vimeo\.com[^>]*>/i', $content, $match)) {
        $patterns[] = [
            'type' => 'Vimeo player.js script',
            'example' => $match[0]
        ];
    }

    return $patterns;
}

/**
 * Highlight problematic embeds in original content
 */
function vec_highlight_problems($content) {
    // Highlight BEFORE escaping, using placeholder markers
    $marker_start = '###VEC_MARK_START###';
    $marker_end = '###VEC_MARK_END###';

    // Patterns to highlight (on raw HTML)
    $patterns = [
        // Vimeo responsive wrapper + iframe + closing div
        '/<div[^>]*style=[^>]*padding[^>]*56\.25%[^>]*>.*?<iframe[^>]*player\.vimeo\.com[^>]*><\/iframe>\s*<\/div>/is',
        // Vimeo standalone iframe
        '/<iframe[^>]*player\.vimeo\.com\/video\/\d+[^>]*><\/iframe>/is',
        // Vimeo script
        '/<script[^>]*player\.vimeo\.com[^>]*><\/script>/is',
        // YouTube responsive wrapper + iframe + closing div
        '/<div[^>]*style=[^>]*padding[^>]*56\.25%[^>]*>.*?<iframe[^>]*youtube\.com\/embed[^>]*><\/iframe>\s*<\/div>/is',
        // YouTube standalone iframe
        '/<iframe[^>]*youtube\.com\/embed\/[a-zA-Z0-9_-]+[^>]*><\/iframe>/is',
        // YouTube nocookie responsive wrapper + iframe + closing div
        '/<div[^>]*style=[^>]*padding[^>]*56\.25%[^>]*>.*?<iframe[^>]*youtube-nocookie\.com\/embed[^>]*><\/iframe>\s*<\/div>/is',
        // YouTube nocookie standalone iframe
        '/<iframe[^>]*youtube-nocookie\.com\/embed\/[a-zA-Z0-9_-]+[^>]*><\/iframe>/is',
    ];

    foreach ($patterns as $pattern) {
        $content = preg_replace($pattern, $marker_start . '$0' . $marker_end, $content);
    }

    // Now escape HTML
    $content = esc_html($content);

    // Replace markers with actual highlight markup
    $content = str_replace(
        [$marker_start, $marker_end],
        ['<mark style="background:#ffcccc;padding:2px 0;">', '</mark>'],
        $content
    );

    return $content;
}

/**
 * Highlight replacement URLs in cleaned content
 */
function vec_highlight_replacements($content) {
    // Escape HTML first
    $content = esc_html($content);

    // Highlight Vimeo URLs - only standalone URLs (at start of line or after whitespace, not inside tags)
    // Match URLs with optional ?h= query parameter for unlisted videos
    $content = preg_replace(
        '/(^|\n)(https:\/\/vimeo\.com\/\d+(?:\?h=[a-zA-Z0-9]+)?)(\n|$)/m',
        '$1<mark style="background:#ccffcc;padding:2px 4px;">$2</mark>$3',
        $content
    );

    // Highlight YouTube URLs - only standalone URLs
    $content = preg_replace(
        '/(^|\n)(https:\/\/www\.youtube\.com\/watch\?v=[a-zA-Z0-9_-]+)(\n|$)/m',
        '$1<mark style="background:#ccffcc;padding:2px 4px;">$2</mark>$3',
        $content
    );

    return $content;
}

/**
 * Callback to convert Vimeo embed URL to clean URL
 */
function vec_vimeo_url_callback($matches) {
    $src_url = $matches[1];

    // Extract video ID
    if (preg_match('/player\.vimeo\.com\/video\/(\d+)/', $src_url, $id_match)) {
        $video_id = $id_match[1];
    } else {
        return $matches[0]; // Return original if no ID found
    }

    // Extract hash parameter if present
    $hash = '';
    if (preg_match('/[?&]h=([a-zA-Z0-9]+)/', $src_url, $hash_match)) {
        $hash = $hash_match[1];
    }

    if ($hash) {
        return "\nhttps://vimeo.com/$video_id?h=$hash\n";
    }
    return "\nhttps://vimeo.com/$video_id\n";
}

/**
 * Clean video embeds from content
 */
function vec_clean_embeds($content) {
    // ===================
    // VIMEO CLEANUP
    // ===================

    // Vimeo: responsive wrapper div with iframe (extract src URL, then parse)
    $content = preg_replace_callback(
        '/<div[^>]*style=["\'][^"\']*padding[:\s]*56\.25%[^"\']*["\'][^>]*>\s*<iframe[^>]*src=["\']([^"\']+player\.vimeo\.com\/video\/[^"\']+)["\'][^>]*><\/iframe>\s*<\/div>/is',
        'vec_vimeo_url_callback',
        $content
    );

    // Vimeo: standalone iframe (extract src URL, then parse)
    $content = preg_replace_callback(
        '/<iframe[^>]*src=["\']([^"\']+player\.vimeo\.com\/video\/[^"\']+)["\'][^>]*><\/iframe>/is',
        'vec_vimeo_url_callback',
        $content
    );

    // Vimeo: player.js script tags
    $content = preg_replace(
        '/<script[^>]*player\.vimeo\.com\/api\/player\.js[^>]*><\/script>/is',
        '',
        $content
    );

    // ===================
    // YOUTUBE CLEANUP
    // ===================

    // YouTube: responsive wrapper div with iframe
    $content = preg_replace(
        '/<div[^>]*style=["\'][^"\']*padding[:\s]*56\.25%[^"\']*["\'][^>]*>\s*<iframe[^>]*youtube\.com\/embed\/([a-zA-Z0-9_-]+)[^>]*><\/iframe>\s*<\/div>/is',
        "\nhttps://www.youtube.com/watch?v=$1\n",
        $content
    );

    // YouTube: standalone iframe
    $content = preg_replace(
        '/<iframe[^>]*youtube\.com\/embed\/([a-zA-Z0-9_-]+)[^>]*><\/iframe>/is',
        "\nhttps://www.youtube.com/watch?v=$1\n",
        $content
    );

    // YouTube nocookie: responsive wrapper div with iframe
    $content = preg_replace(
        '/<div[^>]*style=["\'][^"\']*padding[:\s]*56\.25%[^"\']*["\'][^>]*>\s*<iframe[^>]*youtube-nocookie\.com\/embed\/([a-zA-Z0-9_-]+)[^>]*><\/iframe>\s*<\/div>/is',
        "\nhttps://www.youtube.com/watch?v=$1\n",
        $content
    );

    // YouTube nocookie: standalone iframe
    $content = preg_replace(
        '/<iframe[^>]*youtube-nocookie\.com\/embed\/([a-zA-Z0-9_-]+)[^>]*><\/iframe>/is',
        "\nhttps://www.youtube.com/watch?v=$1\n",
        $content
    );

    // ===================
    // FINAL CLEANUP
    // ===================

    // Clean up extra whitespace/newlines (3+ newlines become 2)
    $content = preg_replace('/\n{3,}/', "\n\n", $content);

    return trim($content);
}

/**
 * Fix all posts with video embeds
 */
function vec_fix_all_posts() {
    global $wpdb;

    // Get all public post types that support editor
    $post_types = get_post_types(['public' => true], 'names');
    $post_types_with_editor = array_filter($post_types, function($type) {
        return post_type_supports($type, 'editor');
    });
    $post_types_sql = "'" . implode("','", array_map('esc_sql', $post_types_with_editor)) . "'";

    $posts = $wpdb->get_results("
        SELECT ID, post_content
        FROM {$wpdb->posts}
        WHERE post_status = 'publish'
        AND post_type IN ($post_types_sql)
        AND (
            post_content LIKE '%player.vimeo.com%'
            OR post_content LIKE '%youtube.com/embed%'
            OR post_content LIKE '%youtube-nocookie.com/embed%'
        )
    ");

    $fixed = 0;
    $errors = 0;

    foreach ($posts as $post) {
        $analysis = vec_analyze_content($post->post_content);

        if (!$analysis['has_issues']) {
            continue;
        }

        $cleaned = vec_clean_embeds($post->post_content);

        $result = wp_update_post([
            'ID' => $post->ID,
            'post_content' => $cleaned
        ]);

        if (is_wp_error($result)) {
            $errors++;
        } else {
            $fixed++;
        }
    }

    if ($errors > 0) {
        echo '<div class="notice notice-warning"><p>';
        printf(
            esc_html__('Fixed %1$d posts with %2$d errors.', 'wp-video-embed-cleanup'),
            $fixed,
            $errors
        );
        echo '</p></div>';
    } else {
        echo '<div class="notice notice-success"><p>';
        printf(
            esc_html__('Successfully fixed %d posts!', 'wp-video-embed-cleanup'),
            $fixed
        );
        echo '</p></div>';
    }

    echo '<p><a href="' . esc_url(admin_url('tools.php?page=video-embed-cleanup')) . '" class="button button-primary">' . esc_html__('Run Scan Again', 'wp-video-embed-cleanup') . '</a></p>';
}
