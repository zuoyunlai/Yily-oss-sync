<?php
/**
 * Plugin Name: Yily-OSS-Sync
 * Plugin URI: https://www.yily.top
 * Description: 媒体库上传/删除时自动同步到阿里云OSS，支持CDN加速、批量同步和URL修复。
 * Version: 1.3.0
 * Author: 左运来
 * Author URI: https://www.zuoyunlai.com
 * Text Domain: zuoyunlai-oss-sync
 * Domain Path: /languages
 * Requires at least: 5.0
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) {
    exit;
}

// Plugin constants
define('ZOSS_PLUGIN_VERSION', '1.3.0');
define('ZOSS_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('ZOSS_PLUGIN_URL', plugin_dir_url(__FILE__));
define('ZOSS_PLUGIN_BASENAME', plugin_basename(__FILE__));

/**
 * Main plugin class
 */
final class ZuoYunLai_OSS_Sync {

    private static ?ZuoYunLai_OSS_Sync $instance = null;
    public static function get_instance(): ZuoYunLai_OSS_Sync {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->autoload();
        $this->init_hooks();
    }

    private function autoload(): void {
        require_once ZOSS_PLUGIN_DIR . 'includes/class-oss-handler.php';
        require_once ZOSS_PLUGIN_DIR . 'includes/class-admin-settings.php';
    }

    private function init_hooks(): void {
        // Upload hooks
        // add_filter('wp_generate_attachment_metadata', [$this, 'on_upload_sync'], 99, 2);
        // add_action('delete_attachment',             [$this, 'on_delete_sync'], 99);

        // Admin hooks
        add_action('admin_menu',   [$this, 'add_admin_menu']);
        add_action('admin_init',  [$this, 'register_settings']);

        // AJAX endpoints
        add_action('wp_ajax_zoss_sync_all_media',   [$this, 'ajax_sync_all_media']);
        add_action('wp_ajax_zoss_sync_single',       [$this, 'ajax_sync_single']);
        add_action('wp_ajax_zoss_sync_progress',     [$this, 'ajax_sync_progress']);
        add_action('wp_ajax_zoss_test_connection',   [$this, 'ajax_test_connection']);
        // REST API routes (primary - more reliable behind proxies/CDN)
        add_action('rest_api_init', [$this, 'register_rest_routes']);

        // Cron hook for actual background sync
        add_action('zoss_do_bulk_sync', [$this, 'do_bulk_sync_cron']);

        // Replace attachment URL with OSS URL when synced
        add_filter('wp_get_attachment_url',      [$this, 'filter_attachment_url'],      10, 2);
        // add_filter('wp_get_attachment_metadata', [$this, 'filter_attachment_metadata'], 10, 2);
        add_filter('rest_prepare_attachment',     [$this, 'filter_rest_attachment'],   10, 2);
        // add_filter('wp_calculate_image_srcset',  [$this, 'filter_image_srcset'],       10, 1);

        // Replace local upload URLs with CDN — output buffer for full-page coverage
        // (covers featured images, content images, sidebar, widgets, etc.)
        add_action('template_redirect',          [$this, 'start_cdn_buffer'],           1);

        // Admin notice for missing SDK
        add_action('admin_notices', [$this, 'check_sdk_status']);

        // Plugin activation/deactivation
        register_activation_hook(__FILE__,   [$this, 'activate']);
        register_deactivation_hook(__FILE__, [$this, 'deactivate']);
    }

    public function check_sdk_status(): void {
        // No SDK required — plugin uses native HTTP for OSS API
        // Check if autoload exists; if not, show admin notice
        $autoload = ZOSS_PLUGIN_DIR . 'vendor/autoload.php';
        if (!file_exists($autoload)) {
            return; // No SDK needed, skip
        }
    }

    public function register_rest_routes(): void {
        register_rest_route('zoss/v1', '/bulk-sync/start', [
            'methods'             => 'POST',
            'callback'            => [$this, 'rest_bulk_sync_start'],
            'permission_callback' => function() { return current_user_can('manage_options'); },
        ]);
        register_rest_route('zoss/v1', '/bulk-sync/progress', [
            'methods'             => 'GET',
            'callback'            => [$this, 'rest_bulk_sync_progress'],
            'permission_callback' => function() { return current_user_can('manage_options'); },
        ]);
    }

