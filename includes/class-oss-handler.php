<?php
/**
 * 阿里云OSS操作类 - 原生HTTP实现（无需SDK依赖）
 * 基于OSS REST API v2（虚拟主机风格）
 *
 * Reference: https://help.aliyun.com/document_detail/31900.html
 */

if (!defined('ABSPATH')) {
    exit;
}

class ZuoYunLai_OSS_Handler {

    private array   $settings  = [];
    private bool    $ready     = false;
    private ?string $error_msg = null;

    private static ?ZuoYunLai_OSS_Handler $instance = null;

    public static function get_instance(array $settings): ZuoYunLai_OSS_Handler {
        if (self::$instance === null) {
            self::$instance = new self($settings);
        } else {
            self::$instance->settings  = $settings;
            self::$instance->error_msg = null;
            self::$instance->ready     = self::$instance->check_config();
        }
        return self::$instance;
    }

    private function __construct(array $settings) {
        $this->settings = $settings;
        $this->ready   = $this->check_config();
    }

    private function check_config(): bool {
        $ok = !empty($this->settings['access_key_id'])
            && !empty($this->settings['access_secret'])
            && !empty($this->settings['bucket'])
            && !empty($this->settings['endpoint']);
        if (!$ok) {
            $this->error_msg = 'OSS配置不完整（AccessKey/Bucket/Endpoint 缺一不可）';
        }
        return $ok;
    }

    public function is_ready(): bool {
        return $this->ready;
    }

    public function get_error(): ?string {
        return $this->error_msg;
    }

    // ========================================================================
    // Core: Build OSS API Request (AWS S4 Signature V4) - virtual-hosted style
    // ========================================================================

    private function sign_request(string $method, string $uri, array $query_params,
                                  array $headers, string $payload = ''): array {
        $access_key_id   = $this->settings['access_key_id'];
        $access_secret  = $this->settings['access_secret'];

        $full_endpoint = 'https://' . $this->settings['endpoint'];
        $ep_parsed    = parse_url($full_endpoint);
        $endpoint_host = $ep_parsed['host'] ?? '';

        if (empty($endpoint_host) || strpos($endpoint_host, '.') === false) {
            $this->error_msg = 'Endpoint 格式无效: "' . ($this->settings['endpoint'] ?? '空') . '"。正确如：oss-cn-shenzhen.aliyuncs.com（无 https:// 前缀）';
            $this->ready = false;
            return ['error' => $this->error_msg];
        }

        $bucket      = $this->settings['bucket'];
        $virtual_host = $bucket . '.' . $endpoint_host;  // Host header
        $region      = $this->extract_region($endpoint_host);

        $datetime  = gmdate('Ymd\THis\Z');
        $datestamp  = substr($datetime, 0, 8);

        // Canonical request
        $canonical_uri     = '/' . ltrim($uri, '/');
        $canonical_querystring = $this->build_querystring($query_params);

        // Signed headers
        $signed_headers = [
            'host' => $virtual_host,
            'x-oss-date' => $datetime,
        ];
        if ($payload) {
            $signed_headers['x-oss-content-sha256'] = hash('sha256', $payload);
        }

        ksort($signed_headers);
        $signed_headers_list = implode(';', array_keys($signed_headers));
        $canonical_headers = '';
        foreach ($signed_headers as $k => $v) {
            $canonical_headers .= strtolower($k) . ':' . trim($v) . "\n";
        }
        $content_hash = $payload ? hash('sha256', $payload) : 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

        $canonical_request = implode("\n", [
            $method,
            $canonical_uri,
            $canonical_querystring,
            rtrim($canonical_headers, "\n"),
            $signed_headers_list,
            $content_hash,
        ]);

        $algorithm     = 'HMAC-SHA256';
        $scope         = "{$datestamp}/{$region}/oss/aws4_request";
        $string_to_sign = implode("\n", [
            $algorithm,
            $datetime,
            $scope,
            hash('sha256', $canonical_request),
        ]);

        $k_date    = hash_hmac('sha256', $datestamp, $access_secret, true);
        $k_region  = hash_hmac('sha256', $region, $k_date, true);
        $k_svc     = hash_hmac('sha256', 'oss', $k_region, true);
        $k_signing = hash_hmac('sha256', 'aws4_request', $k_svc, true);
        $signature = hash_hmac('sha256', $string_to_sign, $k_signing);

        $authorization = "{$algorithm} Credential={$access_key_id}/{$scope}, " .
                         "SignedHeaders={$signed_headers_list}, Signature={$signature}";
        $signed_headers['authorization'] = $authorization;

        $url = 'https://' . $virtual_host . $canonical_uri
             . ($canonical_querystring ? "?{$canonical_querystring}" : '');

        return [
            'url'     => $url,
            'headers' => $signed_headers,
            'body'    => $payload,
        ];
    }

    private function extract_region(string $host): string {
        if (preg_match('/oss-cn-(\w+)/', $host, $m)) {
            return $m[1];
        }
        return 'cn-hangzhou';
    }

    private function build_querystring(array $params): string {
        if (empty($params)) { return ''; }
        ksort($params);
        return implode('&', array_map(
            fn($k, $v) => rawurlencode($k) . '=' . rawurlencode((string)$v),
            array_keys($params), array_values($params)
        ));
    }

    // ========================================================================
    // HTTP Execute
    // ========================================================================

