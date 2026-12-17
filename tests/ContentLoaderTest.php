<?php

namespace BradTipper\DataObjectJson\Tests;

use BradTipper\DataObjectJson\Content\Collection;
use BradTipper\DataObjectJson\Content\ContentLoader;
use BradTipper\DataObjectJson\ContentException;
use PHPUnit\Framework\TestCase;

class ContentLoaderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/dataobject-json-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/nested', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->dir . '/nested/*'), glob($this->dir . '/*.*')) as $file) {
            unlink($file);
        }
        rmdir($this->dir . '/nested');
        rmdir($this->dir);
    }

    public function testKeysComeFromPathsAndFormatsMix(): void
    {
        file_put_contents($this->dir . '/b.json', '{"title": "B", "cover": "@work/b.jpg"}');
        file_put_contents($this->dir . '/nested/a.yml', "title: A\ncontent: '<img src=\"@work/a.png\">'\n");
        $files = (new ContentLoader())->load($this->dir, 'data/work');

        $this->assertSame(['b', 'nested/a'], array_column($files, 'key'));
        $this->assertSame('data/work/nested/a.yml', $files[1]->relativePath);
        $this->assertSame(['@work/b.jpg'], $files[0]->assetRefs());
        $this->assertSame(['@work/a.png'], $files[1]->assetRefs());
    }

    public function testDuplicateKeysAreErrors(): void
    {
        file_put_contents($this->dir . '/a.json', '{"title": "A"}');
        file_put_contents($this->dir . '/a.yml', 'title: A');
        $this->expectException(ContentException::class);
        (new ContentLoader())->load($this->dir, 'data/work');
    }

    public function testListAtTopLevelIsAnError(): void
    {
        file_put_contents($this->dir . '/a.yml', "- one\n- two\n");
        $this->expectException(ContentException::class);
        (new ContentLoader())->load($this->dir, 'data/work');
    }

    public function testMissingFolderIsEmpty(): void
    {
        $this->assertSame([], (new ContentLoader())->load($this->dir . '/nope', 'data/nope'));
    }

    public function testCollectionSettingsAreValidated(): void
    {
        $collection = Collection::fromConfig('work', ['class' => 'App\\Work', 'holder' => '/work/']);
        $this->assertSame('work', $collection->holder);
        $this->assertSame('work', $collection->dir);
        $this->assertSame('release', $collection->onMissing);

        $this->expectException(ContentException::class);
        Collection::fromConfig('work', ['class' => 'App\\Work', 'typo' => 1]);
    }

    public function testReservedFoldersAreRefused(): void
    {
        $this->expectException(ContentException::class);
        Collection::fromConfig('assets', ['class' => 'App\\Work']);
    }
}
