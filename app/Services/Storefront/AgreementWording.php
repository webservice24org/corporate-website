<?php

declare(strict_types=1);

namespace App\Services\Storefront;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

final class AgreementWording
{
    public const BREAK = '[[PAGE_BREAK]]';
    private const TAGS = ['p','div','br','strong','b','em','i','u','s','strike','sub','sup','ul','ol','li','blockquote','hr','a','span','code','pre','h1','h2','h3','h4','h5','h6'];
    private const DROP = ['script','style','iframe','svg','math','img','object','embed','template','form','input','video','audio','link','meta','base'];

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function fromPlain(string $text): string
    {
        return implode('', array_map(fn($line) => '<p>'.($line === '' ? '<br>' : self::escape($line)).'</p>', preg_split('/\r\n|\r|\n/', $text)));
    }

    public static function text(string $html): string
    {
        return html_entity_decode(strip_tags(preg_replace('/<\/(?:p|div|li|h[1-6])>|<br\s*\/?\s*>/i', ' ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function style(string $style): string
    {
        $result = [];
        foreach (explode(';', $style) as $part) {
            if (!str_contains($part, ':')) continue;
            [$key, $value] = array_map('trim', explode(':', $part, 2));
            $key = strtolower($key);
            $valid = match ($key) {
                'text-align' => preg_match('/^(left|right|center|justify|start|end)$/iD', $value),
                'font-family' => preg_match('/^[a-zA-Z0-9 ,\x27\x22-]{1,100}$/D', $value),
                'font-size' => preg_match('/^(?:[8-9]|[1-3][0-9]|4[0-8])(?:\.\d{1,2})?(?:px|pt)$/iD', $value) || preg_match('/^[0-2](?:\.\d{1,2})?(?:em|rem)$/iD', $value),
                'color','background-color' => preg_match('/^(?:#[0-9a-f]{3,8}|[a-z]{1,20}|rgba?\([0-9.,% ]{1,45}\))$/iD', $value),
                'font-weight' => preg_match('/^(?:normal|bold|[1-9]00)$/iD', $value),
                'font-style' => preg_match('/^(?:normal|italic|oblique)$/iD', $value),
                'text-decoration' => preg_match('/^(?:none|underline|line-through)(?: (?:underline|line-through))?$/iD', $value),
                'margin-left','padding-left','text-indent' => preg_match('/^(?:0|[1-9][0-9]?(?:\.\d{1,2})?(?:px|pt)|[0-4](?:\.\d{1,2})?em)$/iD', $value),
                default => false,
            };
            if ($valid) $result[] = $key.':'.$value;
        }
        return implode(';', $result);
    }

    public static function sanitize(string $html, array $tokens = [], bool $breaks = false): string
    {
        if ($html === '') return '';
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            if (!$doc->loadHTML('<!doctype html><html><head><meta charset="UTF-8"></head><body>'.$html.'</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) return '';
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $body = $doc->getElementsByTagName('body')->item(0);
        if (!$body) return '';
        $result = '';
        foreach ($body->childNodes as $node) $result .= self::node($node, $tokens, $breaks, 0);
        return $result;
    }

    private static function node(DOMNode $node, array $tokens, bool $breaks, int $depth): string
    {
        if ($depth > 60) return '';
        if ($node instanceof DOMText) return self::escape(strtr($node->nodeValue ?? '', $tokens));
        if (!$node instanceof DOMElement) return '';
        $tag = strtolower($node->tagName);
        if (in_array($tag, self::DROP, true)) return '';
        if ($breaks && $depth === 0 && in_array($tag, ['p','div'], true) && trim($node->textContent) === self::BREAK) {
            return '<div class="agreement-page-break" aria-hidden="true"></div>';
        }
        $children = '';
        foreach ($node->childNodes as $child) $children .= self::node($child, $tokens, $breaks, $depth+1);
        if (!in_array($tag, self::TAGS, true)) return $children;
        $attrs = '';
        $style = self::style($node->getAttribute('style'));
        if ($style !== '') $attrs .= ' style="'.self::escape($style).'"';
        if ($tag === 'a') {
            $href = trim($node->getAttribute('href'));
            if (preg_match('~^(?:https?://|mailto:)[^\s\x00-\x1f]+$~iD', $href)) $attrs .= ' href="'.self::escape($href).'" rel="noopener noreferrer nofollow"';
        }
        if ($tag === 'ol' && preg_match('/^[1-9]\d{0,5}$/D', $node->getAttribute('start'))) $attrs .= ' start="'.$node->getAttribute('start').'"';
        return '<'.$tag.$attrs.'>'.(in_array($tag,['br','hr'],true) ? '' : $children.'</'.$tag.'>');
    }
}
