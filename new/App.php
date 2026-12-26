<?php

declare(strict_types=1);

namespace Garden;

/** Turns a request into calls on the office and the answer into a page. */
final readonly class App
{
    public function __construct(private Office $office)
    {
    }

    public static function fromEnvironment(): self
    {
        return new self(new Office(Connection::fromEnvironment()));
    }

    /**
     * @param array<mixed> $get
     * @param array<mixed> $post
     */
    public function handle(string $page, string $method, array $get, array $post): Page
    {
        return match ($page) {
            'plots' => $this->plots(self::text($get, 'q')),
            'bill' => $this->bill(self::text($get, 'member'), self::text($get, 'year') ?: date('Y')),
            'rent' => $method === 'POST' ? $this->rent($post) : new Page('Rent a plot', ['Send this form with POST'], status: 405),
            default => new Page('Not found', status: 404),
        };
    }

    private function plots(string $text): Page
    {
        $rows = [];
        $free = 0;
        foreach ($this->office->search($text) as $plot) {
            $isFree = $plot['member'] === 0;
            $free += $isFree ? 1 : 0;
            $rows[] = [(string) $plot['nr'], number_format($plot['area'], 1) . ' m2', $isFree ? 'free' : "{$plot['name']} since {$plot['since']}", $plot['extras']];
        }

        return new Page('Plots', rows: $rows, below: [count($rows) . " plots, $free free"]);
    }

    private function bill(string $member, string $year): Page
    {
        if (!preg_match('/^\d{4}$/D', $year)) {
            return new Page('Bill', ['The year must have four digits'], status: 400);
        }
        $found = ctype_digit($member) ? $this->office->member((int) $member) : null;
        if ($found === null) {
            return new Page("Bill $year", ['No such member'], status: 404);
        }
        $plots = $this->office->plotsOf($found['id']);

        return $plots === []
            ? new Page("Bill $year", [$found['name']], [], ['No plots'])
            : new Page("Bill $year", [$found['name']], Bill::lines($plots, $found['joinedYear'], (int) $year));
    }

    /** @param array<mixed> $post */
    private function rent(array $post): Page
    {
        $title = 'Rent a plot';
        $since = \DateTimeImmutable::createFromFormat('!j.n.Y', self::text($post, 'since'));
        if ($since === false || $since->format('j.n.Y') !== preg_replace('/\b0(\d)\b/', '$1', self::text($post, 'since'))) {
            return new Page($title, ['The date must look like 24.03.2026'], status: 400);
        }
        $extras = $post['extras'] ?? [];
        $extras = is_array($extras) ? $extras : explode(',', is_string($extras) ? $extras : '');
        $extras = array_values(array_unique(array_filter(array_map(static fn (mixed $extra): string => is_string($extra) ? trim($extra) : '', $extras))));
        if (array_diff($extras, ['water', 'shed', 'power']) !== []) {
            return new Page($title, ['Unknown extra'], status: 400);
        }
        $nr = self::text($post, 'nr');
        $reason = $this->office->rent((int) $nr, (int) self::text($post, 'member'), $since, $extras);

        return $reason === null ? new Page($title, ["Plot $nr saved"]) : new Page($title, [$reason], status: $reason === 'No such plot' ? 200 : 409);
    }

    /** @param array<mixed> $input */
    private static function text(array $input, string $key): string
    {
        return is_string($input[$key] ?? null) ? $input[$key] : '';
    }
}
