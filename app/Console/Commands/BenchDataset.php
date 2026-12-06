<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RecordsRun;
use App\Models\DatasetDocument;
use App\Models\DatasetQuery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class BenchDataset extends Command
{
    use RecordsRun;

    protected $signature = 'bench:dataset
        {--fresh : Download again and replace the imported texts (and their embeddings)}
        {--run= : Attach to a queued run}';

    protected $description = 'Download AG News and import the corpus, insert pool and queries';

    public function handle(): int
    {
        return $this->recorded(function () {
            $config = config('benchmark.dataset');
            $documents = $config['corpus'] + $config['insert_pool'];
            $dir = storage_path('app/dataset');
            @mkdir($dir, 0775, true);

            foreach (['train' => $config['train_url'], 'test' => $config['test_url']] as $split => $url) {
                $file = "{$dir}/{$split}.jsonl";
                if (! is_file($file) || $this->option('fresh')) {
                    $this->say("Downloading {$split} split from {$url}...");
                    Http::timeout(600)->sink($file)->get($url)->throw();
                }
                $this->say(sprintf('  %s: %s lines', $split, number_format(count(file($file)))));
            }

            if ($this->option('fresh')) {
                DatasetDocument::query()->delete();
                DatasetQuery::query()->delete();
            }

            $this->say("Importing {$documents} documents ({$config['corpus']} corpus + {$config['insert_pool']} insert pool)...");
            $imported = $this->import("{$dir}/train.jsonl", $documents, function (int $id, array $row) {
                return ['id' => $id, 'label' => (int) $row['label'], 'title' => self::clean($row['title']), 'body' => self::text($row)];
            }, 'dataset_documents');
            $this->say("  {$imported} new documents");

            $this->say("Importing {$config['queries']} queries from the test split...");
            $imported = $this->import("{$dir}/test.jsonl", $config['queries'], function (int $id, array $row) {
                return ['id' => $id, 'label' => (int) $row['label'], 'text' => self::text($row)];
            }, 'dataset_queries');
            $this->say("  {$imported} new queries");

            $this->say(sprintf('Dataset ready: %s documents, %s queries. Next: php artisan bench:embed',
                number_format(DatasetDocument::query()->count()), number_format(DatasetQuery::query()->count())));

            return self::SUCCESS;
        });
    }

    private function import(string $file, int $limit, callable $map, string $table): int
    {
        $handle = fopen($file, 'r');
        $id = 0;
        $rows = [];
        $imported = 0;
        $flush = function () use (&$rows, &$imported, $table) {
            if ($rows) {
                $imported += DB::connection('sqlite')->table($table)->insertOrIgnore($rows);
                $rows = [];
            }
        };
        while ($id < $limit && ($line = fgets($handle)) !== false) {
            $row = json_decode($line, true);
            if (! $row) {
                continue;
            }
            $rows[] = $map(++$id, $row);
            if (count($rows) === 1000) {
                $flush();
            }
        }
        $flush();
        fclose($handle);

        return $imported;
    }

    /** "Title. Description" - what gets embedded and stored. */
    private static function text(array $row): string
    {
        $title = self::clean($row['title']);
        $description = self::clean($row['description']);

        return rtrim($title, '.!?').'. '.$description;
    }

    /** AG News has escaped newlines, HTML entities and "#39;"-style leftovers. */
    private static function clean(string $text): string
    {
        $text = str_replace(['\\n', '\\'], ' ', $text);
        $text = preg_replace('/\s?#(\d+);/', '&#$1;', $text);
        $text = preg_replace('/\b(quot|amp|lt|gt);/', '&$1;', $text);
        $text = html_entity_decode(strip_tags(html_entity_decode($text, ENT_QUOTES | ENT_HTML5)), ENT_QUOTES | ENT_HTML5);

        return trim(preg_replace('/\s+/', ' ', $text));
    }
}
