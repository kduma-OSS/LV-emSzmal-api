# emSzmal Banking API Wrapper

[![Latest Stable Version](https://poser.pugx.org/kduma/emszmal-api/v/stable.svg)](https://packagist.org/packages/kduma/emszmal-api)
[![Total Downloads](https://poser.pugx.org/kduma/emszmal-api/downloads.svg)](https://packagist.org/packages/kduma/emszmal-api)
[![License](https://poser.pugx.org/kduma/emszmal-api/license.svg)](https://packagist.org/packages/kduma/emszmal-api)

PHP wrapper for the [emSzmal](https://emszmal.pl) banking API — enables fetching account data and transaction history from Polish banks.

Full documentation: [opensource.duma.sh/libraries/php/emszmal](https://opensource.duma.sh/libraries/php/emszmal)

## Requirements

- PHP `^8.3`
- Laravel `^12.0 || ^13.0` (optional — also works as plain PHP)

## Installation

```bash
composer require kduma/emszmal-api
```

## Usage

```php
$api = new \KDuma\emSzmalAPI\emSzmalAPI(
    api_id: $api_id,
    api_key: $api_key,
    cache_provider: new \KDuma\emSzmalAPI\CacheProviders\NoCacheProvider(),
);

$session = $api->SayHello();

$accounts = $api->GetAccountsList(
    session: $session,
    credentials: new \KDuma\emSzmalAPI\DTO\BankCredentials(
        provider: \KDuma\emSzmalAPI\Enums\Bank::PKOiPKO,
        login: 'login',
        password: 'password',
        user_context: '',
        token_value: '',
    ),
);

$api->SayBye(session: $session);
```

In Laravel, you can resolve the client from the container after adding credentials to `.env`:

```php
$api = app(\KDuma\emSzmalAPI\emSzmalAPI::class);
```


## Custom Guzzle handler stack and middleware

You can pass your own `GuzzleHttp\HandlerStack` as the last constructor argument (for example one built around a mock handler in tests):

```php
$stack = \GuzzleHttp\HandlerStack::create();

$api = new \KDuma\emSzmalAPI\emSzmalAPI(
    api_id: $api_id,
    api_key: $api_key,
    handler: $stack,
);
```

Use `pushMiddleware()` to add a Guzzle middleware to the client. It is appended to the end of the stack, i.e. closest to the transport handler (below `http_errors` and `cookies`), so it sees every HTTP status as a fulfilled response — rejections are transport errors only. Exceptions such as `ClientException` are still thrown afterwards by the client.

```php
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

$api->pushMiddleware(function (callable $handler) use ($logger) {
    return function (RequestInterface $request, array $options) use ($handler, $logger) {
        return $handler($request, $options)->then(function (ResponseInterface $response) use ($request, $logger) {
            $logger->info('emSzmal request', [
                'uri' => (string) $request->getUri(),
                'status' => $response->getStatusCode(),
            ]);

            return $response;
        });
    };
}, 'logging');
```
