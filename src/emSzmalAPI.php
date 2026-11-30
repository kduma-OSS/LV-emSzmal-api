<?php

declare(strict_types=1);

namespace KDuma\emSzmalAPI;

use DateTimeImmutable;
use Exception;
use UnexpectedValueException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\HandlerStack;
use KDuma\emSzmalAPI\CacheProviders\CacheProviderInterface;
use KDuma\emSzmalAPI\CacheProviders\NoCacheProvider;
use KDuma\emSzmalAPI\DTO\Account;
use KDuma\emSzmalAPI\DTO\BankCredentials;
use KDuma\emSzmalAPI\DTO\SecondPhaseAuthenticationData;
use KDuma\emSzmalAPI\DTO\Session;
use KDuma\emSzmalAPI\Values\Money;
use KDuma\emSzmalAPI\DTO\Transaction;

/**
 * Class emSzmalAPI.
 */
class emSzmalAPI
{
    protected readonly Client $client;
    protected readonly HandlerStack $handler;
    private ?string $session_id = null;

    /** @var callable|null PHP does not allow `callable` as a property type. */
    protected mixed $default_bank_credentials_resolver = null;

    public function __construct(
        public readonly string $api_id,
        public readonly string $api_key,
        public readonly int $timeout = 120,
        public readonly CacheProviderInterface $cache_provider = new NoCacheProvider(),
        ?HandlerStack $handler = null,
    )
    {
        $this->handler = $handler ?? HandlerStack::create();

        $this->client = new Client([
            'base_uri' => 'https://web.emszmal.pl/',
            'timeout'  => $timeout,
            'cookies' => true,
            'handler' => $this->handler,
        ]);
    }

    /**
     * Pushes a Guzzle middleware onto the end of the handler stack, i.e. closest to the
     * transport handler (below http_errors and cookies). Such middleware sees every HTTP
     * status as a fulfilled response; rejections are only transport-level errors.
     */
    public function pushMiddleware(callable $middleware, string $name = ''): static
    {
        $this->handler->push($middleware, $name);

        return $this;
    }

    /**
     * @throws GuzzleException
     */
    public function SayHello(): Session
    {
        $response = $this->client->post('/api/Common/SayHello', [
            'json' => [
                'License' => [
                    'APIId' => $this->api_id,
                    'APIKey' => $this->api_key,
                ],
            ],
        ]);

        $data = $this->decodeResponse($response, 'SayHello');

        return new Session(id: $this->requireString($data, 'SessionId', 'SayHello'));
    }

    /**
     * @throws Exception|GuzzleException
     */
    public function GetSecondPhaseAuthenticationData(Session $session, string|BankCredentials|null $credentials = null): SecondPhaseAuthenticationData
    {
        $credentials = $this->GetCredentials($credentials);

        $response = $this->client->post('/api/SessionManager/GetSecondPhaseAuthenticationData', [
            'json' => $credentials->toArray() + [
                    'SessionId' => $session->id,
                    'License' => [
                        'APIId' => $this->api_id,
                        'APIKey' => $this->api_key,
                    ],
                ],
            'cookies' => $session->toCookieJar()
        ]);

        $response = $this->decodeResponse($response, 'GetSecondPhaseAuthenticationData');

        return new SecondPhaseAuthenticationData(
            AuthenticationMethod: (string) ($response['AuthenticationMethod'] ?? ''),
            PreAuthenticationCode: (string) ($response['PreAuthenticationCode'] ?? ''),
            AuthenticationCodeHint: (string) ($response['AuthenticationCodeHint'] ?? ''),
        );
    }

    /**
     * @throws Exception|GuzzleException
     */
    public function DoSecondPhaseAuthentication(Session $session, string $AuthenticationCode, string|BankCredentials|null $credentials = null): void
    {
        $credentials = $this->GetCredentials($credentials);

        $response = $this->client->post('/api/SessionManager/DoSecondPhaseAuthentication', [
            'json' => $credentials->toArray() + [
                    'SessionId' => $session->id,
                    'License' => [
                        'APIId' => $this->api_id,
                        'APIKey' => $this->api_key,
                    ],
                    'AuthenticationCode' => $AuthenticationCode,
                ],
            'cookies' => $session->toCookieJar()
        ]);
    }

