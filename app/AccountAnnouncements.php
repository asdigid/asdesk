<?php

namespace App;

use App\Contracts\AnnouncementAudienceProvider;
use App\Models\HostingAccount;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Illuminate\Support\Str;

class AccountAnnouncements
{
    public static function mailer(): ?string
    {
        return OutboundMail::transport();
    }

    public const EDITOR_TAGS = ['a', 'b', 'blockquote', 'br', 'div', 'em', 'h2', 'h3', 'i', 'li', 'ol', 'p', 's', 'strong', 'u', 'ul'];

    public const DISCARDED_TAGS = ['head', 'iframe', 'math', 'object', 'script', 'style', 'svg', 'template', 'textarea'];

    public static function formattedMessage(string $message, string $format = 'rich'): string
    {
        if ($format === 'visual') {
            $document = HTMLDocument::createFromString($message, LIBXML_NOERROR, 'UTF-8');

            $body = $document->querySelector('body');

            return $body ? self::cleanChildren($body) : '';
        }

        return Str::markdown($message, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
    }

    private static function cleanChildren(Node $parent): string
    {
        $html = '';
        foreach ($parent->childNodes as $node) {
            if ($node->nodeType === XML_TEXT_NODE) {
                $html .= e($node->nodeValue);
            } elseif ($node instanceof Element && ! in_array($node->localName, self::DISCARDED_TAGS, true)) {
                $tag = $node->localName;
                $content = self::cleanChildren($node);
                if ($tag === 'br') {
                    $html .= '<br>';
                } elseif ($tag === 'a') {
                    $url = trim($node->getAttribute('href') ?? '');
                    $html .= preg_match('~\Ahttps?://~i', $url) && filter_var($url, FILTER_VALIDATE_URL)
                        ? '<a href="'.e($url).'">'.$content.'</a>' : $content;
                } elseif (in_array($tag, self::EDITOR_TAGS, true)) {
                    $html .= '<'.$tag.'>'.$content.'</'.$tag.'>';
                } else {
                    $html .= $content;
                }
            }
        }

        return $html;
    }

    public static function plainMessage(string $html): string
    {
        $html = preg_replace('~<a href="([^"]+)">(.*?)</a>~s', '$2 ($1)', $html);
        $html = str_replace('<li>', '- ', $html);
        $html = preg_replace('~<br>|</(?:p|div|h[23]|li|blockquote)>~', "\n", $html);

        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** @return list<string> */
    public static function recipients(string $audience = 'users'): array
    {
        if ($audience !== 'users') {
            foreach (app()->tagged(AnnouncementAudienceProvider::class) as $provider) {
                if ($provider->key() === $audience) {
                    return self::validRecipients($provider->recipients());
                }
            }

            return [];
        }

        $recipients = HostingAccount::query()->whereIn('status', ['active', 'ssl_pending', 'suspended'])->pluck('contact_email')->all();

        return self::validRecipients($recipients);
    }

    /** @return array<string, string> */
    public static function audiences(): array
    {
        $audiences = ['users' => 'All users'];
        foreach (app()->tagged(AnnouncementAudienceProvider::class) as $provider) {
            $audiences[$provider->key()] = $provider->label();
        }

        return $audiences;
    }

    /** @param iterable<mixed> $recipients
     * @return list<string>
     */
    private static function validRecipients(iterable $recipients): array
    {
        return collect($recipients)->map(fn ($email) => strtolower(trim((string) $email)))
            ->filter(fn ($email) => strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL))
            ->unique()->sort()->values()->all();
    }
}
