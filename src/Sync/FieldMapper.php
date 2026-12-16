<?php

namespace BradTipper\DataObjectJson\Sync;

use BradTipper\DataObjectJson\Assets\AssetImporter;
use BradTipper\DataObjectJson\Content\HtmlRefs;
use BradTipper\DataObjectJson\ContentException;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Image;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBHTMLText;
use SilverStripe\ORM\FieldType\DBHTMLVarchar;
use SilverStripe\Versioned\Versioned;

/**
 * Copies a file's keys onto a DataObject using its schema (keys may be snake_case, camelCase or the exact name):
 *  - db fields take scalars
 *  - has_one to a File takes an `@asset`; has_one to anything else takes a reference (see ReferenceResolver)
 *  - many_many takes a list of references (or `@asset` for files); list order is stored if there is a Sort extra field
 *  - has_many takes a list of mappings (owned child records, matched by position; extra children are removed)
 * References are applied after every record has been written, so records may point at each other.
 */
class FieldMapper
{
    /** @var list<\Closure(): void> */
    private array $deferred = [];

    /** @param \Closure(string): int $pageId the ID of the page at a slug, for `page:slug` links */
    public function __construct(
        private readonly AssetImporter $assets,
        private readonly ReferenceResolver $references,
        private readonly \Closure $pageId,
    ) {
    }

