<?php

namespace App\RedPackets;

use App\Models\PixWithdrawal;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

class WinwinPixPayout
{
    public function send(PixWithdrawal $order): PixResult
    {
        $config = $order->payout_configuration;
        $amount = $order->amount_cents;
        $response = $this->request($config, 'create', [
            'out_trade_no' => $this->orderNumber($order),
            'wallet' => 'A',
            'currency' => 'brl',
            'nonce' => bin2hex(random_bytes(16)),
            'bank_name' => $config['recipient_name'],
            'bank_no' => $order->cpf_snapshot,
            'card_type' => 'CPF',
            'bank_code' => 'PIX',
            'province' => $order->cpf_snapshot,
            'total_fee' => sprintf('%d.%02d', intdiv($amount, 100), $amount % 100),
            'notify_url' => route('pix.provider-callback', ['channel' => $order->payout_channel_id]),
        ]);

        $reference = $this->reference($order, $response);

        return $reference === null ? new PixResult('unknown') : new PixResult('submitted', $reference);
    }

    public function lookup(PixWithdrawal $order): PixResult
    {
        $response = $this->request($order->payout_configuration, 'query', ['out_trade_no' => $this->orderNumber($order)]);

        return $this->result($order, $response) ?? new PixResult('unknown');
    }

    public function balance(#[SensitiveParameter] array $config): ?int
    {
        $response = $this->request($config, 'balance', ['currency' => 'brl']);
        if (($response['currency'] ?? null) !== 'brl' || ($response['wallet'] ?? 'A') !== 'A') {
            return null;
        }

        return $this->cents($response['available_balance'] ?? null, 4);
    }

    public function result(PixWithdrawal $order, #[SensitiveParameter] array $data): ?PixResult
    {
        $reference = $this->reference($order, $data);
        if ($reference === null || ($data['currency'] ?? null) !== 'brl' || ($data['wallet'] ?? null) !== 'A'
            || ($data['bank_code'] ?? null) !== 'PIX' || $this->cents($data['total_fee'] ?? null, 2) !== $order->amount_cents) {
            return null;
        }

        return match ((string) ($data['trade_status'] ?? '')) {
            '1' => new PixResult('paid', $reference),
            '2' => new PixResult('failed', $reference),
            '0', '3' => new PixResult('unknown', $reference),
            default => null,
        };
    }

    public function verify(#[SensitiveParameter] array $data, #[SensitiveParameter] string $secret): bool
    {
        $signature = $data['sign'] ?? null;
        $type = $data['sign_type'] ?? 'MD5';
        if (! is_string($signature) || preg_match('/\A[0-9a-f]{32}\z/i', $signature) !== 1
            || ! is_string($type) || strtoupper($type) !== 'MD5') {
            return false;
        }

        unset($data['sign']);
        foreach ($data as $value) {
            if ($value !== null && ! is_string($value) && ! is_int($value) && ! is_float($value)) {
                return false;
            }
        }

        return hash_equals($this->signature($data, $secret), strtoupper($signature));
    }

    private function request(#[SensitiveParameter] array $config, string $operation, #[SensitiveParameter] array $fields): array
    {
        $url = $config[$operation];
        if (! ExternalPixChannel::validEndpoint('winwinpay', $url, $operation)) {
            return [];
        }

        $fields += ['mch_id' => $config['merchant'], 'timestamp' => (string) now()->timestamp, 'sign_type' => 'MD5'];
        $response = Http::asForm()->acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(15)
            ->post($url, $fields + ['sign' => $this->signature($fields, $config['secret'])]);
        if (! $response->successful()) {
            return [];
        }

        $body = $response->body();
        $data = json_decode($body, true, 32, JSON_BIGINT_AS_STRING);
        if (! is_array($data) && str_starts_with(strtolower($response->header('Content-Type') ?? ''), 'application/x-www-form-urlencoded')) {
            $data = self::decodeForm($body);
        }

        return is_array($data) && ($data['result_code'] ?? null) === 'SUCCESS'
            && $this->verify($data, $config['secret']) && (string) ($data['mch_id'] ?? '') === $config['merchant']
            ? $data : [];
    }

    public static function decodeForm(#[SensitiveParameter] string $body): array
    {
        $data = [];
        foreach (explode('&', $body) as $pair) {
            $fields = explode('=', $pair, 2);
            $key = urldecode($fields[0]);
            if (count($fields) !== 2 || preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $key) !== 1 || array_key_exists($key, $data)) {
                return [];
            }

            $data[$key] = urldecode($fields[1]);
        }

        return $data;
    }

    private function orderNumber(PixWithdrawal $order): string
    {
        return str_replace('-', '', $order->order_number);
    }

    private function reference(PixWithdrawal $order, #[SensitiveParameter] array $data): ?string
    {
        $number = $data['trade_no'] ?? null;
        if (($data['result_code'] ?? null) !== 'SUCCESS'
            || (string) ($data['mch_id'] ?? '') !== $order->payout_configuration['merchant']
            || ($data['out_trade_no'] ?? null) !== $this->orderNumber($order)
            || (! is_string($number) && ! is_int($number)) || preg_match('/\A[0-9]{1,20}\z/', (string) $number) !== 1
            || ($order->channel_reference !== null && $order->channel_reference !== (string) $number)) {
            return null;
        }

        return (string) $number;
    }

    private function cents(mixed $amount, int $scale): ?int
    {
        if ((! is_string($amount) && ! is_int($amount) && ! is_float($amount))
            || preg_match('/\A([0-9]+)(?:\.([0-9]{1,'.$scale.'}))?\z/', (string) $amount, $matches) !== 1) {
            return null;
        }

        $fraction = substr(str_pad($matches[2] ?? '', 2, '0'), 0, 2);
        $cents = ltrim($matches[1].$fraction, '0');

        return filter_var($cents === '' ? '0' : $cents, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);
    }

    private function signature(#[SensitiveParameter] array $fields, #[SensitiveParameter] string $secret): string
    {
        ksort($fields, SORT_STRING);
        $parts = [];
        foreach ($fields as $key => $value) {
            if ($value !== null && $value !== '') {
                $parts[] = $key.'='.$value;
            }
        }

        return strtoupper(md5(implode('&', $parts).'&key='.$secret));
    }
}