    private function do_request(string $method, string $uri, array $query = [],
                                array $headers = [], string $body = ''): array {
        $request = $this->sign_request($method, $uri, $query, $headers, $body);

        if (isset($request['error'])) {
            return ['http_code' => 0, 'error' => $request['error'], 'body' => '', 'headers' => ''];
        }

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $request['url'],
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_HTTPHEADER     => array_map(
                fn($k, $v) => strtolower($k) . ':' . $v,
                array_keys($request['headers']),
                array_values($request['headers'])
            ),
            CURLOPT_POSTFIELDS    => ($method === 'PUT' || $method === 'POST') ? $body : null,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $response    = curl_exec($ch);
        $http_code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hdr_size   = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $curl_error = curl_error($ch);
        curl_close($ch);

        if ($curl_error) {
            return ['http_code' => 0, 'error' => 'cURL error: ' . $curl_error, 'body' => '', 'headers' => ''];
        }

        return [
            'http_code' => $http_code,
            'error'     => null,
            'body'      => substr($response, $hdr_size),
            'headers'   => substr($response, 0, $hdr_size),
        ];
    }

    // ========================================================================
    // Public API
    // ========================================================================

    public function upload_file(string $local_file_path, string $oss_key): mixed {
        if (!$this->ready) {
            return new WP_Error('oss_not_ready', $this->error_msg ?? 'OSS配置不完整');
        }
        if (!file_exists($local_file_path)) {
            return new WP_Error('file_not_found', '本地文件不存在: ' . basename($local_file_path));
        }

        $file_size = @filesize($local_file_path);
        if ($file_size === false || $file_size > 5 * 1024 * 1024 * 1024) {
            return new WP_Error('file_too_large', '文件超过OSS 5GB限制或无法读取大小');
        }

        $content = @file_get_contents($local_file_path);
        if ($content === false) {
            return new WP_Error('file_read_error', '无法读取本地文件: ' . basename($local_file_path));
        }

        $mime_type = function_exists('mime_content_type')
            ? mime_content_type($local_file_path) ?: 'application/octet-stream'
            : 'application/octet-stream';

        $result = $this->put_object($oss_key, $content, [
            'Content-Type'    => $mime_type,
            'Content-Length'  => (string) strlen($content),
        ]);

        unset($content);
        return $result;
    }

    public function upload_content(string $content, string $oss_key,
                                  string $content_type = 'text/plain'): mixed {
        if (!$this->ready) {
            return new WP_Error('oss_not_ready', $this->error_msg ?? 'OSS配置不完整');
        }
        return $this->put_object($oss_key, $content, [
            'Content-Type'   => $content_type,
            'Content-Length'  => (string) strlen($content),
        ]);
    }

    private function put_object(string $oss_key, string $content, array $extra_headers = []): mixed {
        $uri      = '/' . ltrim($oss_key, '/');
        $headers  = array_merge([
            'x-oss-object-acl'    => 'public-read',
            'x-oss-storage-class'  => 'Standard',
        ], $extra_headers);

        $result = $this->do_request('PUT', $uri, [], $headers, $content);

        if ($result['http_code'] === 0) {
            return new WP_Error('network_error', $result['error']);
        }
        if ($result['http_code'] >= 400) {
            return new WP_Error('oss_put_error',
                'OSS PUT失败 [HTTP ' . $result['http_code'] . ']: ' . $this->parse_error($result['body']));
        }
        return true;
    }

    public function delete_file(string $oss_key): mixed {
        if (!$this->ready) {
            return new WP_Error('oss_not_ready', $this->error_msg ?? 'OSS配置不完整');
        }
        $uri     = '/' . ltrim($oss_key, '/');
        $result  = $this->do_request('DELETE', $uri);
        if ($result['http_code'] === 0) {
            return new WP_Error('network_error', $result['error']);
        }
        // 404 is fine
        if ($result['http_code'] === 404) { return true; }
        if ($result['http_code'] >= 400) {
            return new WP_Error('oss_delete_error',
                'OSS DELETE失败 [HTTP ' . $result['http_code'] . ']: ' . $this->parse_error($result['body']));
        }
        return true;
    }

    public function does_object_exist(string $oss_key): bool {
        if (!$this->ready) { return false; }
        $uri     = '/' . ltrim($oss_key, '/');
        $result  = $this->do_request('HEAD', $uri);
        return $result['http_code'] === 200;
    }

    public function get_oss_url(string $oss_key): string {
        $settings = $this->settings;
        if (!empty($settings['cdn_domain'])) {
            return rtrim($settings['cdn_domain'], '/') . '/' . ltrim($oss_key, '/');
        }
        $endpoint = rtrim($settings['endpoint'], '/');
        return 'https://' . $settings['bucket'] . '.' . $endpoint . '/' . ltrim($oss_key, '/');
    }

    public function test_connection(): mixed {
        if (!$this->ready) {
            return new WP_Error('oss_not_ready', $this->error_msg ?? 'OSS配置不完整');
        }
        $uri     = '/';
        $result  = $this->do_request('GET', $uri);
        if ($result['http_code'] === 0) {
            return new WP_Error('network_error', $result['error']);
        }
        if (in_array($result['http_code'], [200, 403, 404])) {
            return true;
        }
        return new WP_Error('connection_failed',
            '连接测试失败 [HTTP ' . $result['http_code'] . ']: ' . $this->parse_error($result['body']));
    }

    private function parse_error(string $body, int $http_code = 0): string {
        if (preg_match('/<Message>(.*?)<\/Message>/', $body, $m)) {
            return trim($m[1]);
        }
        if (preg_match('/<Code>(.*?)<\/Code>/', $body, $m)) {
            return trim($m[1]);
        }
        return $http_code ? "HTTP {$http_code}: " . trim(substr(strip_tags($body), 0, 200)) : trim(substr(strip_tags($body), 0, 200));
    }
}