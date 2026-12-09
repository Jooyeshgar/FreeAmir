<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

class GuideLibrary
{
    private const SECTIONS = [
        'accounting', 'customers', 'employee-portal', 'hr', 'invoices',
        'management', 'menu', 'product', 'reports', 'warehouse',
    ];

    private const HEADER_BYTES = 4096;

    private const DOCUMENT_BYTES = 65536;

    private const PAGE_SIZE = 20;

    private readonly string $root;

    public function __construct(?string $root = null)
    {
        $this->root = $root ?? base_path('docs');
    }

    public function catalog(string $language, ?string $section = null, ?string $query = null, int $page = 1): array
    {
        $paths = [];

        foreach (is_dir($this->root) ? File::allFiles($this->root) : [] as $file) {
            $path = $file->getRelativePathname();
            $path = str_replace(DIRECTORY_SEPARATOR, '/', $path);
            $fileSection = $this->section($path);

            if ($fileSection !== null && ($section === null || $fileSection === $section)) {
                $paths[preg_replace('/(?:\.en)?\.md$/', '.md', $path)] = true;
            }
        }

        ksort($paths, SORT_STRING);
        $entries = [];

        foreach (array_keys($paths) as $path) {
            foreach ($this->localizedPaths($path, $language) as $candidate) {
                $metadata = $this->metadata($candidate);

                if ($metadata === null) {
                    continue;
                }

                $entry = $this->entry($candidate, $metadata);
                if ($query === null || mb_stripos(implode(' ', [$entry['path'], $entry['title'], $entry['summary']]), $query) !== false) {
                    $entries[] = $entry;
                }

                break;
            }
        }

        $offset = ($page - 1) * self::PAGE_SIZE;

        return [
            'sections' => self::SECTIONS,
            'guides' => array_slice($entries, $offset, self::PAGE_SIZE),
            'next_page' => count($entries) > $offset + self::PAGE_SIZE ? $page + 1 : null,
        ];
    }

    public function read(string $path, ?string $language = null): ?array
    {
        if ($this->section($path) === null) {
            return null;
        }

        foreach ($this->localizedPaths($path, $language ?? $this->language($path)) as $candidate) {
            $source = $this->load($candidate, self::DOCUMENT_BYTES + 1);
            $frontMatter = $this->frontMatter($source);

            if ($frontMatter === null) {
                continue;
            }

            return [
                ...$this->entry($candidate, $frontMatter['metadata']),
                'markdown' => ltrim(mb_strcut($source, $frontMatter['length'], self::DOCUMENT_BYTES - $frontMatter['length'], 'UTF-8'), "\r\n"),
                'truncated' => strlen($source) > self::DOCUMENT_BYTES,
            ];
        }

        return null;
    }

    public function metadata(string $path): ?array
    {
        return $this->frontMatter($this->load($path, self::HEADER_BYTES))['metadata'] ?? null;
    }

    private function entry(string $path, array $metadata): array
    {
        return [
            'path' => $path,
            ...$metadata,
            'section' => $this->section($path),
            'language' => $this->language($path),
            'url' => rtrim((string) config('app.user_guide_url'), '/').'/'.substr($path, 0, -3).'.html',
        ];
    }

    private function language(string $path): string
    {
        return str_ends_with($path, '.en.md') ? 'en' : 'fa';
    }

    private function localizedPaths(string $path, string $language): array
    {
        $base = preg_replace('/(?:\.en)?\.md$/', '', $path);

        return $language === 'en'
            ? [$base.'.en.md', $base.'.md']
            : [$base.'.md', $base.'.en.md'];
    }

    private function section(string $path): ?string
    {
        $section = explode('/', $path, 2)[0];

        return in_array($section, self::SECTIONS, true) && $this->isMarkdownPath($path) ? $section : null;
    }

    private function isMarkdownPath(string $path): bool
    {
        return preg_match('~\A(?:[a-zA-Z0-9][a-zA-Z0-9._-]*/)*[a-zA-Z0-9][a-zA-Z0-9._-]*\.md\z~', $path) === 1;
    }

    private function load(string $path, int $limit): ?string
    {
        if (! $this->isMarkdownPath($path) || is_link($this->root) || ($root = realpath($this->root)) === false) {
            return null;
        }

        $file = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);

        // Require an exact, real path below the docs root. This also rejects symlinked files and directories.
        if (realpath($file) !== $file || ! is_file($file) || ! is_readable($file) || is_link($file)) {
            return null;
        }

        $source = file_get_contents($file, false, null, 0, $limit);

        return $source === false ? null : $source;
    }

    private function frontMatter(?string $source): ?array
    {
        if ($source === null || ! preg_match('/\A---\r?\n(.*?)\r?\n---(?:\r?\n|\z)/s', substr($source, 0, self::HEADER_BYTES), $matches)) {
            return null;
        }

        try {
            $fields = Yaml::parse($matches[1]);
        } catch (ParseException) {
            return null;
        }

        $title = $fields['title'] ?? null;
        $summary = $fields['description'] ?? null;

        if (! $this->validField($title, 160) || ! $this->validField($summary, 320)) {
            return null;
        }

        return [
            'metadata' => ['title' => trim($title), 'summary' => trim($summary)],
            'length' => strlen($matches[0]),
        ];
    }

    private function validField(mixed $value, int $maxLength): bool
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= $maxLength;
    }
}
