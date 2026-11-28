<?php
declare(strict_types=1);

class SapException extends RuntimeException
{
    public int $httpStatus;
    public string $requestBody;
    public string $responseBody;

    public function __construct(string $msg, int $httpStatus = 0, string $requestBody = '', string $responseBody = '')
    {
        parent::__construct($msg);
        $this->httpStatus = $httpStatus;
        $this->requestBody = $requestBody;
        $this->responseBody = $responseBody;
    }
}

/** Klien SAP B1 Service Layer (cURL). Sesi (B1SESSION/ROUTEID) disimpan di file cache. */
class Sap
{
    private array $c;
    private string $sessionFile;

    public function __construct(array $sapConfig)
    {
        $this->c = $sapConfig;
        $this->sessionFile = sys_get_temp_dir() . '/sap_sl_' . md5($this->c['base_url'] . $this->c['company_db']) . '.json';
    }

    public function isDemoMode(): bool
    {
        return ($this->c['mode'] ?? 'sap') === 'demo';
    }

    /** @return array{0:int,1:string} [httpStatus, body] */
    private function curl(string $method, string $path, ?array $json = null, array $headers = [], ?string $cookie = null): array
    {
        $ch = curl_init($this->c['base_url'] . $path);
        $h = array_merge(['Accept: application/json'], $headers);
        if ($json !== null) $h[] = 'Content-Type: application/json';

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_TIMEOUT        => (int)($this->c['timeout'] ?? 30),
            CURLOPT_SSL_VERIFYPEER => (bool)($this->c['verify_ssl'] ?? false),
            CURLOPT_SSL_VERIFYHOST => ($this->c['verify_ssl'] ?? false) ? 2 : 0,
            CURLOPT_HTTPHEADER     => $h,
        ]);
        if ($json !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_UNICODE));
        if ($cookie) curl_setopt($ch, CURLOPT_COOKIE, $cookie);

        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new SapException('Koneksi ke SAP gagal: ' . $err);
        }
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        $this->lastHeaders = substr($raw, 0, $hs);
        return [$status, substr($raw, $hs)];
    }

    private string $lastHeaders = '';

    private function login(): string
    {
        [$status, $body] = $this->curl('POST', '/Login', [
            'CompanyDB' => $this->c['company_db'],
            'UserName'  => $this->c['username'],
            'Password'  => $this->c['password'],
        ]);
        if ($status !== 200) {
            throw new SapException('Login SAP gagal: ' . $body, $status);
        }
        $cookie = 'B1SESSION=' . (json_decode($body, true)['SessionId'] ?? '');
        if (preg_match('/Set-Cookie:\s*ROUTEID=([^;\s]+)/i', $this->lastHeaders, $m)) {
            $cookie .= '; ROUTEID=' . $m[1];
        }
        file_put_contents($this->sessionFile, json_encode(['cookie' => $cookie, 'exp' => time() + 25 * 60]), LOCK_EX);
        return $cookie;
    }

    private function cookie(): string
    {
        if (is_file($this->sessionFile)) {
            $s = json_decode((string)file_get_contents($this->sessionFile), true);
            if (!empty($s['cookie']) && ($s['exp'] ?? 0) > time()) return $s['cookie'];
        }
        return $this->login();
    }

    /** Request + auto re-login kalau sesi habis (401). */
    private function send(string $method, string $path, ?array $json = null, array $headers = []): array
    {
        [$status, $body] = $this->curl($method, $path, $json, $headers, $this->cookie());
        if ($status === 401) {
            @unlink($this->sessionFile);
            [$status, $body] = $this->curl($method, $path, $json, $headers, $this->cookie());
        }
        return [$status, $body];
    }

    /** Daftar Open PO (header saja), filter DocNum dan/atau CardCode. */
    public function getOpenPurchaseOrders(?int $docNum = null, ?string $cardCode = null): array
    {
        if ($this->isDemoMode()) {
            $po = require __DIR__ . '/demo_po.php';
            if ($docNum !== null && $docNum !== (int)$po['DocNum']) return [];
            if ($cardCode !== null && strcasecmp(trim($cardCode), $po['CardCode']) !== 0) return [];
            return [[
                'DocEntry' => $po['DocEntry'],
                'DocNum' => $po['DocNum'],
                'CardCode' => $po['CardCode'],
                'CardName' => $po['CardName'],
                'DocDate' => $po['DocDate'],
            ]];
        }

        $filter = ["DocumentStatus eq 'bost_Open'"];
        if ($docNum)   $filter[] = 'DocNum eq ' . $docNum;
        if ($cardCode) $filter[] = "CardCode eq '" . str_replace("'", "''", $cardCode) . "'";

        $q = http_build_query([
            '$filter'  => implode(' and ', $filter),
            '$select'  => 'DocEntry,DocNum,CardCode,CardName,DocDate',
            '$orderby' => 'DocDate desc',
        ], '', '&', PHP_QUERY_RFC3986);

        [$status, $body] = $this->send('GET', '/PurchaseOrders?' . $q, null, ['Prefer: odata.maxpagesize=50']);
        if ($status !== 200) throw new SapException('Gagal tarik PO: ' . $body, $status);
        return json_decode($body, true)['value'] ?? [];
    }

    public function getPurchaseOrder(int $docEntry): array
    {
        if ($this->isDemoMode()) {
            $po = require __DIR__ . '/demo_po.php';
            if ($docEntry !== (int)$po['DocEntry']) throw new SapException('PO demo tidak ditemukan.', 404);
            return $po;
        }

        [$status, $body] = $this->send('GET', "/PurchaseOrders({$docEntry})");
        if ($status !== 200) throw new SapException('PO tidak ditemukan: ' . $body, $status);
        return json_decode($body, true);
    }

    /** Buat GRPO (OPDN/PDN1). Return respons SAP (DocEntry, DocNum). */
    public function createGoodsReceiptPO(array $payload): array
    {
        if ($this->isDemoMode()) {
            return ['DocEntry' => 900002, 'DocNum' => 100002, 'Demo' => true];
        }

        [$status, $body] = $this->send('POST', '/PurchaseDeliveryNotes', $payload);
        if ($status < 200 || $status >= 300) {
            $msg = json_decode($body, true)['error']['message']['value'] ?? $body;
            throw new SapException($msg, $status, json_encode($payload, JSON_UNESCAPED_UNICODE), $body);
        }
        return json_decode($body, true);
    }
}
