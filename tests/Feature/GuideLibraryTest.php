<?php

namespace Tests\Feature;

use App\Services\GuideLibrary;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class GuideLibraryTest extends TestCase
{
    public function test_all_markdown_guides_have_localized_metadata_and_a_translation(): void
    {
        $library = app(GuideLibrary::class);
        $files = File::allFiles(base_path('docs'));
        $paths = [];
        foreach ($files as $file) {
            if ($file->getExtension() === 'md') {
                $paths[] = str_replace(DIRECTORY_SEPARATOR, '/', $file->getRelativePathname());
            }
        }

        $problems = [];
        foreach ($paths as $path) {
            if ($library->metadata($path) === null) {
                $problems[] = "docs/{$path} needs a nonempty front-matter title and description.";
            }

            $translation = str_ends_with($path, '.en.md')
                ? substr($path, 0, -6).'.md'
                : substr($path, 0, -3).'.en.md';

            if (! in_array($translation, $paths, true)) {
                $problems[] = "docs/{$path} is missing the translation docs/{$translation}.";
            }
        }

        $this->assertNotEmpty($paths);
        $this->assertSame([], $problems, implode("\n", $problems));
    }

    public function test_catalog_is_paginated_and_searchable_in_both_languages(): void
    {
        $library = app(GuideLibrary::class);
        $first = $library->catalog('en');
        $second = $library->catalog('en', page: $first['next_page']);

        $this->assertCount(20, $first['guides']);
        $this->assertSame(2, $first['next_page']);
        $this->assertSame([], array_intersect(array_column($first['guides'], 'path'), array_column($second['guides'], 'path')));
        $this->assertNotContains('developer', $first['sections']);
        $this->assertNotContains('deployment', $first['sections']);

        $path = 'invoices/beginning-inventory/beginning-inventory';
        foreach (['en' => 'beginning inventory', 'fa' => 'موجودی ابتدای دوره'] as $language => $query) {
            $catalog = $library->catalog($language, 'invoices', $query);
            $localizedPath = $path.($language === 'en' ? '.en.md' : '.md');
            $entry = collect($catalog['guides'])->firstWhere('path', $localizedPath);

            $this->assertSame($language, $entry['language']);
            $this->assertNotEmpty($entry['summary']);
            $this->assertSame($entry['url'], $library->read($localizedPath)['url']);
            $this->assertSame($entry['title'], $library->read($localizedPath)['title']);
        }
    }

    public function test_reader_uses_disk_and_falls_back_while_bounding_large_responses(): void
    {
        $root = sys_get_temp_dir().'/freeamir-guides-'.bin2hex(random_bytes(6));
        File::makeDirectory($root.'/accounting', recursive: true);
        $path = 'accounting/example.md';
        $library = new GuideLibrary($root);

        try {
            $markdown = "# نمونه\nمتن فارسی\n";
            $frontMatter = "---\ntitle: نمونه\ndescription: خلاصه راهنما\n---\n";
            File::put($root.'/'.$path, $frontMatter.$markdown);
            $entry = $library->catalog('en')['guides'][0];

            $this->assertSame($path, $entry['path']);
            $this->assertSame('fa', $entry['language']);
            $this->assertSame($markdown, $library->read('accounting/example.en.md')['markdown']);
            $this->assertFalse($library->read($path)['truncated']);

            File::put($root.'/'.$path, $frontMatter.str_repeat('آ', 65536));
            $guide = $library->read($path, 'en');
            $this->assertTrue($guide['truncated']);
            $this->assertLessThanOrEqual(65536, strlen($guide['markdown']));
            $this->assertTrue(mb_check_encoding($guide['markdown'], 'UTF-8'));

            $this->assertNull($library->read('accounting/../../outside.md'));
            $this->assertNull($library->read('accounting\\..\\outside.md'));

            if (DIRECTORY_SEPARATOR === '/') {
                $target = dirname($root).'/'.basename($root).'-outside.md';
                try {
                    File::put($target, $frontMatter.$markdown);
                    $this->assertTrue(symlink($target, $root.'/accounting/external.md'));
                    $this->assertNull($library->read('accounting/external.md'));
                    $this->assertSame([$path], array_column($library->catalog('fa')['guides'], 'path'));
                } finally {
                    File::delete($target);
                }
            }
        } finally {
            File::deleteDirectory($root);
        }
    }
}