    // ---- REST Callbacks ----
    public function rest_bulk_sync_start(WP_REST_Request $request): WP_Rest_Response {
        // Permission check done via permission_callback above (current_user_can)
        // No manual nonce verification needed - REST API handles X-WP-Nonce automatically

        $settings = $this->get_settings();
        if (empty($settings['enabled'])) {
            return new WP_Rest_Response(['success' => false, 'message' => '同步未开启，请先在设置中开启。'], 400);
        }
        $handler = ZuoYunLai_OSS_Handler::get_instance($settings);
        if (!$handler->is_ready()) {
            return new WP_Rest_Response(['success' => false, 'message' => 'OSS未就绪，请检查配置（' . ($handler->get_error() ?: '未知错误') . '）'], 400);
        }

        update_option('zoss_bulk_sync_status', [
            'running'  => 1, 'total' => 0, 'done' => 0, 'failed' => 0,
            'started' => current_time('mysql'), 'message' => '批量同步已启动…',
        ]);
        set_transient('zoss_sync_settings', $settings, HOUR_IN_SECONDS * 2);
        set_transient('zoss_bulk_sync_running', 1, HOUR_IN_SECONDS * 2);

        if (!wp_next_scheduled('zoss_do_bulk_sync')) {
            wp_schedule_single_event(time() + 3, 'zoss_do_bulk_sync');
        }

        return new WP_Rest_Response([
            'success' => true,
            'message' => '批量同步已在后台启动，请稍后刷新本页面查看进度。',
        ], 200);
    }

    public function rest_bulk_sync_progress(WP_REST_Request $request): WP_Rest_Response {
        // Permission check done via permission_callback above (current_user_can)
        $status = get_option('zoss_bulk_sync_status', null);
        if (!$status) {
            return new WP_Rest_Response(['running' => 0, 'done' => 0, 'failed' => 0, 'message' => '未在执行同步'], 200);
        }
        return new WP_Rest_Response($status, 200);
    }

    // ---- Cron: Actual Bulk Sync Worker ----
    public function do_bulk_sync_cron(): void {
        $settings = get_transient('zoss_sync_settings');
        if (!$settings) {
            update_option('zoss_bulk_sync_status', [
                'running' => 0,
                'done'    => 0,
                'failed'  => 0,
                'message' => '同步配置已过期，请重新点击批量同步',
            ]);
            return;
        }

        $handler = ZuoYunLai_OSS_Handler::get_instance($settings);
        if (!$handler->is_ready()) {
            update_option('zoss_bulk_sync_status', [
                'running' => 0,
                'done'    => 0,
                'failed'  => 0,
                'message' => 'OSS未就绪: ' . ($handler->get_error() ?: '配置无效'),
            ]);
            return;
        }

        // Count total unsynced image attachments
        global $wpdb;
        $total = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM $wpdb->posts \n" .
            "WHERE post_type = 'attachment' \n" .
            "  AND post_mime_type LIKE 'image%' \n" .
            "  AND ID NOT IN (\n" .
            "    SELECT post_id FROM $wpdb->postmeta \n" .
            "    WHERE meta_key = '_zoss_sync_status' AND meta_value = 'synced'\n" .
            "  )"
        );

        if ($total === 0) {
            update_option('zoss_bulk_sync_status', [
                'running' => 0,
                'total'   => 0,
                'done'    => 0,
                'failed'  => 0,
                'message' => '✅ 所有图片均已同步，无需重复操作',
            ]);
            update_option('zoss_last_bulk_sync', current_time('mysql'));
            return;
        }

        // Update status with total count
        $status = get_option('zoss_bulk_sync_status', []);
        $status['total'] = $total;
        $status['message'] = "准备同步 {$total} 个文件…";
        update_option('zoss_bulk_sync_status', $status);

        // Process in batches of 5
        $batch_size = 5;
        $done    = (int) ($status['done'] ?? 0);
        $failed  = (int) ($status['failed'] ?? 0);
        $upload_dir = wp_upload_dir();

