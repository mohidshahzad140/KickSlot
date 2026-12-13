<?php
/** Small HTTPS client for calls to other services (sign-in providers, the email API). */
class Http {
    /**
     * @param array<string,string> $headers
     * @param array<string,mixed>|null $form  sent as a form POST
     * @param array<string,mixed>|null $json  sent as a JSON POST
     * @param bool $follow  follow redirects, https only (Google Apps Script answers through one)
     * @return array{status:int, body:array<string,mixed>}
     */
    public static function send(string $url, array $headers = [], ?array $form = null, ?array $json = null, bool $follow = false): array {
        $c = curl_init($url);
        $lines = ['Accept: application/json'];
        foreach ($headers as $k => $v) {
            $lines[] = "$k: $v";
        }
        if ($json !== null) {
            $lines[] = 'Content-Type: application/json';
        }
        curl_setopt_array($c, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => $follow,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPHEADER => $lines,
        ]);
        if ($form !== null) {
            curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($form));
        } elseif ($json !== null) {
            curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($json));
        }
        $raw = curl_exec($c);
        $status = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $err = curl_error($c);
        curl_close($c);
        if ($raw === false) {
            throw new RuntimeException('Connection failed: ' . $err);
        }
        $body = json_decode((string)$raw, true);
        return ['status' => $status, 'body' => is_array($body) ? $body : []];
    }
}
