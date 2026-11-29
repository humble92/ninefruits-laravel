<?php

namespace App\Domain\Lms\Connectors\Support;

use App\Models\Lms\LmsPlatform;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\Factory as HttpFactory;

/**
 * OAuth 2.0 client credentials tokens for the platforms that use them (Open edX,
 * Blackboard Learn, D2L Brightspace), cached per platform until shortly before they
 * expire. The cache key changes with the credentials, so replacing them takes effect at
 * once; a connector that gets 401 forgets the token and the queue retry fetches a new one.
 */
class OAuthTokens
{
    public function __construct(private readonly HttpFactory $http, private readonly Cache $cache) {}

    /**
     * @param  array<string, string>  $form  grant parameters (client id and secret in the body, or use $basic)
     * @param  array{0: string, 1: string}|null  $basic  client id and secret as HTTP basic authentication
     */
    public function clientCredentials(LmsPlatform $platform, string $url, array $form, ?array $basic = null): string
    {
        $key = $this->key($platform, $url);
        $cached = $this->cache->get($key);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $request = $this->http->timeout(PlatformOptions::timeout($platform))->asForm()->acceptJson();

        if ($basic !== null) {
            $request = $request->withBasicAuth($basic[0], $basic[1]);
        }

        $response = $request->post($url, ['grant_type' => 'client_credentials', ...$form]);
        $token = $response->json('access_token');

        if ($response->failed() || ! is_string($token) || $token === '') {
            throw LmsConnectorException::request($platform->driver->value, 'OAuth token', $response);
        }

        $this->cache->put($key, $token, max(60, (int) $response->json('expires_in', 3600) - 60));

        return $token;
    }

    public function forget(LmsPlatform $platform, string $url): void
    {
        $this->cache->forget($this->key($platform, $url));
    }

    private function key(LmsPlatform $platform, string $url): string
    {
        return "lms:{$platform->id}:token:".hash('sha256', $url.'|'.json_encode($platform->credentials));
    }
}