    /**
     * @return Account[]
     * @throws Exception|GuzzleException
     */
    public function GetAccountsList(Session $session, string|BankCredentials|null $credentials = null): array
    {
        $credentials = $this->GetCredentials($credentials);

        $cache_key = 'GetAccountsList.'.$credentials->provider.'.'.$credentials->login;
        $data = $this->cache_provider->cache($cache_key, function () use ($credentials, $session) {
            $response = $this->client->post('/api/Accounts/GetAccountsList', [
                'json' => $credentials->toArray() + [
                    'SessionId' => $session->id,
                    'License' => [
                        'APIId' => $this->api_id,
                        'APIKey' => $this->api_key,
                    ],
                ],
                'cookies' => $session->toCookieJar()
            ]);

            $data = $this->decodeResponse($response, 'GetAccountsList');
            $this->mapAccounts($data); // validate before the response is cached

            return $data;
        });

        return $this->mapAccounts($data);
    }

    /**
     * @return Transaction[]
     * @throws Exception|GuzzleException
     */
    public function GetAccountHistory(
        Session $session,
        string $account_number,
        DateTimeImmutable|string $date_since,
        DateTimeImmutable|string $date_to,
        string|BankCredentials|null $credentials = null
    ): array
    {
        $credentials = $this->GetCredentials($credentials);

        if (! $date_since instanceof DateTimeImmutable) {
            $date_since = new DateTimeImmutable($date_since);
        }

        if (! $date_to instanceof DateTimeImmutable) {
            $date_to = new DateTimeImmutable($date_to);
        }

        $cache_key = 'GetAccountHistory.'.$credentials->provider.'.'.$credentials->login.'.'.$account_number.'.'.$date_since->format('Y-m-d').'.'.$date_to->format('Y-m-d');
        $data = $this->cache_provider->cache($cache_key, function () use ($account_number, $date_since, $date_to, $credentials, $session) {
            $response = $this->client->post('/api/Accounts/GetAccountHistory', [
                'json' => $credentials->toArray() + [
                    'SessionId' => $session->id,
                    'Data' => [
                        'AccountNumber' => $account_number,
                        'DateSince' => $date_since->format('Y-m-d'),
                        'DateTo' => $date_to->format('Y-m-d'),
                    ],
                    'License' => [
                        'APIId' => $this->api_id,
                        'APIKey' => $this->api_key,
                    ],
                ],
                'cookies' => $session->toCookieJar()
            ]);

            $data = $this->decodeResponse($response, 'GetAccountHistory');
            $this->mapTransactions($data); // validate before the response is cached

            return $data;
        });

        return $this->mapTransactions($data);
    }

    /**
     * @return Account[]
     * @throws UnexpectedValueException
     */
    private function mapAccounts(array $data): array
    {
        $context = 'GetAccountsList';
        $accounts = [];

        foreach ($this->requireList($data, 'Accounts', $context) as $account) {
            if (! is_array($account)) {
                throw new UnexpectedValueException("Invalid emSzmal response from {$context}: entry of 'Accounts' is not an object.");
            }

            $accounts[] = new Account(
                $this->requireString($account, 'AccountNumber', $context),
                (string) ($account['AccountCurrency'] ?? ''),
                Money::fromFloat($this->requireAmount($account, 'AccountAvailableFunds', $context)),
                Money::fromFloat($this->requireAmount($account, 'AccountBalance', $context))
            );
        }

        return $accounts;
    }

