<?php
declare(strict_types=1);

namespace RajuBoard;
use DOMDocument, DOMNode, DOMText, DOMElement;

// 본문 HTML 정리. 편집기가 보낸 HTML 에서 허용 목록에 있는 태그와 속성만 남긴다.
// 스크립트·이벤트 속성·javascript: 주소·외부 iframe(유튜브 제외)은 모두 없앤다.

const RB_ALLOWED_TAGS = [
    'p' => ['style'], 'br' => [], 'hr' => [], 'h2' => ['style'], 'h3' => ['style'], 'h4' => ['style'],
    'strong' => [], 'b' => [], 'em' => [], 'i' => [], 'u' => [], 's' => [], 'sub' => [], 'sup' => [], 'mark' => [], 'code' => [], 'pre' => [],
    'blockquote' => [], 'ul' => [], 'ol' => ['start'], 'li' => [],
    'a' => ['href', 'target'], 'img' => ['src', 'alt', 'width', 'height'], 'figure' => [], 'figcaption' => [],
    'table' => [], 'caption' => [], 'thead' => [], 'tbody' => [], 'tfoot' => [], 'tr' => [], 'th' => ['colspan', 'rowspan'], 'td' => ['colspan', 'rowspan'],
    'iframe' => ['src', 'width', 'height', 'allowfullscreen'], 'div' => [], 'span' => [],
];
/** 내용까지 통째로 버리는 태그 */
const RB_DROP_TAGS = ['script', 'style', 'object', 'embed', 'form', 'input', 'button', 'textarea', 'select', 'option', 'noscript', 'template', 'svg', 'math', 'link', 'meta', 'base', 'frame', 'frameset', 'title', 'head'];

function rb_sanitize_html(string $html): string
{
    $html = trim($html);
    if ($html === '') return '';
    $doc = new DOMDocument('1.0', 'UTF-8');
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><html><body><div id="rb-root">' . $html . '</div></body></html>', LIBXML_NONET | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $root = $doc->getElementById('rb-root');
    if (!$root) return '';
    rb_sanitize_children($root);
    $out = '';
    foreach ($root->childNodes as $n) $out .= $doc->saveHTML($n);
    return trim($out);
}

function rb_sanitize_children(DOMNode $parent): void
{
    $children = [];
    foreach ($parent->childNodes as $c) $children[] = $c;
    foreach ($children as $node) {
        if ($node instanceof DOMText) continue;
        if (!$node instanceof DOMElement) { // 주석, 처리 명령 등
            $parent->removeChild($node);
            continue;
        }
        $tag = strtolower($node->nodeName);
        if (in_array($tag, RB_DROP_TAGS, true)) {
            $parent->removeChild($node);
            continue;
        }
        if (!isset(RB_ALLOWED_TAGS[$tag])) { // 모르는 태그는 벗기고 안의 내용은 남긴다
            rb_sanitize_children($node);
            while ($node->firstChild) $parent->insertBefore($node->firstChild, $node);
            $parent->removeChild($node);
            continue;
        }
        if ($tag === 'iframe' && youtube_embed_src((string)$node->getAttribute('src')) === null) {
            $parent->removeChild($node);
            continue;
        }
        rb_sanitize_attrs($node, $tag);
        if ($tag === 'img' && !$node->hasAttribute('src')) {
            $parent->removeChild($node);
            continue;
        }
        rb_sanitize_children($node);
    }
}

function rb_sanitize_attrs(DOMElement $el, string $tag): void
{
    $allowed = RB_ALLOWED_TAGS[$tag];
    $attrs = [];
    foreach ($el->attributes as $a) $attrs[strtolower($a->name)] = $a->value;
    foreach (array_keys($attrs) as $name) $el->removeAttribute($name);
    foreach ($attrs as $name => $v) {
        if (!in_array($name, $allowed, true)) continue;
        $v = trim($v);
        $keep = match ($name) {
            'href' => rb_safe_href($v),
            'src' => $tag === 'iframe' ? youtube_embed_src($v) : rb_safe_img_src($v),
            'style' => preg_match('/(?:^|;)\s*text-align\s*:\s*(left|center|right|justify)\s*(?:;|$)/i', $v, $m) ? 'text-align: ' . strtolower($m[1]) : null,
            'target' => $v === '_blank' ? '_blank' : null,
            'width', 'height' => preg_match('/^\d{1,4}%?$/', $v) ? $v : null,
            'colspan', 'rowspan', 'start' => preg_match('/^\d{1,3}$/', $v) ? $v : null,
            'allowfullscreen' => 'allowfullscreen',
            'alt' => mb_substr($v, 0, 300),
            default => null,
        };
        if ($keep !== null) $el->setAttribute($name, $keep);
    }
    if ($tag === 'a' && $el->getAttribute('target') === '_blank') $el->setAttribute('rel', 'noopener noreferrer');
    if ($tag === 'iframe') {
        $el->setAttribute('loading', 'lazy');
        $el->setAttribute('allow', 'accelerometer; encrypted-media; gyroscope; picture-in-picture');
        $el->setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
    }
    if ($tag === 'img') {
        $el->setAttribute('loading', 'lazy');
        // 다른 사이트의 사진: 그 사이트에 어느 글에서 왔는지 알리지 않는다
        if (rb_is_external((string)$el->getAttribute('src'))) $el->setAttribute('referrerpolicy', 'no-referrer');
    }
}

/** 다른 사이트 주소인가 (https://다른주소/…). 같은 사이트 경로(/…)나 이 사이트의 https 주소는 아니다. */
function rb_is_external(string $src): bool
{
    if (!preg_match('#^https://([^/:?\#]+)#i', $src, $m)) return false;
    $here = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')) ?? '');
    return strtolower($m[1]) !== $here;
}

/** 링크 주소: http(s), mailto, tel, 같은 사이트 경로, # 만 */
function rb_safe_href(string $v): ?string
{
    $v = preg_replace('/[\x00-\x20]+/', '', $v) ?? '';
    if ($v === '' || strlen($v) > 2000) return null;
    if (preg_match('#^(https?://|mailto:|tel:)#i', $v)) return $v;
    if (preg_match('/^[^\s@:\/?#]+@[a-z0-9-]+(\.[a-z0-9-]+)+$/i', $v)) return 'mailto:' . $v;
    if (preg_match('/^[\p{L}\p{N}-]+(\.[\p{L}\p{N}-]+)*\.\p{L}{2,}(:\d+)?([\/?#].*)?$/u', $v)) return 'https://' . $v; // www.example.com 처럼 앞을 빼고 적은 주소
    if ($v[0] === '#' || ($v[0] === '/' && !str_starts_with($v, '//'))) return $v;
    return null;
}

/** 그림 주소: 같은 사이트 경로나 https 만 (data:, javascript: 금지) */
function rb_safe_img_src(string $v): ?string
{
    if ($v === '' || strlen($v) > 2000 || preg_match('/[\x00-\x20"\'<>\\\\]/', $v)) return null;
    if (str_starts_with(strtolower($v), 'https://')) return !rb_is_external($v) || setting('external_images') !== false ? $v : null; // 설정에서 끄면 다른 사이트 사진은 뺀다
    if ($v[0] === '/' && !str_starts_with($v, '//')) return $v;
    return null;
}
