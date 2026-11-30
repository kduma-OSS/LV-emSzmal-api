<?php

declare(strict_types=1);

namespace KDuma\emSzmalAPI;

use DateTimeImmutable;
use Exception;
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

        $data = json_decode((string) $response->getBody(), true);

        return new Session(id: (string) ($data['SessionId'] ?? ''));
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

        $response = json_decode((string) $response->getBody(), true);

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

            return json_decode((string) $response->getBody(), true);
        });

        $accounts = [];

        foreach ($data['Accounts'] as $account) {
            $accounts[] = new Account(
                (string) ($account['AccountNumber'] ?? ''),
                (string) ($account['AccountCurrency'] ?? ''),
                Money::fromFloat((float) ($account['AccountAvailableFunds'] ?? 0)),
                Money::fromFloat((float) ($account['AccountBalance'] ?? 0))
            );
        }

        return $accounts;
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

            return json_decode((string) $response->getBody(), true);
        });

        $transactions = [];

        foreach ($data['Transactions'] as $transaction) {
            $transactions[] = new Transaction(
                (string) ($transaction['TransactionRefNumber'] ?? ''),
                new DateTimeImmutable((string) $transaction['TransactionOperationDate']),
                new DateTimeImmutable((string) $transaction['TransactionBookingDate']),
                Money::fromFloat((float) ($transaction['TransactionAmount'] ?? 0)),
                Money::fromFloat((float) ($transaction['TransactionBalance'] ?? 0)),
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
