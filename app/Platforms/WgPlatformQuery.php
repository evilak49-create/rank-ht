<?php

namespace App\Platforms;

use App\Auth\MemberPhone;
use App\Points\CashbackSchedule;
use App\Storage\PublicHttps;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Closure;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use JsonException;
use SensitiveParameter;

class WgPlatformQuery implements PlatformQueryDriver
{
    private const PATH = '/api/foreign/openApi/site/user/memberApi/getAccountDetail';

    private const RECHARGE_PATH = '/api/foreign/openApi/proxy/user/finance/payOrder/queryByUser';

    private const MEMBER_DAILY_PATH = '/api/foreign/openApi/proxy/site/statistics/memberDaily';

    private const BET_RECORDS_PATH = '/api/foreign/openApi/site/user/betRecords/queryAccountBetRecord';

    private const CIPHER = 'aes-128-ecb';

    public function validateConfiguration(#[SensitiveParameter] array $data): array
    {
        $settings = Validator::make($data, [
            'endpoint' => ['required', 'string', 'max:2048', 'url:https'],
            'site_code' => ['required', 'string', 'max:64', 'regex:/\A[A-Za-z0-9._-]+\z/'],
            'api_key' => ['required', 'string', 'max:255', 'regex:/\A[A-Za-z0-9._-]+\z/'],
            'secret_key' => ['required', 'string', 'regex:/\A[^\x00-\x1F\x7F]{16}\z/'],
            'test_phone' => ['required', 'string'],
            ...PlatformNetProfit::RULES,
        ], ['secret_key.regex' => 'WG Secret Key 必须为 16 字节。'])->validate();

        $parts = parse_url($settings['endpoint']);
        if (in_array($parts['path'] ?? '', ['', '/'], true)) {
            $settings['endpoint'] = rtrim($settings['endpoint'], '/').self::PATH;
        }
        if (! $this->acceptsEndpoint($settings['endpoint'])) {
            throw ValidationException::withMessages(['endpoint' => '请输入 WG 提供的 HTTPS 域名或完整的会员详情接口地址。']);
        }

        return $settings;
    }

    public function formState(#[SensitiveParameter] ?array $saved): array
    {
        $fields = array_fill_keys(['endpoint', 'site_code', 'api_key', 'secret_key', 'test_phone', ...array_keys(PlatformNetProfit::RULES)], null);

        return Arr::only($saved ?? [], array_keys($fields)) + $fields;
    }

    public function lookupTestAccount(#[SensitiveParameter] array $config, ?Closure $onResponse = null): ?PlatformAccount
    {
        $account = $config['test_phone'];
        $phone = MemberPhone::normalize($account);
        if (preg_match(substr(MemberPhone::RULE, strlen('regex:')), $phone)) {
            return $this->query($config, ['mobilePhone' => $phone], $onResponse)
                ?? $this->query($config, ['username' => $account], $onResponse);
        }

        return $this->query($config, ['username' => $account], $onResponse);
    }

    public function lookup(#[SensitiveParameter] array $config, string $phone): ?PlatformAccount
    {
        return $this->query($config, ['mobilePhone' => $phone]);
    }

    public function lookupAccount(#[SensitiveParameter] array $config, string $name, string $phone, ?string $expectedId = null): ?PlatformAccount
    {
        $account = $phone === '' ? null : $this->lookup($config, $phone);
        if ($account !== null && ($expectedId === null || $account->id === $expectedId)) {
            return $account;
        }

        return $this->query($config, ['username' => $name]);
    }

    public function lookupForRescue(#[SensitiveParameter] array $config, string $phone, string $boundId, ?string $name = null): ?PlatformAccount
    {
        $account = $this->lookupAccount($config, $name ?? $phone, $phone, $boundId);
        if ($account === null || $account->id !== $boundId) {
            return $account;
        }

        return $this->withRescueProfit($config, $account);
    }

    public function withRescueProfit(#[SensitiveParameter] array $config, PlatformAccount $account): PlatformAccount
    {
        if ($account->netProfit !== null) {
            return $account;
        }
        if (isset($config['net_profit_field'])) {
            throw new PlatformQueryFailure('net_profit_schema');
        }

        $registeredAt = $account->registeredAt?->timestamp;
        $userId = filter_var($account->id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $end = $account->observedAt->toImmutable()->setTimezone(CashbackSchedule::TIMEZONE);
        if ($registeredAt === null || $userId === false || $registeredAt > $end->timestamp) {
            throw new PlatformQueryFailure('net_profit_schema');
        }

        $start = CarbonImmutable::createFromTimestamp($registeredAt, $end->getTimezone())->startOfDay();
        $amount = BigDecimal::zero();
        for ($from = $start; $from->lte($end); $from = $from->addDays(90)) {
            $until = $from->addDays(89)->endOfDay()->min($end);
            $amount = $amount->plus($this->memberDailyProfit($config, $userId, $from, $until));
        }

        $profit = PlatformNetProfit::fromAccountRow(['profitLose' => (string) $amount->toScale(2, RoundingMode::Down)], [
            'net_profit_field' => 'profitLose', 'net_profit_unit' => 'brl', 'net_profit_direction' => 'profit_positive',
        ], ['wg-member-daily', $config['endpoint'], $config['site_code'], $start->timestamp]);
        if ($profit === null) {
            throw new PlatformQueryFailure('net_profit_schema');
        }

        return new PlatformAccount($account->id, $account->depositCents, $account->validBetCents, $account->observedAt, $profit,
            $account->registeredAt, $account->firstDepositAt);
    }

    public function totalsAtBinding(#[SensitiveParameter] array $config, PlatformAccount $account, CarbonImmutable $boundAt): array
    {
        $from = $account->registeredAt?->toImmutable();
        if ($from === null || $from->gt($boundAt)) {
            throw new PlatformQueryFailure('net_profit_schema');
        }
        return $this->settledTotals($config, $account, $from, $boundAt);
    }

    public function settledTotals(#[SensitiveParameter] array $config, PlatformAccount $account, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $profit = BigDecimal::zero();
        $bet = BigDecimal::zero();
        $untilMs = $until->getTimestampMs();
        for ($fromMs = $from->getTimestampMs(); $fromMs < $untilMs; $fromMs = $endMs + 1) {
            $endMs = min($untilMs - 1, $fromMs + 30 * 86_400_000 - 1);
            for ($page = 1, $seen = 0; ; $page++) {
                $data = $this->signedRequest($config, self::BET_RECORDS_PATH, [
                    'account' => $account->id, 'startTime' => $fromMs, 'endTime' => $endMs,
                    'current' => $page, 'size' => 500,
                ]);
                $total = filter_var($data['total'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                $rows = $data['ownerBetRecordDTOList'] ?? null;
                if ($total === false || ! is_array($rows) || ! array_is_list($rows)
                    || $seen + count($rows) > $total || ($rows === [] && $seen < $total)
                    || (int) ($data['currentPage'] ?? 0) !== $page) {
                    throw new PlatformQueryFailure('net_profit_schema');
                }
                foreach ($rows as $row) {
                    if ((string) ($row['account'] ?? '') !== $account->id || ($row['currency'] ?? null) !== 'BRL'
                        || ! in_array((string) ($row['settleStatus'] ?? ''), ['1', '2', '3'], true)) {
                        throw new PlatformQueryFailure('net_profit_schema');
                    }
                    if ((string) $row['settleStatus'] !== '2') {
                        continue;
                    }
                    $settledAt = $row['settleTime'] ?? '';
                    if (! is_string($settledAt) || ! preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $settledAt)) {
                        throw new PlatformQueryFailure('net_profit_schema');
                    }
                    $settled = CarbonImmutable::parse($settledAt, 'Asia/Shanghai');
                    if ($settled->gte($from) && $settled->lt($until)) {
                        $profit = $profit->plus($this->reportAmount($row['netProfit'] ?? null));
                        $bet = $bet->plus($this->reportAmount($row['validBet'] ?? null));
                    }
                }
                $seen += count($rows);
                if ($seen === $total) {
                    break;
                }
                if ($page === 50) {
                    throw new PlatformQueryFailure('net_profit_schema');
                }
            }
        }

        try {
            return [
                'net_profit_cents' => $profit->multipliedBy(100)->toScale(0, RoundingMode::Down)->toInt(),
                'valid_bet_cents' => $bet->multipliedBy(100)->toScale(0, RoundingMode::Down)->toInt(),
            ];
        } catch (MathException) {
            throw new PlatformQueryFailure('net_profit_schema');
        }
    }

    private function memberDailyProfit(
        #[SensitiveParameter] array $config, int $userId, CarbonImmutable $from, CarbonImmutable $until,
    ): BigDecimal {
        $filter = [
            'userIdx' => $userId, 'currency' => 'BRL', 'startTime' => $from->timestamp,
            'endTime' => $until->timestamp, 'pageSize' => 100,
        ];
        $amount = BigDecimal::zero();
        $days = [];
        $cursors = [];
        do {
            $response = $this->signedRequest($config, self::MEMBER_DAILY_PATH, $filter);
            $rows = $response['list'] ?? null;
            $hasMore = $response['hasMore'] ?? null;
            if (! is_array($rows) || ! array_is_list($rows) || ! is_bool($hasMore)) {
                throw new PlatformQueryFailure('net_profit_schema');
            }
            foreach ($rows as $row) {
                $day = filter_var($row['createTime'] ?? null, FILTER_VALIDATE_INT);
                if ((string) ($row['userIdx'] ?? '') !== (string) $userId || ($row['currency'] ?? null) !== 'BRL'
                    || $day === false || $day < $from->timestamp || $day > $until->timestamp || isset($days[$day])) {
                    throw new PlatformQueryFailure('net_profit_schema');
                }
                $days[$day] = true;
                $amount = $amount->plus($this->reportAmount($row['profitLose'] ?? null));
            }
            if ($hasMore) {
                $cursor = $response['cursor'] ?? null;
                if ($rows === [] || ! is_string($cursor) || $cursor === '' || isset($cursors[$cursor])) {
                    throw new PlatformQueryFailure('net_profit_schema');
                }
                $cursors[$cursor] = true;
                $filter['cursor'] = $cursor;
            }
        } while ($hasMore);

        return $amount;
    }

    private function reportAmount(mixed $amount): BigDecimal
    {
        if (is_int($amount) || (is_float($amount) && is_finite($amount) && abs($amount) < 1_000_000_000_000)) {
            $amount = (string) $amount;
        }
        if (! is_string($amount) || ! preg_match('/\A-?[0-9]{1,24}(?:\.[0-9]{1,32})?\z/', $amount)) {
            throw new PlatformQueryFailure('net_profit_schema');
        }

        return BigDecimal::of($amount);
    }

    public function depositBefore(#[SensitiveParameter] array $config, PlatformAccount $account, CarbonImmutable $cutoff): int
    {
        if ($account->depositCents === 0 || $account->firstDepositAt?->gte($cutoff)) {
            return 0;
        }

        $start = $account->registeredAt->toImmutable();
        $until = $account->observedAt->toImmutable();
        $before = $total = 0;
        $seen = [];
        for ($from = $start; $from->lte($until); $from = $end->addSecond()) {
            $end = $from->addDays(29)->min($until);
            for ($page = 1; ; $page++) {
                $result = $this->queryRecharges($config, $account->id, $from, $end, $page);
                foreach ($result->records as $record) {
                    if (isset($seen[$record['external_id']]) || $record['recharged_at']->lt($from)
                        || $record['recharged_at']->timestamp > $end->timestamp) {
                        throw new PlatformQueryFailure('net_profit_schema');
                    }
                    $seen[$record['external_id']] = true;
                    $total += $record['amount_cents'];
                    if ($record['recharged_at']->lt($cutoff)) {
                        $before += $record['amount_cents'];
                    }
                }
                if ($page * PlatformRechargePage::SIZE >= $result->total) {
                    break;
                }
                if ($page === 50) {
                    throw new PlatformQueryFailure('net_profit_schema');
                }
            }
        }
        if ($total !== $account->depositCents || ($account->firstDepositAt?->lt($cutoff) && $before === 0)) {
            throw new PlatformQueryFailure('net_profit_schema');
        }

        return $before;
    }

    public function rechargePage(
        #[SensitiveParameter] array $config,
        string $boundAccount,
        string $providerUserId,
        CarbonImmutable $start,
        CarbonImmutable $end,
        int $page,
    ): PlatformRechargePage {
        return $this->queryRecharges($config, $providerUserId, $start, $end, $page);
    }

    public function recentDepositTotal(#[SensitiveParameter] array $config, PlatformAccount $account, CarbonImmutable $from, CarbonImmutable $until): int
    {
        $total = 0;
        $seen = [];
        for ($page = 1; $page <= 50; $page++) {
            $result = $this->queryRecharges($config, $account->id, $from, $until, $page);
            foreach ($result->records as $record) {
                if (isset($seen[$record['external_id']]) || ! $record['recharged_at']->betweenIncluded($from, $until)) {
                    throw new PlatformQueryFailure('registration_history');
                }
                $seen[$record['external_id']] = true;
                $total += $record['amount_cents'];
            }
            if ($page * PlatformRechargePage::SIZE >= $result->total) {
                return $total;
            }
        }

        throw new PlatformQueryFailure('registration_history');
    }

    private function queryRecharges(
        #[SensitiveParameter] array $config,
        string $providerUserId,
        CarbonImmutable $start,
        CarbonImmutable $end,
        int $page,
    ): PlatformRechargePage {
        $data = $this->signedRequest($config, self::RECHARGE_PATH, [
            'condition' => [
                'userIds' => $providerUserId, 'startSuccessTime' => $start->timestamp, 'endSuccessTime' => $end->timestamp,
                'payOrderType' => 2,
            ],
            'current' => $page, 'size' => PlatformRechargePage::SIZE,
        ]);
        if (! in_array($data['result'] ?? null, [0, '0'], true)) {
            throw new PlatformQueryFailure('schema');
        }

        return PlatformRechargePage::fromProvider($data['list'] ?? null, $data['total'] ?? null, function (array $row) use ($providerUserId): ?array {
            $userId = $row['userId'] ?? $row['username'] ?? null;
            if ((! is_string($userId) && ! is_int($userId)) || (string) $userId !== $providerUserId) {
                throw new PlatformQueryFailure('schema');
            }
            if (! in_array($row['orderStatus'] ?? null, [2, '2', 4, '4'], true)) {
                return null;
            }
            $time = $row['notifyTime'] ?? null;
            if (in_array($time, [null, 0, '0', ''], true)) {
                $time = $row['createTime'] ?? null;
            }
            if ((! is_int($time) && ! is_string($time)) || ! preg_match('/\A[0-9]{10}(?:[0-9]{3})?\z/', (string) $time)
                || ($row['payCurrency'] ?? $row['memberCurrency'] ?? null) !== 'BRL') {
                throw new PlatformQueryFailure('schema');
            }
            $at = CarbonImmutable::createFromTimestampUTC((int) substr((string) $time, 0, 10));

            return PlatformRechargePage::record($row['orderNo'] ?? null, $this->cents($row['amount'] ?? null), $at);
        });
    }

    private function query(#[SensitiveParameter] array $config, array $filter, ?Closure $onResponse = null): ?PlatformAccount
    {
        try {
            return $this->account($this->signedRequest($config, self::PATH, $filter, $onResponse), $config, $filter['mobilePhone'] ?? null);
        } catch (PlatformQueryFailure $failure) {
            if ($failure->kind === 'not_found') {
                return null;
            }

            throw $failure;
        }
    }

    private function signedRequest(#[SensitiveParameter] array $config, string $path, array $filter, ?Closure $onResponse = null): array
    {
        $endpoint = $config['endpoint'] ?? '';
        $key = $config['secret_key'] ?? '';
        if (! is_string($endpoint) || ! $this->acceptsEndpoint($endpoint) || ! is_string($key) || strlen($key) !== 16
            || ! is_string($config['api_key'] ?? null) || ! is_string($config['site_code'] ?? null)) {
            throw new PlatformQueryFailure('configuration');
        }

        $url = substr($endpoint, 0, -strlen(self::PATH)).$path;
        $data = json_encode(['siteCode' => $config['site_code'], ...$filter], JSON_THROW_ON_ERROR);
        $ciphertext = openssl_encrypt($data, self::CIPHER, $key, OPENSSL_RAW_DATA);
        if ($ciphertext === false) {
            throw new PlatformQueryFailure('configuration');
        }
        $encrypted = base64_encode($ciphertext);
        $time = now()->timestamp;
        $apiKey = $config['api_key'];
        $signature = md5("apiKey={$apiKey}&reqData={$encrypted}&reqTime={$time}&secretKey={$key}");

        try {
            $response = Http::asJson()->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(8)
                ->setHandler(app(PublicHttps::class))
                ->post($url, ['apiKey' => $apiKey, 'reqTime' => $time, 'reqData' => $encrypted, 'sign' => $signature]);
        } catch (ConnectionException) {
            throw new PlatformQueryFailure('transient');
        } catch (DomainException) {
            throw new PlatformQueryFailure('public_endpoint');
        }

        if ($onResponse !== null) {
            $body = mb_scrub(str_replace([$key, $apiKey, $encrypted, $signature], '[已隐藏]', $response->body()));
            $onResponse($body, $response->status());
        }

        if (in_array($response->status(), [401, 403], true)) {
            throw new PlatformQueryFailure('authentication');
        }
        if ($response->serverError() || in_array($response->status(), [408, 429], true)) {
            throw new PlatformQueryFailure('transient');
        }
        if (! $response->successful()) {
            throw new PlatformQueryFailure('schema');
        }

        return $this->decryptResponse($response->body(), $key);
    }

    private function acceptsEndpoint(string $endpoint): bool
    {
        $url = parse_url($endpoint);

        return PublicHttps::host($endpoint) !== null
            && ($url['path'] ?? null) === self::PATH
            && ! isset($url['query']) && ! isset($url['fragment']);
    }

    private function decryptResponse(#[SensitiveParameter] string $response, #[SensitiveParameter] string $key): array
    {
        $envelope = $this->json($response);
        $code = $envelope['code'] ?? null;
        if (is_int($code) || is_string($code)) {
            if ((string) $code === '111100194') {
                throw new PlatformQueryFailure('not_found');
            }
            if (in_array((string) $code, ['16001004', '1116001004'], true)) {
                throw new PlatformQueryFailure('ip_not_allowed');
            }
            if (in_array((string) $code, ['16001002', '16001003', '16001005', '16001006', '16001007', '16001008'], true)) {
                throw new PlatformQueryFailure('authentication');
            }
            if ((string) $code === '16001000') {
                throw new PlatformQueryFailure('transient');
            }
        }
        if (! in_array($code, [0, '0'], true) || ($envelope['success'] ?? true) !== true || ! is_string($envelope['data'] ?? null)) {
            throw new PlatformQueryFailure('schema');
        }

        $ciphertext = base64_decode($envelope['data'], true);
        $plain = $ciphertext === false ? false : openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA);
        if ($plain === false) {
            throw new PlatformQueryFailure('schema');
        }

        return $this->json($plain);
    }

    private function account(#[SensitiveParameter] array $data, #[SensitiveParameter] array $config, ?string $lookupPhone = null): ?PlatformAccount
    {
        $siteCode = $config['site_code'];
        if (array_key_exists('accountDetailInfo', $data)) {
            $detail = $data['accountDetailInfo'];
            if (! in_array($data['result'] ?? null, [0, '0'], true) || ! is_array($detail) || array_is_list($detail)) {
                throw new PlatformQueryFailure('schema');
            }

            $profit = PlatformNetProfit::fromAccountRow($detail, $config, ['wg-detail', $config['endpoint'], $siteCode]);

            return $this->accountFromRow([
                'useridx' => $detail['userIdx'] ?? null,
                'siteCode' => $detail['siteCode'] ?? null,
                // WG's account detail endpoint omits currency for the configured BRL site.
                'currency' => array_key_exists('currency', $detail) ? $detail['currency'] : 'BRL',
                'totalDeposit' => $detail['totalPayAmount'] ?? null,
                'validBet' => $detail['validBet'] ?? null,
                'registerTime' => $detail['registerTime'] ?? null,
                'firstPayTime' => $detail['firstPayTime'] ?? null,
                'phone' => $detail['phone'] ?? null,
            ], $siteCode, $profit, $lookupPhone);
        }

        if (! in_array($data['result'] ?? 0, [0, '0'], true)) {
            throw new PlatformQueryFailure('schema');
        }
        $rows = $data['list'] ?? null;
        $reportedTotal = $data['total'] ?? (is_array($rows) ? count($rows) : null);
        $total = is_int($reportedTotal) || is_string($reportedTotal)
            ? filter_var($reportedTotal, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) : false;
        if ($total === 0 && ($rows === [] || $rows === null)) {
            return null;
        }
        if (! is_array($rows) || ! array_is_list($rows) || $total === false) {
            throw new PlatformQueryFailure('schema');
        }
        if ($total > 1 || count($rows) > 1) {
            throw new PlatformQueryFailure('ambiguous');
        }
        if ($total !== 1 || count($rows) !== 1 || ! is_array($rows[0])) {
            throw new PlatformQueryFailure('schema');
        }

        $profit = PlatformNetProfit::fromAccountRow($rows[0], $config, ['wg-list', $config['endpoint'], $siteCode]);

        return $this->accountFromRow(['siteCode' => $rows[0]['siteCode'] ?? $siteCode] + $rows[0], $siteCode, $profit, $lookupPhone);
    }

    private function accountFromRow(#[SensitiveParameter] array $row, string $siteCode, ?PlatformNetProfit $profit, ?string $lookupPhone): PlatformAccount
    {
        $id = $row['useridx'] ?? null;
        $reportedSite = $row['siteCode'] ?? null;
        if ((! is_int($id) && ! is_string($id)) || ! preg_match('/\A[1-9][0-9]{0,39}\z/', (string) $id)
            || (! is_string($reportedSite) && ! is_int($reportedSite)) || (string) $reportedSite !== $siteCode
            || ($row['currency'] ?? null) !== 'BRL') {
            throw new PlatformQueryFailure('schema');
        }

        $phone = MemberPhone::normalize($row['phone'] ?? null);
        return new PlatformAccount((string) $id, $this->cents($row['totalDeposit'] ?? null), $this->cents($row['validBet'] ?? null), now()->utc(), $profit,
            $this->accountTime($row['registerTime'] ?? null), $this->accountTime($row['firstPayTime'] ?? null),
            preg_match(substr(MemberPhone::RULE, strlen('regex:')), $phone) ? $phone : $lookupPhone);
    }

    private function accountTime(mixed $value): ?CarbonImmutable
    {
        return (is_int($value) || is_string($value)) && preg_match('/\A[1-9]\d{9}\z/', (string) $value)
            ? CarbonImmutable::createFromTimestampUTC((int) $value)
            : null;
    }

    private function json(#[SensitiveParameter] string $value): array
    {
        try {
            $decoded = json_decode($value, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new PlatformQueryFailure('schema');
        }
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new PlatformQueryFailure('schema');
        }

        return $decoded;
    }

    private function cents(mixed $amount): int
    {
        if (is_float($amount) && is_finite($amount) && abs($amount) < 1_000_000_000_000) {
            // JSON numbers above this range must be strings to reliably preserve cents.
            $amount = json_encode($amount, JSON_THROW_ON_ERROR);
        } elseif (! is_int($amount) && (! is_string($amount) || ! preg_match('/\A[0-9]{1,24}(?:\.[0-9]{1,32})?\z/', $amount))) {
            throw new PlatformQueryFailure('schema');
        }

        try {
            $decimal = BigDecimal::of($amount);
            if (! $decimal->isNegative()) {
                return $decimal->multipliedBy(100)->toScale(0, RoundingMode::Down)->toInt();
            }
        } catch (MathException) {
            // A missing or invalid total is never treated as zero for settlement.
        }

        throw new PlatformQueryFailure('schema');
    }
}
