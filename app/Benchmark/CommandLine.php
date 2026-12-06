<?php

namespace App\Benchmark;

use App\Console\Commands\BenchDataset;
use App\Console\Commands\BenchEmbed;
use App\Console\Commands\BenchLoad;
use App\Console\Commands\BenchRun;
use App\Console\Commands\BenchTruth;
use App\Console\Commands\BenchWorker;
use Illuminate\Console\Command;

/** Turns stored run arguments back into an artisan argv / command line. */
class CommandLine
{
    /** Commands the web UI may start. */
    public const ALLOWED = ['bench:dataset', 'bench:embed', 'bench:load', 'bench:truth', 'bench:run'];

    /** @var array<string, class-string<Command>> */
    private const CLASSES = [
        'bench:dataset' => BenchDataset::class,
        'bench:embed' => BenchEmbed::class,
        'bench:load' => BenchLoad::class,
        'bench:truth' => BenchTruth::class,
        'bench:run' => BenchRun::class,
        'bench:worker' => BenchWorker::class,
    ];

    /**
     * @param  array<string, mixed>  $arguments  name => value, arguments and options alike
     * @return list<string>
     */
    public static function argv(string $command, array $arguments): array
    {
        $class = self::CLASSES[$command] ?? null;
        if (! $class) {
            return [$command]; // not a bench command: nothing to map
        }
        $definition = app($class)->getDefinition();
        $positional = [];
        $options = [];

        foreach ($arguments as $name => $value) {
            if ($value === null || $value === false || $value === '' || $value === []) {
                continue;
            }
            if ($definition->hasArgument($name)) {
                array_push($positional, ...array_map('strval', (array) $value));

                continue;
            }
            if (! $definition->hasOption($name)) {
                continue;
            }
            foreach ((array) $value as $one) {
                $options[] = $one === true ? "--{$name}" : "--{$name}={$one}";
            }
        }

        return [$command, ...$positional, ...$options];
    }

    public static function display(string $command, array $arguments): string
    {
        return 'php artisan '.implode(' ', array_map(
            fn ($part) => preg_match('/^[\w:,.\/=-]+$/', $part) ? $part : escapeshellarg($part),
            self::argv($command, $arguments)
        ));
    }
}
