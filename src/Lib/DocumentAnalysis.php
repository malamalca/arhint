<?php
declare(strict_types=1);

namespace App\Lib;

/**
 * Plain-text document summary shared by the analysis job, MCP and the document view.
 */
final class DocumentAnalysis
{
    public const HEADINGS = [
        'summary' => 'Povzetek:',
        'drawings' => 'Zahteve za grafične prikaze:',
        'report' => 'Zahteve za tehnično poročilo:',
        'other' => 'Druge zahteve in roki:',
        'warnings' => 'Opozorila:',
    ];

    /**
     * @var array<string, list<string>>
     */
    private array $items = [];

    /**
     * Read stored summaries, including older unbulleted lines and Markdown headings.
     *
     * @param string $text Stored summary or a single part.
     * @return void
     */
    public function addText(string $text): void
    {
        $section = 'summary';
        $titles = array_flip(self::HEADINGS) + ['Ovire:' => 'warnings', 'Tveganja:' => 'warnings'];
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $text)) as $line) {
            $line = trim($line);
            if (preg_match('~^Del \d+/\d+$~', $line)) {
                $section = 'summary';
                continue;
            }

            $heading = trim($line, "#* \t");
            foreach ($titles as $title => $key) {
                if ($heading === rtrim($title, ':') || str_starts_with($heading, $title)) {
                    $section = $key;
                    $line = ltrim(substr($heading, strlen($title)), "* \t");
                    break;
                }
            }
            $this->add($section, [$line]);
        }
    }

    /**
     * @param string $section Section key.
     * @param array<mixed> $items Entries from a document part or a legacy JSON field.
     * @return void
     */
    public function add(string $section, array $items): void
    {
        foreach ($items as $item) {
            if (is_array($item)) {
                $item = json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            if (!is_string($item)) {
                continue;
            }
            $text = trim((string)preg_replace('/\s+/u', ' ', $item));
            $text = (string)preg_replace('/^(?:[-*•–]|\d+\))\s+/u', '', $text);
            if ($text !== '' && !in_array($text, $this->items[$section] ?? [], true)) {
                $this->items[$section][] = $text;
            }
        }
    }

    /**
     * @return array<string, list<string>> Nonempty sections in display order.
     */
    public function sections(): array
    {
        $result = [];
        foreach (self::HEADINGS as $key => $title) {
            if (!empty($this->items[$key])) {
                $result[$key] = $this->items[$key];
            }
        }

        return $result;
    }

    /**
     * @return string Plain text for storage and MCP.
     */
    public function toText(): string
    {
        $blocks = [];
        foreach ($this->sections() as $key => $lines) {
            $body = $key === 'summary' ? implode(' ', $lines) : '- ' . implode("\n- ", $lines);
            $blocks[] = self::HEADINGS[$key] . "\n" . $body;
        }

        return implode("\n\n", $blocks);
    }
}
