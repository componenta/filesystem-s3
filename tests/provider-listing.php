<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Aws\S3\S3Client;
use Componenta\Filesystem\DirectoryInterface;
use Componenta\Filesystem\DirectoryTraversalMode;
use Componenta\Filesystem\DirectoryTraversalOrder;
use Componenta\Filesystem\S3\{S3Config, S3Filesystem, S3ListingEncoding};

$bucket = getenv('S3_TEST_BUCKET');
if (!$bucket) throw new RuntimeException('Set S3_TEST_BUCKET to a disposable general-purpose bucket.');
$encoding = match (getenv('S3_TEST_LISTING_ENCODING') ?: 'percent') {
    'percent' => S3ListingEncoding::PercentEncoded,
    'form' => S3ListingEncoding::FormEncoded,
    default => throw new InvalidArgumentException('Invalid S3_TEST_LISTING_ENCODING.'),
};
$options = [
    'region' => getenv('AWS_REGION') ?: 'us-east-1', 'version' => 'latest',
    'http' => ['decode_content' => false, 'connect_timeout' => 5, 'timeout' => 15],
    'retries' => 0, 'response_checksum_validation' => 'when_required',
];
if ($endpoint = getenv('S3_TEST_ENDPOINT')) $options += ['endpoint' => $endpoint, 'use_path_style_endpoint' => true];
$client = new S3Client($options);

// Construct the oracle independently from the physical object names. A
// directory is either a marker or a strict ancestor of a physical object.
// Include kind in the oracle so aliases, omissions and duplicates all fail.
function expectedTree(array $keys): array {
    $entries = [];
    foreach ($keys as $raw) {
        $raw = (string) $raw;
        if ($raw === '') continue;
        $directory = str_ends_with($raw, '/');
        $path = $directory ? substr($raw, 0, -1) : $raw;
        $entries[($directory ? 'D:' : 'F:') . $path] = true;
        while (($slash = strrpos($path, '/')) !== false) {
            $path = substr($path, 0, $slash);
            $entries['D:' . $path] = true;
        }
    }
    $result = array_keys($entries);
    sort($result, SORT_STRING);
    return $result;
}
function observedTree(iterable $entries): array {
    $result = [];
    foreach ($entries as $entry) $result[] = ($entry instanceof DirectoryInterface ? 'D:' : 'F:') . $entry->path->value;
    sort($result, SORT_STRING);
    return $result;
}
function sameTree(array $actual, array $expected, string $label): void {
    if ($actual !== $expected) {
        throw new RuntimeException($label . ': ' . json_encode([
            'actual' => $actual, 'expected' => $expected,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}

// Directed cases include an occupied exclusive cursor, a directory at that
// cursor, a chain of consecutive grouped prefixes, and absent root markers.
$cases = [
    ['','a/','a/child','a0','a00/child','a1/','b/child','b0','b1/child','z'],
    ['a/child','a0/child','a00/child','a000','b/','b0/','b00/file','z'],
    ['','g +%/','g +%/empty/','g +%/x#?.txt','g +%0','g +%1/child','m/child','m0/child','中/child','å.txt'],
    ['0','00/','00/0','00/00/child','000','01/child','a b','a+b','a%20b','a/','a/empty/','a0/child'],
];
// Deterministic generated trees: object names differ by punctuation and
// lexical adjacency; empty directories, implicit parents and empty files
// are deliberately mixed. Never create a file/dir collision in this oracle.
mt_srand(917631);
$names = ['a','a.','a0','a00','b','b0','c','c0','g +%','g +%0','z','Å','中'];
for ($trial = 0; $trial < 4; ++$trial) {
    $keys = $trial % 2 === 0 ? [''] : [];
    foreach ($names as $name) {
        switch (mt_rand(0,4)) {
            case 1: $keys[] = $name; break;
            case 2: $keys[] = $name . '/'; break;
            case 3: $keys[] = $name . '/child'; break;
            case 4:
                $keys[] = $name . '/';
                $keys[] = $name . '/empty/';
                $keys[] = $name . '/sub/x%2F';
                break;
        }
    }
    $cases[] = $keys;
}

$checks = 0;
foreach ($cases as $index => $keys) {
    $prefix = 'componenta-listing-' . bin2hex(random_bytes(16));
    $base = $prefix . '/';
    $failure = null;
    try {
        foreach ($keys as $key) {
            $key = (string) $key;
            $client->putObject(['Bucket'=>$bucket,'Key'=>$base.$key,
                'Body'=> $key === '' || str_ends_with($key,'/') ? '' : ($key === '0' ? '' : 'data')]);
        }
        // Verify the live fixture with a single flat LIST, independently
        // of the adapter's delimiter/cursor algorithm. Each model is small.
        $flat = $client->listObjectsV2(['Bucket'=>$bucket,'Prefix'=>$base,'MaxKeys'=>1000,'EncodingType'=>'url']);
        if ($flat['IsTruncated'] !== false) throw new RuntimeException('Unexpected fixture truncation.');
        $physical = [];
        foreach ($flat['Contents'] ?? [] as $item) {
            $raw = $encoding === S3ListingEncoding::FormEncoded ? urldecode($item['Key']) : rawurldecode($item['Key']);
            if (!str_starts_with($raw, $base)) throw new RuntimeException('Unexpected fixture key.');
            $physical[] = substr($raw,strlen($base));
        }
        sort($physical,SORT_STRING);
        $expectedPhysical = array_map('strval',$keys);
        sort($expectedPhysical,SORT_STRING);
        sameTree($physical,$expectedPhysical,'Live fixture '.$index);
        $expected = expectedTree($keys);
        $direct = array_values(array_filter($expected,static fn(string $entry): bool => !str_contains(substr($entry,2),'/')));
        foreach ([1,2,3,7,1000] as $pageSize) {
            $fs = new S3Filesystem($client, new S3Config($bucket,$prefix,pageSize:$pageSize,listingEncoding:$encoding));
            $it = $fs->root->getIterator();
            $label = 'Live model '.$index.' page '.$pageSize;
            sameTree(observedTree($it),$direct,$label.' direct');
            $recursive = $it->withMode(DirectoryTraversalMode::Recursive);
            sameTree(observedTree($recursive),$expected,$label.' DFS');
            sameTree(observedTree($recursive->withOrder(DirectoryTraversalOrder::BreadthFirst)),$expected,$label.' BFS');
            $checks += 3;
        }
    } catch (Throwable $e) {
        $failure = $e;
        throw $e;
    } finally {
        $cleanup = null;
        foreach ($keys as $key) {
            try { $client->deleteObject(['Bucket'=>$bucket,'Key'=>$base.(string)$key]); }
            catch (Throwable $e) { $cleanup ??= $e; }
        }
        if ($cleanup !== null) {
            if ($failure === null) throw new RuntimeException('Live fixture cleanup failed.',previous:$cleanup);
            fwrite(STDERR,"Live fixture cleanup also failed; inspect the disposable test bucket.\n");
        }
    }
}
echo "Live independent listing models passed (".count($cases)." trees, ".$checks." comparisons, 5 page sizes)\n";
