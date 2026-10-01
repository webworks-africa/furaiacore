<?php

declare(strict_types=1);

// Bounded test subprocess; no AWS calls, credentials or test-framework boot.
[$script, $path, $firstPath, $secondPath, $stopPath] = $argv;
$first = file_get_contents($firstPath);
$second = file_get_contents($secondPath);
if ($first === false || $second === false) {
    exit(2);
}
echo "READY\n";
flush();
$deadline = microtime(true) + 5;
$reads = 0;
do {
    $raw = file_get_contents($path);
    if ($raw !== $first && $raw !== $second) {
        fwrite(STDERR, "Partial or unexpected publication observed.\n");
        exit(3);
    }
    $reads++;
    usleep(1000);
} while (! is_file($stopPath) && microtime(true) < $deadline);
echo $reads."\n";
exit(is_file($stopPath) ? 0 : 4);
