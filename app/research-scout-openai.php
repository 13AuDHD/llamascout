<?php
declare(strict_types=1);

/**
 * Research Scout phase one: read-only provider discovery.
 * No generation endpoint, automatic research, or credential logging.
 */
require_once __DIR__ . '/config.php';

function llama_research_openai_key(array $config): ?string
{
    $key = $config['openai']['api_key'] ?? null;
    if (!is_string($key)) return null;
    $key = trim($key);
    return $key !== '' && !preg_match('/[\\x00-\\x20\\x7f]/', $key) ? $key : null;
}

/** Curated candidate models; listing a model does not verify inference access. */
function llama_research_openai_models(): array
{
    return [
        'gpt-6-luna' => 'GPT-6 Luna (primary candidate)',
        'gpt-6.2-sol' => 'GPT-6.2 Sol (complex research candidate)',
        'gpt-6.1-terra' => 'GPT-6.1 Terra (visual/document candidate)',
        'gpt-6.2-astra' => 'GPT-6.2 Astra (advanced candidate)',
    ];
}

/** Never return provider error messages, response bodies, or secrets. */
function llama_research_openai_discovery_result(int $status, string $body): array
{
    $result = ['ok'=>false, 'message'=>'OpenAI returned an unexpected response.', 'models'=>[], 'count'=>0];
    if ($status === 401 || $status === 403) {
        $result['message'] = 'OpenAI rejected the key or its Models read permission. Check project credentials and permissions.';
        return $result;
    }
    if ($status === 429) {
        $result['message'] = 'OpenAI returned a rate, quota or spending limit error. Check the project dashboard.';
        return $result;
    }
    if ($status !== 200) {
        $result['message'] = 'OpenAI connection test failed (HTTP ' . max(0, $status) . ').';
        return $result;
    }
    $data = json_decode($body, true);
    if (!is_array($data) || ($data['object'] ?? null) !== 'list'
        || !is_array($data['data'] ?? null) || !array_is_list($data['data'])) return $result;
    $ids = [];
    foreach ($data['data'] as $model) {
        if (!is_array($model) || !is_string($model['id'] ?? null) || $model['id'] === '') return $result;
        $ids[$model['id']] = true;
    }
    return [
        'ok'=>true,
        'message'=>'Connected to OpenAI. Model discovery succeeded.',
        'models'=>array_intersect_key(llama_research_openai_models(), $ids),
        'count'=>count($ids),
    ];
}

function llama_research_openai_test(): array
{
    $key = llama_research_openai_key(app_config());
    if ($key === null) throw new RuntimeException('OpenAI is not configured in the private configuration file.');
    if (!function_exists('curl_init')) throw new RuntimeException('The server PHP cURL extension is unavailable.');
    $curl = curl_init('https://api.openai.com/v1/models');
    if ($curl === false) throw new RuntimeException('Could not initialize the OpenAI connection.');
    $body = '';
    try {
        curl_setopt_array($curl, [
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Accept: application/json'],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HEADER => false,
            CURLOPT_VERBOSE => false,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 1048576) return 0;
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if (curl_exec($curl) === false) {
            throw new RuntimeException('OpenAI could not be reached. Check outbound HTTPS, TLS and server connectivity.');
        }
        return llama_research_openai_discovery_result((int) curl_getinfo($curl, CURLINFO_HTTP_CODE), $body);
    } finally {
        curl_close($curl);
    }
}