        while ($done + $failed < $total) {
            // Re-check running flag
            if (!get_transient('zoss_bulk_sync_running')) {
                break;
            }

            $attachments = $wpdb->get_results($wpdb->prepare(
                "SELECT ID FROM $wpdb->posts \n" .
                "WHERE post_type = 'attachment' \n" .
                "  AND post_mime_type LIKE 'image%' \n" .
                "  AND ID NOT IN (\n" .
                "    SELECT post_id FROM $wpdb->postmeta \n" .
                "    WHERE meta_key = '_zoss_sync_status' AND meta_value = 'synced'\n" .
                "  ) \n" .
                "LIMIT %d",
                $batch_size
            ), ARRAY_A);

            if (empty($attachments)) {
                break;
            }

            foreach ($attachments as $row) {
                $attachment_id = (int) $row['ID'];
                $file_path = get_attached_file($attachment_id);

                if (!$file_path || !file_exists($file_path)) {
                    $failed++;
                    continue;
                }

                $relative_path = str_replace($upload_dir['basedir'] . '/', '', $file_path);
                $oss_key = ltrim($settings['prefix'] . $relative_path, '/');

                $result = $handler->upload_file($file_path, $oss_key);

                if (is_wp_error($result)) {
                    $failed++;
                    update_post_meta($attachment_id, '_zoss_sync_status', 'failed');
                    update_post_meta($attachment_id, '_zoss_sync_error', $result->get_error_message());
                } else {
                    $done++;
                    update_post_meta($attachment_id, '_zoss_sync_status', 'synced');
                    update_post_meta($attachment_id, '_zoss_oss_key', $oss_key);
                    update_post_meta($attachment_id, '_zoss_oss_url', $handler->get_oss_url($oss_key));
                }
            }

            // Update progress
            update_option('zoss_bulk_sync_status', [
                'running'  => 1,
                'total'    => $total,
                'done'     => $done,
                'failed'   => $failed,
                'started'  => $status['started'],
                'message'  => sprintf('已同步 %d/%d（失败 %d）', $done, $total, $failed),
            ]);

            // Schedule next batch (give server a breath)
            if ($done + $failed < $total) {
                wp_schedule_single_event(time() + 2, 'zoss_do_bulk_sync');
                return; // Let next cron run handle next batch
            }
        }