    /**
     * @return Transaction[]
     * @throws UnexpectedValueException
     */
    private function mapTransactions(array $data): array
    {
        $context = 'GetAccountHistory';
        $transactions = [];

        foreach ($this->requireList($data, 'Transactions', $context) as $transaction) {
            if (! is_array($transaction)) {
                throw new UnexpectedValueException("Invalid emSzmal response from {$context}: entry of 'Transactions' is not an object.");
            }

            $transactions[] = new Transaction(
                (string) ($transaction['TransactionRefNumber'] ?? ''),
                $this->requireDate($transaction, 'TransactionOperationDate', $context),
                $this->requireDate($transaction, 'TransactionBookingDate', $context),
                Money::fromFloat($this->requireAmount($transaction, 'TransactionAmount', $context)),
                Money::fromFloat($this->requireAmount($transaction, 'TransactionBalance', $context)),
                (string) ($transaction['TransactionType'] ?? ''),
                (string) ($transaction['TransactionDescription'] ?? ''),
                (string) ($transaction['TransactionPartnerName'] ?? ''),
                (string) ($transaction['TransactionPartnerAccountNo'] ?? ''),
                (string) ($transaction['TransactionPaymentDetails'] ?? '')
            );
        }

        return $transactions;
    }

    /**
     * @throws UnexpectedValueException
     */
    private function decodeResponse(\Psr\Http\Message\ResponseInterface $response, string $context): array
    {
        $data = json_decode((string) $response->getBody(), true);

        if (! is_array($data)) {
            throw new UnexpectedValueException("Invalid emSzmal response from {$context}: body is not a JSON object.");
        }

        return $data;
    }

    /**
     * @throws UnexpectedValueException
     */
    private function requireList(array $data, string $key, string $context): array
    {
        if (! isset($data[$key]) || ! is_array($data[$key])) {
            throw new UnexpectedValueException("Invalid emSzmal response from {$context}: missing or invalid '{$key}'.");
        }

        return $data[$key];
    }

    /**
     * @throws UnexpectedValueException
     */
    private function requireString(array $data, string $key, string $context): string
    {
        $value = $data[$key] ?? null;

        if (! is_string($value) && ! is_int($value)) {
            throw new UnexpectedValueException("Invalid emSzmal response from {$context}: missing or invalid '{$key}'.");
        }

        $value = (string) $value;

        if ($value === '') {
            throw new UnexpectedValueException("Invalid emSzmal response from {$context}: empty '{$key}'.");
        }

        return $value;
    }

    /**
     * Accepts int, float or numeric string.
     *
     * @throws UnexpectedValueException
     */
    private function requireAmount(array $data, string $key, string $context): float
    {
        $value = $data[$key] ?? null;

        if (! (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) || ! is_finite((float) $value)) {
            throw new UnexpectedValueException("Invalid emSzmal response from {$context}: missing or non-numeric '{$key}'.");
        }

        return (float) $value;
    }

    /**
     * @throws UnexpectedValueException
     */
    private function requireDate(array $data, string $key, string $context): DateTimeImmutable
    {
        $value = $this->requireString($data, $key, $context);

        try {
            return new DateTimeImmutable($value);
        } catch (Exception) {
            throw new UnexpectedValueException("Invalid emSzmal response from {$context}: invalid date in '{$key}'.");
        }
    }

    /**
     * @throws GuzzleException
     */
    public function SayBye(Session $session): bool
    {
        $this->client->post('/api/Common/SayBye', [
            'json' => [
                'SessionId' => $session->id,
                'License' => [
                    'APIId' => $this->api_id,
                    'APIKey' => $this->api_key,
                ],
            ],
            'cookies' => $session->toCookieJar()
        ]);

        return true;
    }

    public function setDefaultBankCredentialsResolver(?callable $default_bank_credentials_resolver = null): static
    {
        $this->default_bank_credentials_resolver = $default_bank_credentials_resolver;

        return $this;
    }

    /**
     * @throws Exception
     */
    protected function GetCredentials(string|BankCredentials|null $credentials = null): BankCredentials
    {
        if ($credentials instanceof BankCredentials) {
            return $credentials;
        }

        if ($this->default_bank_credentials_resolver) {
            $resolver = $this->default_bank_credentials_resolver;

            return is_null($credentials) ? $resolver() : $resolver($credentials);
        }

        throw new Exception('Missing BankCredentials');
    }
}
