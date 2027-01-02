<?php

declare(strict_types=1);

namespace Semitexa\Docs\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Six pages named their related documents under `relatedDocuments`. Nothing reads that key, and nothing said so. */
final class FrontMatterKeysAreReadTest extends TestCase
{
    /** What FileDocumentRepository takes; `section` and `slug` repeat the path for whoever reads the file. */
    private const array READ = [
        'id', 'section', 'slug', 'title', 'summary', 'order', 'locale', 'status', 'aliases', 'keywords', 'demo_preview',
        'related_documents', 'related_examples', 'recommended_runtime_panels', 'source_examples', 'callouts', 'verified_against',
    ];

    #[Test]
    public function every_key_of_every_page_is_one_that_is_read(): void
    {
        $pages = new \RegexIterator(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/docs', \FilesystemIterator::SKIP_DOTS)), '/\.md$/');
        $unread = [];
        $seen = 0;
        foreach ($pages as $page) {
            if (preg_match('/\A---\n(.*?)\n---\n/s', (string) file_get_contents((string) $page), $frontMatter) !== 1) {
                continue;
            }
            preg_match_all('/^([\w-]+):/m', $frontMatter[1], $keys);
            $seen += count($keys[1]);
            foreach (array_diff($keys[1], self::READ) as $key) {
                $unread[] = basename((string) $page) . ': ' . $key;
            }
        }

        self::assertGreaterThan(1000, $seen, 'the pages were found');
        self::assertSame([], $unread);
    }
}
