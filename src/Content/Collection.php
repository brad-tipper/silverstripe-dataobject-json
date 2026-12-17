<?php

namespace BradTipper\DataObjectJson\Content;

use BradTipper\DataObjectJson\ContentException;

/** One configured set of files: which class they become and what they hang off. */
final class Collection
{
    private const KEYS = ['class', 'holder', 'dir', 'holder_relation', 'match', 'taxonomies', 'on_missing'];

    /**
     * @param class-string $class
     * @param string|null $holder slug of the holder page (`work`, `help/articles`)
     * @param string $dir folder under <content_dir>
     * @param string|null $holderRelation has_one on the records that points at the holder (non-page classes)
     * @param string|null $match db field used to adopt an existing record on the first sync (non-page classes)
     * @param array<string, string> $taxonomies relation name => root taxonomy term its values live under
     * @param string $onMissing what happens to a record whose file is removed: `release` or `delete`
     */
    public function __construct(
        public readonly string $name,
        public readonly string $class,
        public readonly ?string $holder,
        public readonly string $dir,
        public readonly ?string $holderRelation = null,
        public readonly ?string $match = null,
        public readonly array $taxonomies = [],
        public readonly string $onMissing = 'release',
    ) {
    }

    /** @param array<string, mixed> $settings */
    public static function fromConfig(string $name, array $settings): self
    {
        $unknown = array_diff(array_keys($settings), self::KEYS);
        if ($unknown) {
            throw new ContentException("Collection '$name': unknown setting(s) " . implode(', ', $unknown) . '.');
        }
        if (empty($settings['class'])) {
            throw new ContentException("Collection '$name' needs a 'class'.");
        }
        $onMissing = (string) ($settings['on_missing'] ?? 'release');
        if (!in_array($onMissing, ['release', 'delete'], true)) {
            throw new ContentException("Collection '$name': on_missing must be 'release' or 'delete'.");
        }
        $dir = trim((string) ($settings['dir'] ?? $name), '/');
        if ($dir === '' || $dir === 'assets' || $dir === 'taxonomies' || str_contains($dir, '..')) {
            throw new ContentException("Collection '$name': '$dir' cannot be used as a folder.");
        }
        return new self(
            $name,
            (string) $settings['class'],
            isset($settings['holder']) ? trim((string) $settings['holder'], '/') : null,
            $dir,
            isset($settings['holder_relation']) ? (string) $settings['holder_relation'] : null,
            isset($settings['match']) ? (string) $settings['match'] : null,
            (array) ($settings['taxonomies'] ?? []),
            $onMissing,
        );
    }
}