        // All done
        update_option('zoss_bulk_sync_status', [
            'running' => 0,
            'total'   => $total,
            'done'    => $done,
            'failed'  => $failed,
            'message' => sprintf('✅ 批量同步完成！成功 %d 个，失败 %d 个', $done, $failed),
        ]);
        update_option('zoss_last_bulk_sync', current_time('mysql'));
        delete_transient('zoss_bulk_sync_running');
    }

    public function rest_single_sync(WP_REST_Request $request): WP_Rest_Response {
        $attachment_id = (int) $request->get_param('attachment_id');
        if (!$attachment_id) {
            return new WP_Rest_Response(['success' => false, 'message' => '无效的文章ID'], 400);
        }
        $settings = $this->get_settings();
        $handler  = ZuoYunLai_OSS_Handler::get_instance($settings);
        $file_path = get_attached_file($attachment_id);
        if (!$file_path) {
            return new WP_Rest_Response(['success' => false, 'message' => '文件不存在'], 400);
        }
        $upload_dir = wp_upload_dir();
        $oss_key   = ltrim($settings['prefix'] . str_replace($upload_dir['basedir'] . '/', '', $file_path), '/');
        $result    = $handler->upload_file($file_path, $oss_key);
        if (is_wp_error($result)) {
            return new WP_Rest_Response(['success' => false, 'message' => $result->get_error_message()], 400);
        }
        update_post_meta($attachment_id, '_zoss_sync_status', 'synced');
        update_post_meta($attachment_id, '_zoss_oss_key', $oss_key);
        update_post_meta($attachment_id, '_zoss_oss_url', $handler->get_oss_url($oss_key));
        return new WP_Rest_Response(['success' => true, 'message' => '同步成功', 'oss_url' => $handler->get_oss_url($oss_key)], 200);
    }

    public function activate(): void {
        update_option('zoss_version', ZOSS_PLUGIN_VERSION);
        // Set default options if not set
        add_option('zoss_settings', [
            'enabled'        => 0,
            'access_key_id'  => '',
            'access_secret'  => '',
            'bucket'         => '',
            'endpoint'       => '',
            'prefix'         => 'wp-content/uploads/',
            'cdn_domain'     => '',
        ]);
        // Clear any stuck transients
        delete_transient('zoss_sdk_error');
    }

    public function deactivate(): void {
        wp_clear_scheduled_hook('zoss_daily_sync');
    }

    // ------------------------------------------------------------------
    // Upload: intercept newly uploaded attachment and push to OSS
    // ------------------------------------------------------------------
    public function on_upload_sync(array $metadata, string $attachment_id): array {
        $settings = $this->get_settings();
        if (empty($settings['enabled'])) {
            return $metadata;
        }

        $handler = ZuoYunLai_OSS_Handler::get_instance($settings);
        if (!$handler->is_ready()) {
            return $metadata;
        }

        $upload_dir = wp_upload_dir();
        $file_path  = get_attached_file($attachment_id);

        if (!$file_path || !file_exists($file_path)) {
            return $metadata;
        }

        // Determine OSS key (relative path from upload base)
        $relative_path = str_replace($upload_dir['basedir'] . '/', '', $file_path);
        $oss_key = ltrim($settings['prefix'] . $relative_path, '/');

        $result = $handler->upload_file($file_path, $oss_key);

        if (is_wp_error($result)) {
            // Log error but don't block the upload
            error_log('[ZOSS Sync] Upload failed: ' . $result->get_error_message());
            update_post_meta($attachment_id, '_zoss_sync_status', 'failed');
            update_post_meta($attachment_id, '_zoss_sync_error', $result->get_error_message());
        } else {
            update_post_meta($attachment_id, '_zoss_sync_status', 'synced');
            update_post_meta($attachment_id, '_zoss_oss_key', $oss_key);
            update_post_meta($attachment_id, '_zoss_oss_url', $handler->get_oss_url($oss_key));
        }

        // Also sync thumbnail sizes
        if (!empty($metadata['sizes'])) {
            $base_file = get_attached_file($attachment_id);
            $base_dir  = dirname($base_file);
            foreach ($metadata['sizes'] as $size => $size_data) {
                $size_file = $base_dir . '/' . $size_data['file'];
                if (file_exists($size_file)) {
                    $size_key = ltrim($settings['prefix'] . str_replace($upload_dir['basedir'] . '/', '', $size_file), '/');
                    $handler->upload_file($size_file, $size_key);
                }
            }
        }

        return $metadata;
    }

    // ------------------------------------------------------------------
    // Delete: remove from OSS when attachment is deleted
    // ------------------------------------------------------------------
    public function on_delete_sync(int $attachment_id): void {
        $settings = $this->get_settings();
        if (empty($settings['enabled'])) {
            return;
        }

        $oss_key = get_post_meta($attachment_id, '_zoss_oss_key', true);
        if (!$oss_key) {
            // Try to reconstruct key from file path
            $file_path = get_attached_file($attachment_id);
            if ($file_path) {
                $upload_dir   = wp_upload_dir();
                $oss_key = ltrim($settings['prefix'] . str_replace($upload_dir['basedir'] . '/', '', $file_path), '/');
            }
        }

        if (!$oss_key) {
            return;
        }

        $handler = ZuoYunLai_OSS_Handler::get_instance($settings);
        if (!$handler->is_ready()) {
            return;
        }

        $handler->delete_file($oss_key);
        delete_post_meta($attachment_id, '_zoss_sync_status');
        delete_post_meta($attachment_id, '_zoss_oss_key');
        delete_post_meta($attachment_id, '_zoss_oss_url');

        // Also try to delete associated thumbnail sizes
        $metadata = wp_get_attachment_metadata($attachment_id);
        if (!empty($metadata['sizes'])) {
            $base_file = get_attached_file($attachment_id);
            $base_dir  = dirname($base_file);
            foreach ($metadata['sizes'] as $size => $size_data) {
                $size_file = $base_dir . '/' . $size_data['file'];
                if (file_exists($size_file)) {
                    $size_key = ltrim($settings['prefix'] . str_replace($upload_dir['basedir'] . '/', '', $size_file), '/');
                    $handler->delete_file($size_key);
                }
            }
        }
    }

    // ------------------------------------------------------------------
    // Admin Menu
    // ------------------------------------------------------------------
    public function add_admin_menu(): void {
        add_options_page(
            'Yily-OSS-Sync 设置',
            'OSS同步',
            'manage_options',
            'zuoyunlai-oss-sync',
            [ZuoYunLai_OSS_Admin_Settings::class, 'render_settings_page']
        );
    }

    public function register_settings(): void {
        register_setting('zoss_settings_group', 'zoss_settings', [
            'sanitize_callback' => [$this, 'sanitize_settings'],
        ]);

        add_settings_section('zoss_main', 'OSS连接配置', function() { return ''; }, 'zoss_settings');

        $fields = [
            'enabled'        => ['开启同步',         'checkbox'],
            'access_key_id'  => ['AccessKey ID',     'text'],
            'access_secret'  => ['AccessKey Secret', 'password'],
            'bucket'         => ['Bucket名称',       'text'],
            'endpoint'       => ['Endpoint',          'text'],
            'prefix'         => ['保存路径前缀',      'text'],
            'cdn_domain'     => ['CDN加速域名',      'text'],
        ];

        foreach ($fields as $key => $args) {
            [$label, $type] = $args;
            add_settings_field(
                "zoss_{$key}",
                __($label, 'zuoyunlai-oss-sync'),
                function($key, $type) { $this->render_field($key, $type); },
                'zoss_settings',
                'zoss_main'
            );
        }
    }

    private function render_field(string $key, string $type): void {
        $settings = $this->get_settings();
        $value    = $settings[$key] ?? '';
        $name     = "zoss_settings[{$key}]";
        $id       = "zoss_{$key}";

        switch ($type) {
            case 'checkbox':
                echo "<input type='checkbox' id='{$id}' name='{$name}' value='1'" .
                     checked(1, $value, false) . " />";
                break;
            case 'password':
                echo "<input type='password' id='{$id}' name='{$name}' value='" .
                     esc_attr($value) . "' class='regular-text ltr' placeholder='请输入AccessKey Secret' />";
                break;
            case 'text':
            default:
                $placeholder = [
                    'access_key_id'  => '如: LTAI5tXXXXXXXXXXXXXXXX',
                    'bucket'         => '如: my-bucket',
                    'endpoint'       => '如: oss-cn-hangzhou.aliyuncs.com',
                    'prefix'         => '如: wp-content/uploads/',
                    'cdn_domain'     => '如: https://cdn.example.com',
                ][$key] ?? '';
                echo "<input type='text' id='{$id}' name='{$name}' value='" .
                     esc_attr($value) . "' class='regular-text ltr' placeholder='{$placeholder}' />";
                break;
        }
    }

    public function sanitize_settings(array $input): array {
        $sanitized = [];
        $sanitized['enabled']       = !empty($input['enabled']) ? 1 : 0;
        $sanitized['access_key_id'] = sanitize_text_field($input['access_key_id'] ?? '');
        $sanitized['access_secret'] = sanitize_text_field($input['access_secret'] ?? '');
        $sanitized['bucket']        = sanitize_text_field($input['bucket'] ?? '');
        $sanitized['endpoint']       = sanitize_text_field($input['endpoint'] ?? '');
        $sanitized['prefix']        = sanitize_text_field($input['prefix'] ?? 'wp-content/uploads/');
        $sanitized['cdn_domain']    = esc_url_raw($input['cdn_domain'] ?? '');

        // Validate endpoint format BEFORE saving
        if (!empty($input['endpoint']) && strpos(sanitize_text_field($input['endpoint']), '.') === false) {
            add_settings_error(
                'zoss_settings',
                'oss_endpoint_invalid',
                '⚠️ Endpoint格式错误，正确格式如：oss-cn-shenzhen.aliyuncs.com（无 https:// 前缀，必须包含点号）',
                'error'
            );
            $sanitized['endpoint'] = '';
        }

        // Validate OSS connection if enabled
        if (!empty($sanitized['enabled']) && !empty($sanitized['endpoint'])) {
            $handler = ZuoYunLai_OSS_Handler::get_instance($sanitized);
            if (!$handler->is_ready()) {
                $err = $handler->get_error() ?: '配置无效，请检查AccessKey、Bucket和Endpoint';
                add_settings_error(
                    'zoss_settings',
                    'oss_connect_failed',
                    '⚠️ OSS连接失败：' . $err,
                    'error'
                );
                $sanitized['enabled'] = 0;
            } else {
                add_settings_error(
                    'zoss_settings',
                    'oss_connect_success',
                    '✅ OSS连接成功！同步已开启。',
                    'success'
                );
            }
        }

        return $sanitized;
    }

    // ------------------------------------------------------------------
    // AJAX: Bulk sync all existing media to OSS
    // ------------------------------------------------------------------
    public function ajax_sync_all_media(): void {
        // Verify nonce via query var (works reliably behind CDN)
        if (!wp_verify_nonce($_GET['_ajax_nonce'] ?? $_POST['_ajax_nonce'] ?? '', 'zoss_nonce')) {
            wp_send_json_error(['message' => '安全验证失败，请刷新页面重试。']);
        }
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => '权限不足']);
        }

        $settings = $this->get_settings();
        if (empty($settings['enabled'])) {
            wp_send_json_error(['message' => '同步未开启，请先在设置中开启。']);
        }

        $handler = ZuoYunLai_OSS_Handler::get_instance($settings);
        if (!$handler->is_ready()) {
            wp_send_json_error(['message' => 'OSS未就绪: ' . ($handler->get_error() ?: '配置无效')]);
        }

        update_option('zoss_bulk_sync_status', [
            'running'  => 1, 'total' => 0, 'done' => 0, 'failed' => 0,
            'started' => current_time('mysql'), 'message' => '批量同步已启动…',
        ]);
        set_transient('zoss_sync_settings', $settings, HOUR_IN_SECONDS * 2);
        set_transient('zoss_bulk_sync_running', 1, HOUR_IN_SECONDS * 2);

        if (!wp_next_scheduled('zoss_do_bulk_sync')) {
            wp_schedule_single_event(time() + 5, 'zoss_do_bulk_sync');
        }

        wp_send_json_success(['message' => '批量同步已在后台启动，预计几分钟后完成，请稍后刷新本页面查看进度。']);
    }

    public function ajax_sync_single(): void {
        check_ajax_referer('zoss_nonce');

        if (!current_user_can('upload_files')) {
            wp_send_json_error(['message' => '权限不足']);
        }

        $attachment_id = absint($_POST['attachment_id'] ?? 0);
        if (!$attachment_id) {
            wp_send_json_error(['message' => '无效的文章ID']);
        }

        $settings = $this->get_settings();
        $handler  = ZuoYunLai_OSS_Handler::get_instance($settings);

        $file_path = get_attached_file($attachment_id);
        if (!$file_path) {
            wp_send_json_error(['message' => '文件不存在']);
        }

        $upload_dir = wp_upload_dir();
        $oss_key    = ltrim($settings['prefix'] . str_replace($upload_dir['basedir'] . '/', '', $file_path), '/');

        $result = $handler->upload_file($file_path, $oss_key);

        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }

        update_post_meta($attachment_id, '_zoss_sync_status', 'synced');
        update_post_meta($attachment_id, '_zoss_oss_key', $oss_key);
        update_post_meta($attachment_id, '_zoss_oss_url', $handler->get_oss_url($oss_key));

        wp_send_json_success([
            'message'   => '同步成功',
            'oss_url'   => $handler->get_oss_url($oss_key),
        ]);
    }

    public function ajax_test_connection(): void {
        check_ajax_referer('zoss_nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => '权限不足']);
        }

        $settings = $this->get_settings();
        if (empty($settings['enabled'])) {
            wp_send_json_error(['message' => '请先勾选"开启同步"并保存']);
        }

        $handler = ZuoYunLai_OSS_Handler::get_instance($settings);
        if (!$handler->is_ready()) {
            wp_send_json_error(['message' => 'OSS配置不完整: ' . ($handler->get_error() ?: '未知错误')]);
        }

        // Try uploading a tiny test string
        $test_key = ltrim($settings['prefix'] . '.zoss-test-' . time() . '.txt', '/');
        $result   = $handler->upload_content(
            'ZOSS连接测试 - ' . current_time('mysql'),
            $test_key,
            'text/plain'
        );

        if (is_wp_error($result)) {
            // Try deleting test file even if upload failed
            $handler->delete_file($test_key);
            wp_send_json_error(['message' => '上传测试失败: ' . $result->get_error_message()]);
        }

        // Clean up test file
        $handler->delete_file($test_key);

        wp_send_json_success([
            'message'   => '✅ OSS连接成功！可以正常上传文件到Bucket。',
            'oss_url'   => $handler->get_oss_url($test_key),
        ]);
    }

    public function ajax_sync_progress(): void {
        check_ajax_referer('zoss_nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => '权限不足']);
        }
        $status = get_option('zoss_bulk_sync_status', null);
        if (!$status) {
            wp_send_json_success(['done' => true, 'message' => '未在执行同步']);
            return;
        }
        wp_send_json_success($status);
    }

    public function filter_attachment_url($url, $attachment_id) {
        $settings = $this->get_settings();
        if (empty($settings['enabled'])) {
            return $url;
        }
        // Get metadata to detect which size is being requested
        $meta = wp_get_attachment_metadata($attachment_id);
        $full_cdn = '';

        // Try standard meta cache first, fall back to direct SQL for full size URL
        $full_cdn = get_post_meta($attachment_id, '_zoss_oss_url', true);
        if (empty($full_cdn)) {
            $full_cdn = $this->get_oss_url_direct($attachment_id);
        }

        // If no CDN URL at all, bail
        if (empty($full_cdn)) {
            return $url;
        }

        // If this is the full size URL, return full CDN URL
        $upload_dir = wp_upload_dir();
        if (!empty($meta['file'])) {
            $full_local = $upload_dir['baseurl'] . '/' . $meta['file'];
            if ($url === $full_local) {
                return $full_cdn;
            }
        }

        // Check intermediate sizes — find which size matches this URL
        if (!empty($meta['sizes'])) {
            $base_dir = dirname($meta['file']);
            foreach ($meta['sizes'] as $size => $size_info) {
                if (empty($size_info['file'])) { continue; }
                $size_url = $upload_dir['baseurl'] . '/' . $base_dir . '/' . $size_info['file'];
                if ($url === $size_url) {
                    // Return per-size CDN URL if stored, otherwise fall back to full CDN
                    $size_cdn = get_post_meta($attachment_id, "_zoss_oss_url_{$size}", true);
                    if (!empty($size_cdn)) {
                        return $size_cdn;
                    }
                    // Per-size CDN not stored yet; return full CDN (will be wrong size but at least CDN)
                    return $full_cdn;
                }
            }
        }

        return $url;
    }

    public function filter_attachment_metadata($metadata, $attachment_id) {
        // $metadata can be false (e.g., PDF attachments with no generated metadata)
        if (!is_array($metadata)) {
            return $metadata;
        }
        $settings = $this->get_settings();
        if (empty($settings['enabled'])) {
            return $metadata;
        }
        // Only fix corrupted 'file' fields that contain full URLs
        // WordPress expects 'file' to be just a filename (e.g. image-300x200.png)
        // URL replacement is handled by filter_attachment_url + filter_image_srcset
        if (!empty($metadata['sizes'])) {
            foreach ($metadata['sizes'] as $size => &$size_data) {
                $filename = $size_data['file'];
                // Fix corrupted: full URL → extract just the filename
                if (strpos($filename, 'http') === 0) {
                    $size_data['file'] = basename(parse_url($filename, PHP_URL_PATH));
                }
            }
            unset($size_data);
        }
        return $metadata;
    }

    /**
     * 安全获取 URL 的目录路径（dirname 对 https:// URL 处理有 bug）
     */
    private function safe_url_dirname(string $url): string {
        if (strpos($url, 'http') === 0) {
            $path = parse_url($url, PHP_URL_PATH);
            $dir  = dirname($path);
            return str_replace($path, $dir, $url);
        }
        return dirname($url);
    }

    /**
     * Direct SQL query for OSS meta — bypasses WordPress object cache
     */
    private function get_oss_url_direct(int $post_id): string {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s LIMIT 1",
            $post_id,
            '_zoss_oss_url'
        ));
        return $row ? (string)$row->meta_value : '';
    }

    public function filter_rest_attachment($response, $post) {
        error_log(sprintf('[OSS] filter_rest_attachment called for post_id=%d, type=%s',
            $post->ID, get_post_type($post)));
        try {
            $settings = $this->get_settings();
            if (empty($settings['enabled'])) {
                return $response;
            }
            // Direct SQL — bypasses meta cache that can be stale in some PHP-FPM contexts
            $raw = $this->get_oss_url_direct($post->ID);
            if (empty($raw) || !is_string($raw)) {
                error_log(sprintf('[OSS] no oss_url meta for post_id=%d', $post->ID));
                return $response;
            }
            if (strpos($raw, 'http') !== 0) {
                error_log(sprintf('[OSS] invalid oss_url for post_id=%d: %s', $post->ID, substr($raw, 0, 100)));
                return $response;
            }
            $response->data['source_url'] = $raw;
            if (!empty($response->data['media_details']) && !empty($response->data['media_details']['sizes'])) {
                $base_url = $this->safe_url_dirname($raw);
                foreach ($response->data['media_details']['sizes'] as $size => &$size_data) {
                    if (empty($size_data) || !is_array($size_data)) { continue; }
                    $filename = $size_data['file'] ?? '';
                    if (is_string($filename) && strpos($filename, 'http') === 0) {
                        $filename = basename((string) parse_url($filename, PHP_URL_PATH));
                    }
                    if (!empty($filename)) {
                        $size_data['file']       = $filename;
                        $size_data['source_url'] = rtrim($base_url, '/') . '/' . $filename;
                    }
                }
                unset($size_data);
            }
            error_log(sprintf('[OSS] filter_rest_attachment OK for post_id=%d', $post->ID));
            return $response;
        } catch (Throwable $e) {
            error_log(sprintf('[OSS] filter_rest_attachment ERROR post_id=%d: %s', $post->ID, $e->getMessage()));
            return $response; // 不崩溃，返回原始数据
        }
    }

    /**
     * Start output buffering on frontend pages to replace all local upload URLs with CDN.
     * Covers featured images, content images, srcset, widgets — everything the theme outputs.
     */
    public function start_cdn_buffer(): void {
        $settings = $this->get_settings();
        if (empty($settings['enabled']) || empty($settings['cdn_domain'])) {
            return;
        }
        // Only on frontend requests (not REST, AJAX, admin, cron, CLI)
        if (is_admin() || wp_doing_ajax() || wp_doing_cron() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return;
        }
        ob_start([$this, 'replace_cdn_urls']);
    }

    /**
     * ob_start callback: replace all local upload URLs with CDN in the full page output.
     */
    public function replace_cdn_urls(string $html): string {
        $settings = $this->get_settings();
        if (empty($settings['enabled']) || empty($settings['cdn_domain'])) {
            return $html;
        }
        $cdn_host = rtrim($settings['cdn_domain'], '/');
        $local_host = 'www.zuoyunlai.com';
        $cdn_host_no = parse_url($cdn_host, PHP_URL_HOST);

        if ($local_host === $cdn_host_no) {
            return $html;
        }

        // Replace both http and https variants of local upload URLs with CDN
        $pattern = '#https?://' . preg_quote($local_host, '#') . '(/wp-content/uploads/)#i';
        return preg_replace($pattern, $cdn_host . '$1', $html);
    }

    private function get_settings(): array {
        return wp_parse_args(
            get_option('zoss_settings', []),
            [
                'enabled'        => 0,
                'access_key_id'  => '',
                'access_secret'  => '',
                'bucket'         => '',
                'endpoint'       => '',
                'prefix'         => 'wp-content/uploads/',
                'cdn_domain'     => '',
            ]
        );
    }

    public static function get_oss_url(string $oss_key, array $settings = []): string {
        if (!$settings) {
            $settings = get_option('zoss_settings', []);
        }
        if (!empty($settings['cdn_domain'])) {
            return rtrim($settings['cdn_domain'], '/') . '/' . ltrim($oss_key, '/');
        }
        return "https://{$settings['bucket']}.{$settings['endpoint']}/" . ltrim($oss_key, '/');
    }
}

