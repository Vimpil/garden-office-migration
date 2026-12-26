<?php

declare(strict_types=1);

namespace Garden\Tests;

final readonly class Answer
{
    public function __construct(public int $status, public string $html)
    {
    }

    /** What a person sees: headings, paragraphs and table rows, one per line. Markup and spacing do not count. */
    public function text(): string
    {
        $document = new \DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $this->html, LIBXML_NOERROR);
        $lines = [];
        foreach ((new \DOMXPath($document))->query('//h1 | //p | //tr') ?: [] as $node) {
            $cells = [];
            foreach ($node->childNodes as $child) {
                $cells[] = trim($child->textContent);
            }
            $lines[] = $node->nodeName === 'tr' ? '| ' . implode(' | ', $cells) : trim($node->textContent);
        }

        return implode("\n", $lines) . "\n";
    }
}
