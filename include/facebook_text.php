<?php

function feature_permalink($publishAt)
{
    return 'https://mesonet.agron.iastate.edu/onsite/features/cat.php?day=' .
        $publishAt->format('Y-m-d');
}

function facebook_text_link($href, $baseUrl)
{
    $href = trim($href);
    if ($href === '' || preg_match('/^(?:javascript|data):/i', $href)) {
        return '';
    }
    if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $href)) {
        return $href;
    }
    $base = parse_url($baseUrl);
    $origin = $base['scheme'] . '://' . $base['host'];
    if (isset($base['port'])) {
        $origin .= ':' . $base['port'];
    }
    if (substr($href, 0, 2) === '//') {
        return $base['scheme'] . ':' . $href;
    }
    $relative = parse_url($href);
    if ($relative === false) {
        return $href;
    }
    $path = $relative['path'] ?? '';
    if ($path === '') {
        $path = $base['path'];
        $query = $relative['query'] ?? ($base['query'] ?? null);
    } else {
        $query = $relative['query'] ?? null;
        if ($path[0] !== '/') {
            $path = dirname($base['path']) . '/' . $path;
        }
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }
        $path = '/' . implode('/', $segments);
        if ($path !== '/' && preg_match('~(?:/|/\.{1,2}|^\.{1,2})$~', $relative['path'])) {
            $path .= '/';
        }
    }
    return $origin . $path .
        ($query !== null ? '?' . $query : '') .
        (isset($relative['fragment']) ? '#' . $relative['fragment'] : '');
}

function facebook_text_node($node, $baseUrl)
{
    if ($node instanceof DOMText) {
        return preg_replace('/[\r\n\t]+/', ' ', $node->nodeValue);
    }
    if (!($node instanceof DOMElement)) {
        return '';
    }
    $tag = strtolower($node->tagName);
    if (in_array($tag, ['script', 'style'], true)) {
        return '';
    }
    if ($tag === 'br') {
        return "\n";
    }
    $text = '';
    foreach ($node->childNodes as $child) {
        $text .= facebook_text_node($child, $baseUrl);
    }
    if ($tag === 'a') {
        $url = facebook_text_link($node->getAttribute('href'), $baseUrl);
        $label = trim($text);
        if ($url !== '' && $url !== $label) {
            $leading = preg_match('/^\s/u', $text) ? ' ' : '';
            $trailing = preg_match('/\s$/u', $text) ? ' ' : '';
            $text = $leading . ($label === '' ? $url : $label . ' (' . $url . ')') . $trailing;
        }
    }
    if (in_array($tag, ['p', 'div', 'ul', 'ol', 'li'], true)) {
        return "\n\n" . $text . "\n\n";
    }
    return $text;
}

function facebook_story_text($story, $baseUrl)
{
    $document = new DOMDocument();
    $html = '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' .
        $story . '</body></html>';
    if (!$document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
        throw new RuntimeException('Could not convert the story to Facebook text.');
    }
    $body = $document->getElementsByTagName('body')->item(0);
    if ($body === null) {
        throw new RuntimeException('Could not find the story text.');
    }
    $text = facebook_text_node($body, $baseUrl);
    $text = str_replace("\u{00a0}", ' ', $text);
    $text = preg_replace('/[ \t\f]+/u', ' ', $text);
    $text = preg_replace('/ *\n */u', "\n", $text);
    return trim(preg_replace('/\n{3,}/', "\n\n", $text));
}
