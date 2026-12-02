<?php

final class SupabaseRestClient
{
    private $url;
    private $key;

    public function __construct($url, $key)
    {
        $this->url = rtrim($url, '/');
        if (substr($this->url, -8) === '/rest/v1') {
            $this->url = substr($this->url, 0, -8);
        }
        $this->key = $key;
    }

    public function select($table, array $query = array())
    {
        return $this->request('GET', 'rest/v1/' . $this->resource($table), $query);
    }

    public function insert($table, array $rows, array $query = array(), $prefer = 'return=representation')
    {
        return $this->request('POST', 'rest/v1/' . $this->resource($table), $query, $rows, $prefer);
    }

    public function update($table, array $filters, array $values, $prefer = 'return=representation')
    {
        return $this->request('PATCH', 'rest/v1/' . $this->resource($table), $filters, $values, $prefer);
    }

    public function delete($table, array $filters, $prefer = 'return=representation')
    {
        return $this->request('DELETE', 'rest/v1/' . $this->resource($table), $filters, null, $prefer);
    }

    public function rpc($function, array $arguments = array())
    {
        return $this->request('POST', 'rest/v1/rpc/' . $this->resource($function), array(), $arguments);
    }

    private function resource($resource)
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $resource)) {
            throw new InvalidArgumentException('Invalid Supabase resource name.');
        }

        return $resource;
    }

    private function request($method, $path, array $query = array(), $payload = null, $prefer = null)
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL extension is required for Supabase REST API.');
        }

        $url = $this->url . '/' . $path;
        if ($query) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $headers = array(
            'apikey: ' . $this->key,
            'Authorization: Bearer ' . $this->key,
            'Accept: application/json',
        );
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        if ($prefer !== null) {
            $headers[] = 'Prefer: ' . $prefer;
        }

        $curl = curl_init($url);
        curl_setopt_array($curl, array(
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
        ));

        if ($payload !== null) {
            $body = json_encode($payload);
            if ($body === false) {
                curl_close($curl);
                throw new RuntimeException('Could not encode Supabase request as JSON.');
            }
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }

        $response = curl_exec($curl);
        $curlError = curl_error($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($response === false) {
            throw new RuntimeException('Supabase API request failed: ' . $curlError);
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException(
                'Supabase API returned HTTP ' . $status . ': ' . substr((string)$response, 0, 1000)
            );
        }
        if ($response === '') {
            return array();
        }

        $decoded = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('Supabase API returned invalid JSON.');
        }

        return $decoded;
    }
}

function getSupabaseClient()
{
    static $client = null;
    if ($client !== null) {
        return $client;
    }

    $localConfigPath = __DIR__ . '/supabase.local.php';
    $localConfig = is_file($localConfigPath) ? require $localConfigPath : array();
    $url = isset($localConfig['url']) ? $localConfig['url'] : getenv('SUPABASE_URL');
    $key = isset($localConfig['service_role_key'])
        ? $localConfig['service_role_key']
        : getenv('SUPABASE_SERVICE_ROLE_KEY');

    if (!$url || !$key) {
        throw new RuntimeException(
            'Supabase is not configured. Set SUPABASE_URL and SUPABASE_SERVICE_ROLE_KEY, ' .
            'or create config/supabase.local.php from the example.'
        );
    }

    $client = new SupabaseRestClient($url, $key);
    return $client;
}