// Boot
add_action('plugins_loaded', [ZuoYunLai_OSS_Sync::get_instance(), 'get_instance']);

// Shortcode to show sync status in admin
add_shortcode('zoss_status', function () {
    if (!current_user_can('manage_options')) {
        return '';
    }
    $last_sync = get_option('zoss_last_bulk_sync', '从未');
    $running   = get_transient('zoss_bulk_sync_running');
    ob_start();
    ?>
    <div class="zoss-status-box" style="padding:12px;background:#f0f6fc;border-left:4px solid #2271b1;margin:10px 0;border-radius:4px;">
        <p><strong>OSS同步状态</strong></p>
        <p>最后批量同步：<?php echo esc_html($last_sync); ?></p>
        <?php if ($running): ?>
            <p style="color:#d63638;">⏳ 批量同步运行中…</p>
        <?php endif; ?>
        <button id="zoss-sync-all-btn" class="button button-primary" style="margin-top:8px;">
            批量同步现有媒体库到OSS
        </button>
        <script>
        document.getElementById('zoss-sync-all-btn')?.addEventListener('click', function () {
            var btn = this;
            btn.disabled = true; btn.textContent = '同步启动中…';
            fetch(ajaxurl, {
                method: 'POST',
                headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                body: 'action=zoss_sync_all_media&nonce=<?php echo wp_create_nonce('zoss_nonce'); ?>'
            }).then(r => r.json()).then(d => {
                alert(d.data?.message || (d.success ? '完成' : '失败'));
                btn.disabled = false; btn.textContent = '批量同步现有媒体库到OSS';
                if (d.success) location.reload();
            });
        });
        </script>
    </div>
    <?php
    return ob_get_clean();
});
