<?php

declare(strict_types=1);

namespace Garden;

/** A finished answer. All text is escaped here and nowhere else. */
final readonly class Page
{
    /**
     * @param list<string> $paragraphs shown above the table
     * @param list<list<string>>|null $rows
     * @param list<string> $below shown below the table
     */
    public function __construct(
        public string $title,
        public array $paragraphs = [],
        public ?array $rows = null,
        public array $below = [],
        public int $status = 200,
    ) {
    }

    public function html(): string
    {
        $e = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $p = static fn (array $lines): string => implode('', array_map(static fn (string $line): string => "<p>{$e($line)}</p>\n", $lines));
        $table = '';
        foreach ($this->rows ?? [] as $row) {
            $table .= '<tr>' . implode('', array_map(static fn (string $cell): string => "<td>{$e($cell)}</td>", $row)) . "</tr>\n";
        }

        return "<!doctype html>\n<html lang=\"en\"><head><meta charset=\"utf-8\"><title>{$e($this->title)}</title></head><body><h1>{$e($this->title)}</h1>\n"
            . $p($this->paragraphs) . ($this->rows === null ? '' : "<table>\n$table</table>\n") . $p($this->below) . "</body></html>\n";
    }

    public function send(): void
    {
        http_response_code($this->status);
        header('Content-Type: text/html; charset=utf-8');
        echo $this->html();
    }
}
