<?php

declare(strict_types=1);

namespace ThreadCare\Security;

/** What one source says about one vulnerability, in the shape every source gives. */
final class Entry
{
    /**
     * @param list<array{vendor: string, name: string, versions: string}> $products versions as the source words them
     * @param string|null $slug  WordPress: the directory of the plugin or theme, where the source names it
     * @param bool        $theme WordPress: about a theme, which often shares its name with a plugin
     */
    public function __construct(
        public readonly string $id,
        public readonly ?string $cve,
        public readonly array $products,
        public readonly ?float $score,
        public readonly int $published,
        public readonly int $updated,
        public readonly string $title,
        public readonly string $url,
        public readonly ?string $slug = null,
        public readonly bool $theme = false,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    public static function fromArray(mixed $data): ?self
    {
        if (!is_array($data) || !is_string($data['id'] ?? null) || !is_array($data['products'] ?? null)) {
            return null;
        }
        $products = [];
        foreach ($data['products'] as $product) {
            if (is_array($product) && is_string($product['vendor'] ?? null) && is_string($product['name'] ?? null) && is_string($product['versions'] ?? null)) {
                $products[] = ['vendor' => $product['vendor'], 'name' => $product['name'], 'versions' => $product['versions']];
            }
        }
        $score = $data['score'] ?? null;

        return new self(
            $data['id'],
            is_string($data['cve'] ?? null) ? $data['cve'] : null,
            $products,
            is_int($score) || is_float($score) ? (float) $score : null,
            is_int($data['published'] ?? null) ? $data['published'] : 0,
            is_int($data['updated'] ?? null) ? $data['updated'] : 0,
            is_string($data['title'] ?? null) ? $data['title'] : '',
            is_string($data['url'] ?? null) ? $data['url'] : '',
            is_string($data['slug'] ?? null) ? $data['slug'] : null,
            ($data['theme'] ?? null) === true,
        );
    }
}
