<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Discord webhook URL 白名單(SSRF 防護)。
 *
 * 這個欄位的值最後會由伺服器自己去 POST。只驗「是不是合法 URL」等於給了一支
 * 「以伺服器身分打任意位址」的端點:內網服務(http://dbap:8000/internal/*)、
 * 雲端 metadata(169.254.169.254)都在同一個網路裡。欄位語意本來就只有一種合法目標,
 * 所以用主機白名單擋死,而不是黑名單過濾 IP(黑名單永遠漏:DNS rebinding、十進位 IP、
 * 重導向……)。
 */
class DiscordWebhookUrl implements ValidationRule
{
    private const HOSTS = ['discord.com', 'discordapp.com', 'canary.discord.com', 'ptb.discord.com'];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        $parts = parse_url($value);
        $scheme = mb_strtolower((string) ($parts['scheme'] ?? ''));
        $host = mb_strtolower((string) ($parts['host'] ?? ''));

        if ($scheme !== 'https' || ! in_array($host, self::HOSTS, true)) {
            $fail('webhook URL 必須是 https 的 Discord 網址(discord.com / discordapp.com)。');
        }
    }
}
