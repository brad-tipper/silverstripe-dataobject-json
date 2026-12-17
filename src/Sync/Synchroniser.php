<?php

namespace BradTipper\DataObjectJson\Sync;

use BradTipper\DataObjectJson\Assets\AssetImporter;
use BradTipper\DataObjectJson\Content\Collection;
use BradTipper\DataObjectJson\Content\ContentLoader;
use BradTipper\DataObjectJson\Content\RecordFile;
use BradTipper\DataObjectJson\ContentException;
use BradTipper\DataObjectJson\DataObjectJson;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\Versioned\Versioned;

/**
 * Brings the database in line with the record files. Idempotent: a record whose file (and assets) are unchanged is
 * skipped. Order: taxonomies, then every collection's records, then references between them and publishing.
 */
class Synchroniser
{
    private readonly AssetImporter $assets;

    private FieldMapper $mapper;

    /** @var list<array<string, mixed>> records written this run, waiting for references and publishing */
    private array $pending = [];

    public function __construct(private readonly ?PolyOutput $output = null)
    {
        $this->assets = new AssetImporter();
    }

    public function syncAll(bool $dryRun = false, bool $force = false, ?string $only = null): SyncReport
    {
        $report = new SyncReport();
        Versioned::withVersionedMode(function () use ($dryRun, $force, $only, $report): void {
            Versioned::set_stage(Versioned::DRAFT);
            try {
                $collections = DataObjectJson::collections();
                if ($only !== null && !isset($collections[$only])) {
                    throw new ContentException("There is no collection '$only'.");
                }
                (new TaxonomySynchroniser())->sync($dryRun, $report);
            } catch (\Throwable $e) {
                $this->fail($report, '(content)', $e);
                return;
            }
            $this->mapper = new FieldMapper($this->assets, new ReferenceResolver($collections), fn (string $slug): int => $this->pageId($slug));
            $this->pending = [];

            $loaded = [];
            foreach ($collections as $name => $collection) {
                if ($only !== null && $name !== $only) {
                    continue;
                }
                try {
                    $dir = DataObjectJson::contentDir() . '/' . $collection->dir;
                    if (!is_dir($dir)) {
                        // Never treat a missing folder as "every record was removed".
                        $this->say("<comment>$name: no folder {$collection->dir}, skipped</comment>");
                        continue;
                    }
                    $files = (new ContentLoader())->load($dir, $collection->dir);
                    $holder = $this->holder($collection, $dryRun);
                } catch (\Throwable $e) {
                    $this->fail($report, $name, $e);
                    continue;
                }
                $loaded[] = [$collection, $files];
                foreach ($files as $file) {
                    try {
                        $this->syncRecord($collection, $holder, $file, $dryRun, $force, $report);
                    } catch (\Throwable $e) {
                        $this->fail($report, "$name/{$file->key}", $e);
                    }
                }
            }

            $this->finish($report);
            foreach ($loaded as [$collection, $files]) {
                $this->removeMissing($collection, $files, $dryRun, $report);
            }
        });

        $this->say(($dryRun ? '[dry run] ' : '') . 'DataObject JSON: ' . $report->summary());
        return $report;
    }

    private function syncRecord(Collection $collection, ?DataObject $holder, RecordFile $file, bool $dryRun, bool $force, SyncReport $report): void
    {
        $label = "{$collection->name}/{$file->key}";
        $this->assets->forRecord($file->relativePath);
        $hash = $this->hashFor($file, $holder);
        $state = RecordState::forKey($collection->name, $file->key);
        $record = $state?->record();

        if ($record && !$force && $state->Hash === $hash) {
            $report->unchanged[] = $label;
            return;
        }
        $record ??= $this->adopt($collection, $holder, $file);
        $creating = !$record;
        if ($dryRun) {
            $this->say(($creating ? 'would create ' : 'would update ') . $label);
            if ($creating) {
                $report->created[] = $label;
            } else {
                $report->updated[] = $label;
            }
            return;
        }

        DB::get_conn()->transactionStart();
        try {
            $record ??= ($collection->class)::create();
            $wasPublished = !$creating && $record->hasExtension(Versioned::class) && $record->isPublished();
            if (get_class($record) !== $collection->class) {
                $record = $record->newClassInstance($collection->class);
            }
            $data = $file->data;
            if ($record instanceof SiteTree) {
                $record->ParentID = $holder?->ID ?? 0;
                if (!isset($data['url_segment']) && !isset($data['URLSegment'])) {
                    $record->URLSegment = basename($file->key);
                }
            } elseif ($holder) {
                $relation = $collection->holderRelation;
                $record->setField($relation . 'ID', $holder->ID);
                if (DataObject::getSchema()->hasOneComponent(get_class($record), $relation) === DataObject::class) {
                    $record->setField($relation . 'Class', get_class($holder));
                }
            }
            $set = $this->mapper->apply($record, $data, $file->relativePath, $collection->taxonomies);
            DB::get_conn()->transactionEnd();
        } catch (\Throwable $e) {
            DB::get_conn()->transactionRollback();
            $this->mapper->takeDeferred();
            throw $e;
        }

        $this->pending[] = [
            'collection' => $collection,
            'file' => $file,
            'record' => $record,
            'deferred' => $this->mapper->takeDeferred(),
            'set' => $set,
            'publish' => $creating || $wasPublished,
            'creating' => $creating,
            'hash' => $hash,
        ];
    }

