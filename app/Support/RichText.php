<?php

namespace App\Support;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Conținutul articolelor de blog scris în editorul vizual (HTML).
 * La salvare se păstrează DOAR etichetele de formatare permise (fără scripturi, stiluri sau evenimente),
 * iar video-urile doar de pe YouTube. Articolele vechi (text simplu) se afișează ca până acum.
 */
class RichText
{
    protected const YOUTUBE = '~^https://www\.youtube(?:-nocookie)?\.com/embed/[A-Za-z0-9_-]{6,20}(?:\?[A-Za-z0-9_=&;.-]*)?$~';

    public static function sanitize(?string $html): ?string
    {
        if ($html === null || trim($html) === '') {
            return null;
        }
        if (! self::isHtml($html)) {
            return $html; // text simplu rămâne text simplu
        }
        $config = (new HtmlSanitizerConfig)
            ->allowElement('p', ['style'])
            ->allowElement('h2', ['style'])
            ->allowElement('h3', ['style'])
            ->allowElement('h4')
            ->allowElement('strong')->allowElement('b')->allowElement('em')->allowElement('i')->allowElement('u')->allowElement('s')
            ->allowElement('br')->allowElement('hr')
            ->allowElement('ul')->allowElement('ol', ['start'])->allowElement('li')
            ->allowElement('blockquote')->allowElement('code')->allowElement('pre')
            ->allowElement('a', ['href', 'target', 'rel'])
            ->allowElement('img', ['src', 'alt', 'title'])
            ->allowElement('figure')->allowElement('figcaption')
            ->allowElement('div', ['data-youtube-video'])
            ->allowElement('iframe', ['src', 'width', 'height', 'allowfullscreen'])
            ->allowLinkSchemes(['https', 'http', 'mailto', 'tel'])
            ->allowMediaSchemes(['https', 'http'])
            ->allowRelativeLinks()
            ->allowRelativeMedias()
            ->forceAttribute('a', 'rel', 'noopener nofollow')
            ->withMaxInputLength(200000);
        $clean = (new HtmlSanitizer($config))->sanitize($html);

        // Doar alinierea textului rămâne din „style”; iframe-urile doar spre YouTube.
        $clean = preg_replace_callback('/ style="([^"]*)"/', fn ($m) => preg_match('/text-align:\s*(left|center|right|justify)/', html_entity_decode($m[1]), $a) ? ' style="text-align: '.$a[1].'"' : '', $clean);
        $clean = preg_replace_callback('~<iframe\b[^>]*>.*?</iframe>~is', function ($m) {
            return preg_match('/src="([^"]+)"/', $m[0], $s) && preg_match(self::YOUTUBE, html_entity_decode($s[1]))
                ? '<iframe src="'.$s[1].'" width="640" height="360" allowfullscreen="true"></iframe>'
                : '';
        }, $clean);

        return trim((string) $clean) === '' ? null : $clean;
    }

    public static function isHtml(?string $text): bool
    {
        return (bool) preg_match('/<(p|h[1-6]|ul|ol|li|blockquote|strong|em|a|img|br|div|figure|iframe)\b/i', (string) $text);
    }

    /** HTML gata de afișat (articolele vechi, text simplu, primesc paragrafe). */
    public static function render(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }
        if (self::isHtml($text)) {
            return (string) self::sanitize($text);
        }
        $paragraphs = preg_split("/\R{2,}/", trim($text)) ?: [];

        return implode("\n", array_map(fn ($p) => '<p>'.nl2br(e($p), false).'</p>', $paragraphs));
    }

    /** Conținutul de pus în editor (text simplu → paragrafe). */
    public static function forEditor(?string $text): string
    {
        return self::render($text);
    }

    public static function readingMinutes(?string $text): int
    {
        $words = str_word_count(strip_tags(html_entity_decode((string) $text)), 0, 'ăâîșțşţĂÂÎȘȚŞŢáéíóöőúüűÁÉÍÓÖŐÚÜŰ');

        return max(1, (int) ceil($words / 200));
    }
}
