<?php
/**
 * Admin settings page renderer
 */

if (!defined('ABSPATH')) {
    exit;
}

class ZuoYunLai_OSS_Admin_Settings {

    public static function render_settings_page(): void {
        if (!current_user_can('manage_options')) {
            wp_die('权限不足');
        }

        $settings = get_option('zoss_settings', []);
        $ready    = !empty($settings['enabled'])
                    && !empty($settings['access_key_id'])
                    && !empty($settings['bucket'])
                    && !empty($settings['endpoint']);
        ?>
        <div class="wrap">
            <h1>
                <span class="dashicons dashicons-cloud-upload" style="font-size:2em;line-height:1.2;width:2em;height:2em;"></span>
                阿里云OSS同步设置
            </h1>

            <p style="font-size:14px;color:#555;">
                上传图片到媒体库时，自动同步到阿里云OSS；删除媒体库文件时，同步删除OSS文件。
                保留本地文件以保证站点性能，OSS作为CDN源站或备份存储。
            </p>

            <hr />

            <form method="post" action="options.php" style="max-width:700px;">
                <?php settings_fields('zoss_settings_group'); ?>

                <h2 class="title">基础配置</h2>

                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row">
                            <label for="zoss_enabled">开启同步</label>
                        </th>
                        <td>
                            <label for="zoss_enabled">
                                <input type="checkbox" id="zoss_enabled" name="zoss_settings[enabled]" value="1"
                                    <?php checked(1, $settings['enabled'] ?? 0); ?> />
                                开启后，上传/删除媒体库将自动同步到OSS
                            </label>
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">
                            <label for="zoss_access_key_id">AccessKey ID</label>
                        </th>
                        <td>
                            <input type="text" id="zoss_access_key_id" name="zoss_settings[access_key_id]"
                                value="<?php echo esc_attr($settings['access_key_id'] ?? ''); ?>"
                                class="regular-text ltr"
                                placeholder="LTAI5tXXXXXXXXXXXXXXXX"
                                autocomplete="off" />
                            <p class="description">
                                阿里云RAM账号AccessKey ID。
                                <a href="https://ram.console.aliyun.com/manage/ak" target="_blank">获取AK →</a>
                            </p>
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">
                            <label for="zoss_access_secret">AccessKey Secret</label>
                        </th>
                        <td>
                            <input type="password" id="zoss_access_secret" name="zoss_settings[access_secret]"
                                value="<?php echo esc_attr($settings['access_secret'] ?? ''); ?>"
                                class="regular-text ltr"
                                placeholder="请输入AccessKey Secret"
                                autocomplete="new-password" />
                            <p class="description">请确保使用具有OSS写入权限的RAM账号。</p>
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">
                            <label for="zoss_bucket">Bucket 名称</label>
                        </th>
                        <td>
                            <input type="text" id="zoss_bucket" name="zoss_settings[bucket]"
                                value="<?php echo esc_attr($settings['bucket'] ?? ''); ?>"
                                class="regular-text ltr"
                                placeholder="my-bucket" />
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">
                            <label for="zoss_endpoint">Endpoint</label>
                        </th>
                        <td>
                            <input type="text" id="zoss_endpoint" name="zoss_settings[endpoint]"
                                value="<?php echo esc_attr($settings['endpoint'] ?? ''); ?>"
                                class="regular-text ltr"
                                placeholder="oss-cn-hangzhou.aliyuncs.com" />
                            <p class="description">
                                Bucket所在地域endpoint（如 <code>oss-cn-hangzhou.aliyuncs.com</code>），
                                不带<code>https://</code>前缀。
                                <a href="https://help.aliyun.com/document_detail/31837.html" target="_blank">查看endpoint列表 →</a>
                            </p>
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">
                            <label for="zoss_prefix">保存路径前缀</label>
                        </th>
                        <td>
                            <input type="text" id="zoss_prefix" name="zoss_settings[prefix]"
                                value="<?php echo esc_attr($settings['prefix'] ?? 'wp-content/uploads/'); ?>"
                                class="regular-text ltr" />
                            <p class="description">
                                上传到OSS后的路径前缀，默认 <code>wp-content/uploads/</code>，
                                最终路径 = 前缀 + 原相对路径。
                            </p>
                        </td>
                    </tr>

                    <tr>
                        <th scope="row">
                            <label for="zoss_cdn_domain">CDN加速域名</label>
                        </th>
                        <td>
                            <input type="text" id="zoss_cdn_domain" name="zoss_settings[cdn_domain]"
                                value="<?php echo esc_attr($settings['cdn_domain'] ?? ''); ?>"
                                class="regular-text ltr"
                                placeholder="https://cdn.example.com" />
                            <p class="description">
                                留空则使用OSS原生地址；填写CDN加速域名后，媒体库图片链接将替换为CDN地址，
                                提升访问速度。
                            </p>
                        </td>
                    </tr>
                </table>

                <hr />

                <h2 class="title">Bucket跨域与权限设置</h2>
                <p style="font-size:13px;color:#555;">
                    OSS Bucket需要配置<strong>CORS跨域规则</strong>允许本站访问，
                    否则图片处理（裁剪、缩放）可能失败。
                </p>
                <table class="form-table" role="presentation">
                    <tr>
                        <td style="padding-top:0;">
                            <strong>在阿里云OSS控制台需要设置：</strong>
                            <ol style="font-size:13px;">
                                <li>对象存储 → 选择Bucket → <strong>数据安全 → 跨域设置</strong><br>
                                    添加规则：Allowed Origin 填 <code><?php echo home_url(); ?></code>，
                                    Allowed Methods 勾选 <code>GET, PUT, POST, DELETE, HEAD</code></li>
                                <li>如果启用了CDN，需在CDN控制台也配置对应的CORS规则。</li>
                                <li>建议Bucket设置为<strong>公共读</strong>（媒体文件需要公开访问），或开启CDN+私有Bucket用签名URL。</li>
                            </ol>
                        </td>
                    </tr>
                </table>

                <hr />

                <h2 class="title">批量同步</h2>
                <p style="font-size:14px;">
                    以下按钮可将现有媒体库中的所有图片批量同步到OSS。
                    已同步的图片会跳过，同步状态记录在每张图片的元数据中。
                </p>

                <div style="background:#f0f6fc;border-left:4px solid #2271b1;padding:12px 16px;margin:12px 0;border-radius:4px;">
                    <p style="margin:0 0 8px;">
                        <strong>最后同步时间：</strong>
                        <?php
                        $last = get_option('zoss_last_bulk_sync', '从未执行过批量同步');
                        $sync_status = get_option('zoss_bulk_sync_status', null);
                        echo esc_html($last);
                        ?>
                    </p>
                    <?php if ($sync_status && !empty($sync_status['failed'])): ?>
                    <p style="margin:0 0 8px;color:#d63638;">
                        <strong>上次同步结果：</strong><?php echo esc_html($sync_status['message']); ?>
                        （成功 <?php echo (int)$sync_status['done']; ?>，失败 <?php echo (int)$sync_status['failed']; ?>）
                    </p>
                    <?php endif; ?>
                    <p style="margin:0 0 12px;">
                        <strong>本地图片总数：</strong>
                        <?php
                        global $wpdb;
                        $count = $wpdb->get_var(
                            "SELECT COUNT(*) FROM $wpdb->posts WHERE post_type='attachment' AND post_mime_type LIKE 'image%'"
                        );
                        echo esc_html($count) . ' 张';
                        ?>
                    </p>
                    <?php if ($ready): ?>
                        <p style="margin:0 0 8px;">
                            <button type="button" id="zoss-test-btn" class="button button-secondary">
                                🔍 测试OSS连接
                            </button>
                            <button type="button" id="zoss-bulk-sync-btn" class="button button-primary button-hero" style="margin-left:8px;">
                                🚀 批量同步到OSS
                            </button>
                        </p>
                        <div id="zoss-test-result" style="display:none;margin:6px 0;font-size:13px;"></div>
                    <?php else: ?>
                        <p style="color:#d63638;margin:0;">⚠️ 请先填写完整OSS配置并保存后，再执行批量同步。</p>
                    <?php endif; ?>
                </div>

                <div id="zoss-sync-progress" style="display:none;margin-top:12px;">
                    <progress id="zoss-progress-bar" value="0" max="100" style="width:100%;height:24px;"></progress>
                    <p id="zoss-progress-text">准备中…</p>
                </div>
                <div id="zoss-sync-result" style="display:none;margin-top:10px;padding:10px;border-radius:4px;"></div>

                <p class="submit">
                    <?php submit_button('保存设置'); ?>
                </p>
            </form>

            <hr />
            <h2>使用说明</h2>
            <ol style="font-size:13px;color:#444;">
                <li><strong>无需安装SDK：</strong>插件使用原生HTTP直连OSS API，无需composer或额外依赖。</li>
                </li>
                <li><strong>上传图片：</strong>WordPress媒体库上传图片时，自动同步到OSS本地存储路径（保持原相对路径结构）。</li>
                <li><strong>删除图片：</strong>从媒体库删除图片时，自动从OSS删除对应文件。</li>
                <li><strong>CDN加速：</strong>填入CDN域名后，<code>wp_get_attachment_url()</code> 等函数返回CDN地址，提升全国访问速度。</li>
                <li><strong>元数据：</strong>同步状态保存在附件自定义字段 <code>_zoss_sync_status</code>（synced/failed）和 <code>_zoss_oss_key</code> 中。</li>
            </ol>
        </div>

                <script>
        (function() {
            var btn = document.getElementById('zoss-bulk-sync-btn');
            var testBtn = document.getElementById('zoss-test-btn');
            var testResult = document.getElementById('zoss-test-result');
            if (!btn) return;

            var siteUrl = '<?php echo rtrim(admin_url(), "/"); ?>'.replace('/wp-admin', '');
            var ajaxUrl = siteUrl + '/wp-admin/admin-ajax.php';
            var nonce = '<?php echo wp_create_nonce('zoss_nonce'); ?>';

            function pollProgress() {
                var progressUrl = ajaxUrl + '?action=zoss_sync_progress&_ajax_nonce=' + encodeURIComponent(nonce);
                fetch(progressUrl, { credentials: 'same-origin' })
                .then(function(r) { return r.json(); })
                .then(function(d) {
                    var status = (d.success && d.data) ? d.data : d;
                    var progressDiv = document.getElementById('zoss-sync-progress');
                    var progressBar = document.getElementById('zoss-progress-bar');
                    var progressText = document.getElementById('zoss-progress-text');
                    var resultDiv = document.getElementById('zoss-sync-result');
                    progressDiv.style.display = 'block';

                    if (status.running == 1 && status.total > 0) {
                        var pct = Math.round((status.done / status.total) * 100);
                        progressBar.value = pct;
                        progressText.innerHTML = status.message || ('已同步 ' + status.done + '/' + status.total);
                        setTimeout(pollProgress, 4000);
                    } else if (status.running == 0) {
                        progressBar.value = 100;
                        progressText.innerHTML = '<strong>' + (status.message || '同步完成') + '</strong>';
                        progressDiv.style.display = 'none';
                        resultDiv.style.display = 'block';
                        resultDiv.style.background = '#d4edda';
                        resultDiv.style.border = '1px solid #c3e6cb';
                        resultDiv.style.color = '#155724';
                        resultDiv.style.padding = '10px';
                        resultDiv.innerHTML = (status.message || '同步完成') + '<br>成功: ' + status.done + ' | 失败: ' + status.failed;
                        btn.textContent = '✅ 已完成';
                    } else {
                        progressText.innerHTML = '检测状态中…';
                        setTimeout(pollProgress, 3000);
                    }
                })
                .catch(function() {
                    setTimeout(pollProgress, 5000);
                });
            }

            btn.addEventListener('click', function() {
                if (!confirm('确定要批量同步所有图片到OSS吗？大量图片可能需要几分钟。')) return;
                btn.disabled = true;
                btn.textContent = '同步启动中…';
                var progressDiv = document.getElementById('zoss-sync-progress');
                var progressText = document.getElementById('zoss-progress-text');
                var resultDiv = document.getElementById('zoss-sync-result');
                progressDiv.style.display = 'block';
                resultDiv.style.display = 'none';
                progressText.innerHTML = '正在启动后台同步任务…';

                var fd = new FormData();
                fd.append('action', 'zoss_sync_all_media');
                fd.append('_ajax_nonce', nonce);

                fetch(ajaxUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: fd
                }).then(function(r) { return r.json(); })
                  .then(function(d) {
                    if (d.success) {
                        progressText.innerHTML = '✅ ' + (d.data && d.data.message ? d.data.message : '后台任务已启动');
                        setTimeout(pollProgress, 4000);
                    } else {
                        btn.disabled = false;
                        btn.textContent = '🚀 批量同步到OSS';
                        progressDiv.style.display = 'none';
                        alert('启动失败: ' + (d.data && d.data.message ? d.data.message : '未知错误'));
                    }
                  })
                  .catch(function(e) {
                    btn.disabled = false;
                    btn.textContent = '🚀 批量同步到OSS';
                    progressDiv.style.display = 'none';
                    alert('网络错误: ' + e);
                  });
            });

            if (testBtn) {
                testBtn.addEventListener('click', function() {
                    testBtn.disabled = true;
                    testBtn.textContent = '测试中…';
                    testResult.style.display = 'none';

                    var fd2 = new FormData();
                    fd2.append('action', 'zoss_test_connection');
                    fd2.append('_ajax_nonce', nonce);

                    fetch(ajaxUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        body: fd2
                    }).then(function(r) { return r.json(); })
                      .then(function(d) {
                        testBtn.disabled = false;
                        testBtn.textContent = '🔍 测试OSS连接';
                        testResult.style.display = 'block';
                        testResult.style.padding = '8px';
                        if (d.success) {
                            testResult.style.color = '#155724';
                            testResult.style.background = '#d4edda';
                            testResult.style.border = '1px solid #c3e6cb';
                            testResult.innerHTML = d.data && d.data.message ? d.data.message : '✅ 连接成功';
                        } else {
                            testResult.style.color = '#721c24';
                            testResult.style.background = '#f8d7da';
                            testResult.style.border = '1px solid #f5c6cb';
                            testResult.innerHTML = '<strong>连接失败：</strong> ' + (d.data && d.data.message ? d.data.message : '未知错误');
                        }
                      })
                      .catch(function(e) {
                        testBtn.disabled = false;
                        testBtn.textContent = '🔍 测试OSS连接';
                        testResult.style.display = 'block';
                        testResult.style.color = '#721c24';
                        testResult.style.background = '#f8d7da';
                        testResult.style.border = '1px solid #f5c6cb';
                        testResult.style.padding = '8px';
                        testResult.innerHTML = '<strong>网络错误：</strong> ' + e;
                      });
                });
            }
        })();
        </script>



        <style>
        #zoss-sync-progress progress { height: 20px; }
        </style>
        <?php
    }
}
