<?php

namespace App\Support\Broker;

use GuzzleHttp\RequestOptions;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\User;

/**
 * Socialite driver `broker`:authorization code + PKCE(S256),身分以 access token
 * 從 /oauth/userinfo 伺服器對伺服器讀回(sub、email、email_verified、name)。
 *
 * 授權頁走瀏覽器看得到的 base_url;換 token / 讀 userinfo 走 internal_url
 * (dbap 在容器裡,localhost 指的是自己)。
 */
class BrokerProvider extends AbstractProvider
{
    /** token、身分資料會送到這些網址:只有這些主機可用 http。 */
    private const PLAIN_HTTP_HOSTS = ['localhost', '127.0.0.1'];

    /** 容器連 host 的開發用名稱。只放寬伺服器端那條,瀏覽器那條不放。 */
    private const PLAIN_HTTP_INTERNAL_HOSTS = ['localhost', '127.0.0.1', 'host.docker.internal'];

    /** @var list<string> */
    protected $scopes = ['openid', 'email', 'profile'];

    protected $scopeSeparator = ' ';

    protected $usesPKCE = true;

    private string $baseUrl;

    private string $internalUrl;

    public function __construct(Request $request, string $clientId, string $clientSecret, string $redirectUrl, string $baseUrl, string $internalUrl)
    {
        parent::__construct($request, $clientId, $clientSecret, $redirectUrl);

        $this->baseUrl = self::assertSecure($baseUrl, self::PLAIN_HTTP_HOSTS);
        $this->internalUrl = self::assertSecure($internalUrl !== '' ? $internalUrl : $baseUrl, self::PLAIN_HTTP_INTERNAL_HOSTS);
    }

    protected function getAuthUrl($state): string
    {
        return $this->buildAuthUrlFromBase($this->baseUrl.'/oauth/authorize', $state);
    }

    protected function getTokenUrl(): string
    {
        return $this->internalUrl.'/oauth/token';
    }

    /** @return array<string, mixed> */
    protected function getUserByToken($token): array
    {
        $response = $this->getHttpClient()->get($this->internalUrl.'/oauth/userinfo', [
            RequestOptions::HEADERS => ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'],
        ]);

        return json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $user */
    protected function mapUserToObject(array $user): User
    {
        return (new User)->setRaw($user)->map([
            'id' => $user['sub'] ?? null,
            'email' => $user['email'] ?? null,
            'name' => $user['name'] ?? null,
        ]);
    }

    /** @param list<string> $plainHttpHosts */
    private static function assertSecure(string $url, array $plainHttpHosts): string
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');

        if ($host === '' || ! ($scheme === 'https' || ($scheme === 'http' && in_array($host, $plainHttpHosts, true)))) {
            throw new InvalidArgumentException('Broker URL must be https (plain http only for local hosts).');
        }

        return rtrim($url, '/');
    }
}