    /** References, publishing and bookkeeping, once every record exists. A record that fails here is retried next time. */
    private function finish(SyncReport $report): void
    {
        // Register all records first, so they can refer to each other by key.
        foreach ($this->pending as $item) {
            $this->remember($item, '');
        }
        foreach ($this->pending as $item) {
            $record = $item['record'];
            $label = "{$item['collection']->name}/{$item['file']->key}";
            try {
                $this->assets->forRecord($item['file']->relativePath);
                foreach ($item['deferred'] as $apply) {
                    $apply();
                }
                if (DataObjectJson::config()->get('publish') && $item['publish'] && $record->hasExtension(Versioned::class)) {
                    $record->publishRecursive();
                }
                $this->remember($item, $item['hash']);
                if ($item['creating']) {
                    $report->created[] = $label;
                } else {
                    $report->updated[] = $label;
                }
                $this->say(($item['creating'] ? 'created ' : 'updated ') . $label);
            } catch (\Throwable $e) {
                $this->fail($report, $label, $e);
            }
        }
    }

    /** @param array<string, mixed> $item */
    private function remember(array $item, string $hash): void
    {
        $collection = $item['collection'];
        $file = $item['file'];
        $record = $item['record'];
        $state = RecordState::forKey($collection->name, $file->key) ?? RecordState::create();
        $state->update([
            'Collection' => $collection->name,
            'RecordKey' => $file->key,
            'RecordClass' => get_class($record),
            'RecordID' => $record->ID,
            'Source' => $file->relativePath,
            'Hash' => $hash,
            'LockedFields' => implode(',', $item['set']),
        ]);
        $state->write();
    }

    /** An existing record the file should take over on its first sync, so nothing is duplicated. */
    private function adopt(Collection $collection, ?DataObject $holder, RecordFile $file): ?DataObject
    {
        $class = $collection->class;
        if (class_exists(SiteTree::class) && is_a($class, SiteTree::class, true)) {
            $segment = (string) ($file->data['url_segment'] ?? $file->data['URLSegment'] ?? basename($file->key));
            return SiteTree::get()->filter(['URLSegment' => $segment, 'ParentID' => $holder?->ID ?? 0])->first();
        }
        $field = $collection->match;
        $value = $field ? ($file->data[$field] ?? $file->data[strtolower($field)] ?? null) : null;
        if ($value === null) {
            return null;
        }
        $list = DataObject::get($class)->filter($field, $value);
        if ($holder) {
            $list = $list->filter($collection->holderRelation . 'ID', $holder->ID);
        }
        return $list->first();
    }

    private function holder(Collection $collection, bool $dryRun): ?DataObject
    {
        if (!class_exists($collection->class)) {
            throw new ContentException("Collection '{$collection->name}': class {$collection->class} does not exist.");
        }
        if ($collection->holder === null) {
            return null;
        }
        $isPage = class_exists(SiteTree::class) && is_a($collection->class, SiteTree::class, true);
        if (!$isPage && !$collection->holderRelation) {
            throw new ContentException("Collection '{$collection->name}': set 'holder_relation', the has_one on {$collection->class} that points at the holder.");
        }
        $holder = $this->findPage($collection->holder);
        if (!$holder && !$dryRun) {
            throw new ContentException("Collection '{$collection->name}': there is no holder page at '{$collection->holder}'.");
        }
        return $holder;
    }

    /** @param list<RecordFile> $files */
    private function removeMissing(Collection $collection, array $files, bool $dryRun, SyncReport $report): void
    {
        $keys = array_flip(array_map(static fn (RecordFile $f) => $f->key, $files));
        foreach (RecordState::get()->filter('Collection', $collection->name) as $state) {
            if (isset($keys[$state->RecordKey])) {
                continue;
            }
            $label = "{$collection->name}/{$state->RecordKey}";
            $report->released[] = $label;
            $delete = $collection->onMissing === 'delete';
            $this->say(($dryRun ? 'would ' : '') . ($delete ? 'delete ' : 'release ') . $label . ' (its file was removed)');
            if ($dryRun) {
                continue;
            }
            if ($delete) {
                $record = $state->record();
                if ($record) {
                    $record->hasExtension(Versioned::class) ? $record->doArchive() : $record->delete();
                }
            }
            $state->delete();
        }
    }

    private function hashFor(RecordFile $file, ?DataObject $holder): string
    {
        $assets = array_map(fn (string $ref) => $ref . ':' . $this->assets->hashOf($ref), $file->assetRefs());
        return sha1(implode('|', [DataObjectJson::FORMAT_VERSION, $file->rawHash, implode(',', $assets), $holder?->ID ?? 0]));
    }

    private function findPage(string $slug): ?DataObject
    {
        if (!class_exists(SiteTree::class)) {
            throw new ContentException('Holder pages and page links need silverstripe/cms.');
        }
        $parentId = 0;
        $page = null;
        foreach (explode('/', $slug) as $segment) {
            $page = SiteTree::get()->filter(['URLSegment' => $segment, 'ParentID' => $parentId])->first();
            if (!$page) {
                return null;
            }
            $parentId = $page->ID;
        }
        return $page;
    }

    private function pageId(string $slug): int
    {
        $page = $this->findPage($slug);
        if (!$page) {
            throw new ContentException("Link to 'page:$slug': there is no such page.");
        }
        return $page->ID;
    }

    private function fail(SyncReport $report, string $label, \Throwable $e): void
    {
        $report->errors[$label] = $e->getMessage();
        $this->say("<error>$label: {$e->getMessage()}</error>");
    }

    private function say(string $line): void
    {
        $this->output?->writeln($line);
    }
}