    /** Reference writes collected since the last call. @return list<\Closure(): void> */
    public function takeDeferred(): array
    {
        $deferred = $this->deferred;
        $this->deferred = [];
        return $deferred;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $taxonomies relation name => taxonomy root
     * @return list<string> names of the fields and relations that were set
     */
    public function apply(DataObject $object, array $data, string $where, array $taxonomies = []): array
    {
        $schema = DataObject::getSchema();
        $class = get_class($object);
        $set = [];
        $children = [];
        $references = [];

        foreach ($data as $key => $value) {
            $path = "$where.$key";
            [$kind, $name, $target] = $this->resolve($schema, $class, (string) $key, $path);
            $set[] = $name;
            switch ($kind) {
                case 'field':
                    if (is_array($value)) {
                        throw new ContentException("$path: expected a single value for '$name', got a list or mapping.");
                    }
                    if (is_string($value) && str_contains($value, '<') && $this->isHtml($object, $name)) {
                        $value = $this->html($value);
                    }
                    $object->setField($name, $value);
                    break;
                case 'file':
                    $object->setField($name . 'ID', $value === null || $value === '' ? 0 : $this->file($value, $path)->ID);
                    break;
                case 'one':
                case 'many_many':
                    $references[] = [$kind, $name, $target, $value, $path];
                    break;
                case 'has_many':
                    $children[] = [$name, $target, $value, $path];
                    break;
            }
        }

        // Relations need the record to exist.
        $object->write();
        foreach ($children as [$name, $target, $value, $path]) {
            $this->applyChildren($object, $name, $target, $value, $path, $taxonomies);
        }
        foreach ($references as [$kind, $name, $target, $value, $path]) {
            $root = $taxonomies[$name] ?? null;
            $this->deferred[] = $kind === 'many_many'
                ? fn () => $this->applyMany($object, $name, $target, $value, $path, $root)
                : fn () => $this->applyOne($object, $name, $target, $value, $path, $root);
        }
        return $set;
    }

    private function isHtml(DataObject $object, string $name): bool
    {
        $field = $object->dbObject($name);
        return $field instanceof DBHTMLText || $field instanceof DBHTMLVarchar;
    }

    private function file(mixed $value, string $path): File
    {
        if (!is_string($value) || !str_starts_with($value, '@')) {
            throw new ContentException("$path: files must be committed assets, written as '@path/in/assets'.");
        }
        return $this->assets->import($value);
    }

    /** Turn portable `@asset` and `page:slug` references into the shortcodes the CMS editor would have written. */
    private function html(string $html): string
    {
        return HtmlRefs::toShortcodes(
            $html,
            function (string $ref): array {
                $file = $this->assets->import($ref);
                if (!$file instanceof Image) {
                    throw new ContentException("'$ref' is used in an <img> but is not an image.");
                }
                return [
                    'id' => $file->ID,
                    'url' => (string) $file->getURL(),
                    'width' => (int) $file->getWidth(),
                    'height' => (int) $file->getHeight(),
                ];
            },
            fn (string $ref): int => $this->assets->import($ref)->ID,
            $this->pageId,
        );
    }

    /** @return array{0: string, 1: string, 2: string|null} kind, name, target class */
    private function resolve($schema, string $class, string $key, string $path): array
    {
        $studly = str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $key)));
        foreach (array_unique([$key, ucfirst($key), $studly]) as $name) {
            $hasOne = $schema->hasOneComponent($class, $name);
            if ($hasOne !== null) {
                if (!is_string($hasOne)) {
                    throw new ContentException("$path: '$name' is a polymorphic relation and cannot be configured.");
                }
                return [is_a($hasOne, File::class, true) ? 'file' : 'one', $name, $hasOne];
            }
            $hasMany = $schema->hasManyComponent($class, $name);
            if ($hasMany !== null) {
                return ['has_many', $name, $hasMany];
            }
            $manyMany = $schema->manyManyComponent($class, $name);
            if ($manyMany !== null) {
                return ['many_many', $name, $manyMany['childClass']];
            }
            if ($schema->fieldSpec($class, $name) !== null && !str_ends_with($name, 'ID')) {
                return ['field', $name, null];
            }
        }
        throw new ContentException("$path: '$key' is not a field or relation on $class.");
    }

    private function applyOne(DataObject $object, string $name, string $target, mixed $value, string $path, ?string $root): void
    {
        if (is_array($value)) {
            throw new ContentException("$path: expected a single name for '$name'.");
        }
        $id = $value === null || $value === '' ? 0 : $this->references->resolve($target, (string) $value, $root, $path)->ID;
        $object->setField($name . 'ID', $id);
        $object->write();
    }

    private function applyMany(DataObject $object, string $name, string $target, mixed $values, string $path, ?string $root): void
    {
        if (!is_array($values) || !array_is_list($values)) {
            throw new ContentException("$path: '$name' must be a list.");
        }
        $ids = [];
        foreach ($values as $i => $value) {
            $ids[] = is_a($target, File::class, true)
                ? $this->file($value, "{$path}[$i]")->ID
                : $this->references->resolve($target, (string) $value, $root, "{$path}[$i]")->ID;
        }
        $list = $object->$name();
        $extra = DataObject::getSchema()->manyManyExtraFieldsForComponent(get_class($object), $name) ?: [];
        $sortField = array_key_first(array_intersect_key($extra, ['Sort' => 1, 'SortOrder' => 1]));
        $list->removeAll();
        foreach (array_values(array_unique($ids)) as $i => $id) {
            $list->add($id, $sortField ? [$sortField => $i + 1] : []);
        }
    }

    /**
     * @param class-string<DataObject> $childClass
     * @param array<string, string> $taxonomies
     */
    private function applyChildren(DataObject $parent, string $name, string $childClass, mixed $items, string $path, array $taxonomies): void
    {
        if (!is_array($items) || !array_is_list($items)) {
            throw new ContentException("$path: '$name' must be a list.");
        }
        $schema = DataObject::getSchema();
        $join = $schema->getRemoteJoinField(get_class($parent), $name, 'has_many', $polymorphic);
        $relation = $polymorphic ? $join : (str_ends_with($join, 'ID') ? substr($join, 0, -2) : $join);
        $existing = array_values($parent->$name()->sort('ID')->toArray());

        foreach ($items as $i => $item) {
            if (!is_array($item)) {
                throw new ContentException("{$path}[$i]: expected a mapping.");
            }
            $child = $existing[$i] ?? $childClass::create();
            $child->setField($relation . 'ID', $parent->ID);
            if ($polymorphic) {
                $child->setField($relation . 'Class', get_class($parent));
            }
            if ($schema->fieldSpec($childClass, 'Sort') !== null) {
                $child->setField('Sort', $i + 1);
            }
            $this->apply($child, $item, "{$path}[$i]", $taxonomies);
        }
        foreach (array_slice($existing, count($items)) as $child) {
            $child->hasExtension(Versioned::class) ? $child->doArchive() : $child->delete();
        }
    }
}
