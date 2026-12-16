<?php

namespace BradTipper\DataObjectJson\Content;

/** One parsed record file. */
final class RecordFile
{
    /**
     * @param string $key file path inside the collection folder, without extension; identifies the record
     * @param string $relativePath path relative to the content directory
     * @param array<string, mixed> $data
     */
    public function __construct(
        public readonly string $key,
        public readonly string $relativePath,
        public readonly array $data,
        public readonly string $rawHash,
    ) {
    }

    /** Every `@asset` reference in the file, including those inside HTML. @return list<string> */
    public function assetRefs(): array
    {
        $refs = [];
        $data = $this->data;
        array_walk_recursive($data, static function ($value) use (&$refs): void {
            if (!is_string($value)) {
                return;
            }
            if (str_starts_with($value, '@')) {
                $refs[] = $value;
            } elseif (str_contains($value, '<')) {
                array_push($refs, ...HtmlRefs::find($value)['assets']);
            }
        });
        return $refs;
    }
}
