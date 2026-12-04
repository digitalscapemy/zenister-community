<?php

namespace App\Http\Middleware;

use Closure;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A public page as Markdown for an agent that asks for it with
 * `Accept: text/markdown`: the page's main content (server rendered, see
 * AppServiceProvider::configureSsr) with headings, lists, links and tables
 * kept, and nothing of the page's chrome. Browsers get the HTML as before.
 * Only pages of SiteController and BlogController are converted.
 */
class ServeMarkdownToAgents
{
    /** Elements whose text is never part of the copy. */
    private const SKIP = ['script', 'style', 'svg', 'noscript', 'template', 'button', 'form', 'nav', 'iframe'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $this->isSitePage($request)) {
            return $response;
        }

        $response->headers->set('Vary', trim($response->headers->get('Vary', '').', Accept', ', '));

        if (! $this->wantsMarkdown($request) || $response->getStatusCode() !== 200) {
            return $response;
        }

        $html = (string) $response->getContent();

        if (! str_contains($html, '<html')) {
            return $response;
        }

        $markdown = $this->convert($html, $request->getSchemeAndHttpHost());

        $response->setContent($markdown);
        $response->headers->set('Content-Type', 'text/markdown; charset=UTF-8');
        $response->headers->remove('Link');

        return $response;
    }

    private function isSitePage(Request $request): bool
    {
        $controller = (string) $request->route()?->getControllerClass();

        return $request->isMethod('GET')
            && ! $request->header('X-Inertia')
            && (str_starts_with($controller, 'Zenister\\Cloud\\Http\\Controllers\\SiteController')
                || $controller === 'Zenister\\Cloud\\Http\\Controllers\\BlogController');
    }

    private function wantsMarkdown(Request $request): bool
    {
        return str_contains(strtolower((string) $request->header('Accept')), 'text/markdown');
    }

    public function convert(string $html, string $origin): string
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();

        $xpath = new DOMXPath($dom);
        $title = trim((string) $xpath->evaluate('string(//title)'));
        $description = trim((string) $xpath->evaluate('string(//meta[@name="description"]/@content)'));
        $main = ($xpath->query('//main') ?: null)?->item(0);

        $body = $main instanceof DOMElement ? $this->blocks($main, $origin) : '';
        $body = trim((string) preg_replace("/\n{3,}/", "\n\n", $body));

        // Without server rendering the page body is empty: title and summary still say what it is.
        if (! str_contains($body, '# ')) {
            $body = '# '.$title."\n\n".$description.($body !== '' ? "\n\n".$body : '');
        }

        return $body."\n";
    }

    private function blocks(DOMNode $node, string $origin): string
    {
        $out = '';

        foreach ($node->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                $text = $this->clean($child->textContent ?? '');
                $out .= $text !== '' ? $text.' ' : '';

                continue;
            }

            $tag = strtolower($child->tagName);

            if (in_array($tag, self::SKIP, true) || $child->getAttribute('aria-hidden') === 'true') {
                continue;
            }

            $out .= match (true) {
                (bool) preg_match('/^h([1-6])$/', $tag, $m) => "\n\n".str_repeat('#', (int) $m[1]).' '.$this->inline($child, $origin)."\n\n",
                $tag === 'p' => "\n\n".$this->inline($child, $origin)."\n\n",
                $tag === 'ul' || $tag === 'ol' => "\n\n".$this->listItems($child, $origin, $tag === 'ol')."\n\n",
                $tag === 'table' => "\n\n".$this->table($child, $origin)."\n\n",
                $tag === 'a' => $this->inline($child, $origin, wrap: true).' ',
                default => $this->blocks($child, $origin),
            };
        }

        return $out;
    }

    private function listItems(DOMElement $list, string $origin, bool $ordered): string
    {
        $lines = [];
        $n = 1;

        foreach ($list->childNodes as $item) {
            if ($item instanceof DOMElement && strtolower($item->tagName) === 'li') {
                $text = $this->clean($this->blocks($item, $origin));

                if ($text !== '') {
                    $lines[] = ($ordered ? ($n++).'. ' : '- ').$text;
                }
            }
        }

        return implode("\n", $lines);
    }

    private function table(DOMElement $table, string $origin): string
    {
        $rows = [];

        foreach ((new DOMXPath($table->ownerDocument))->query('.//tr', $table) ?: [] as $tr) {
            if (! $tr instanceof DOMElement) {
                continue;
            }

            $cells = [];

            foreach ($tr->childNodes as $cell) {
                if ($cell instanceof DOMElement && in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                    $cells[] = str_replace('|', '\\|', $this->clean($this->blocks($cell, $origin)));
                }
            }

            if ($cells !== []) {
                $rows[] = '| '.implode(' | ', $cells).' |';

                if (count($rows) === 1) {
                    $rows[] = '|'.str_repeat(' --- |', count($cells));
                }
            }
        }

        return implode("\n", $rows);
    }

    /** Text of an element with its links as Markdown links. */
    private function inline(DOMElement $element, string $origin, bool $wrap = false): string
    {
        if (strtolower($element->tagName) === 'a') {
            $text = $this->clean($element->textContent);
            $href = $element->getAttribute('href');

            if ($text === '' || $href === '' || str_starts_with($href, '#')) {
                return $text;
            }

            return '['.$text.']('.(str_starts_with($href, '/') ? $origin.$href : $href).')';
        }

        $out = '';

        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);

                // A button inside a heading is an accordion's question: keep its text.
                if ($tag !== 'button' && in_array($tag, self::SKIP, true)) {
                    continue;
                }

                $out .= match ($tag) {
                    'a' => $this->inline($child, $origin),
                    'strong', 'b' => '**'.$this->clean($child->textContent).'**',
                    'em', 'i' => '*'.$this->clean($child->textContent).'*',
                    'code' => '`'.$this->clean($child->textContent).'`',
                    'br' => ' ',
                    default => $this->inline($child, $origin),
                };
            } else {
                $out .= $child->textContent;
            }
        }

        return $this->clean($out);
    }

    private function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
