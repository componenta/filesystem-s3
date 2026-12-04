<?php
declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';
use Aws\S3\S3Client;
use Componenta\Filesystem\S3\{S3Config,S3Filesystem,S3ListingEncoding};
use Componenta\Filesystem\{DirectoryTraversalMode, DirectoryTraversalOrder, FileReadMode};
use Componenta\Filesystem\Exception\{DirectoryNotEmptyException, SizeLimitExceededException};
use GuzzleHttp\Psr7\Utils;
$bucket = getenv('S3_TEST_BUCKET');
if (!$bucket) throw new RuntimeException('Set S3_TEST_BUCKET to a disposable general-purpose bucket.');
$endpoint = getenv('S3_TEST_ENDPOINT');
$options = ['region'=>getenv('AWS_REGION') ?: 'us-east-1', 'version'=>'latest', 'http'=>['decode_content'=>false],'retries'=>0,'response_checksum_validation'=>'when_required'];
if ($endpoint) $options += ['endpoint'=>$endpoint, 'use_path_style_endpoint'=>true];
$client = new S3Client($options);
$prefix = 'componenta-tests-' . bin2hex(random_bytes(16));
$listingEncoding = match (getenv('S3_TEST_LISTING_ENCODING') ?: 'percent') {
    'percent' => S3ListingEncoding::PercentEncoded,
    'form' => S3ListingEncoding::FormEncoded,
    default => throw new InvalidArgumentException('Invalid S3_TEST_LISTING_ENCODING.'),
};
$fs = new S3Filesystem($client, new S3Config($bucket, $prefix, pageSize: 1, listingEncoding:$listingEncoding));
$dir = $fs->directory('dir');
$file = $dir->file('x%2F-å.bin');
$large = $dir->file('large');
function check(bool $ok): void { if (!$ok) throw new RuntimeException('S3 integration assertion failed.'); }
$testFailure = null;
$treeDirectories = ['mix+% space','mix+% space/empty','mix+% space/sub?'];
$treeFiles = [
    'mix+% space/sub?/x#%.txt'=>"a\x00b\n",
    'mix+% space/one +.txt'=>'one',
    'mix+% space.txt'=>'adjacent file',
    'mix+% space0'=>'exact upper-bound file',
    'a+b.txt'=>'literal plus',
    'a b.txt'=>'literal space',
    'a%20b.txt'=>'literal percent',
    'Å.txt'=>'unicode',
    'virtual/data.bin'=>'implicit parent',
    '00'=>'double zero',
    '0'=>'zero',
];
// Prefix marker, exact directory markers, and exact file keys only.
$treeCleanup = array_merge(array_map('strval',array_keys($treeFiles)),array_map(static fn(string $dir): string=>$dir.'/',$treeDirectories),['']);
try {
    $dir->create();
    check($dir->exists());
    $file->write("abc\x00def\n");
    check($file->read() === "abc\x00def\n");
    check($file->readRange(3, 2) === "\x00d");
    check($file->readRange(8,10) === '');
    check($file->readRange(0,0) === '');
    check($file->metadata()->size === 8);
    check(iterator_to_array($file->getIterator()->withMode(FileReadMode::Chunks)->withChunkSize(3), false) === ['abc', "\x00de", "f\n"]);
    // A caller-owned stream is consumed from its current position and remains open.
    $borrowed = Utils::streamFor("skipabc\x00def\n");
    try {
        check($borrowed->read(4) === 'skip');
        $file->writeStream($borrowed, 8);
        check($borrowed->isReadable());
        check($borrowed->eof());
    } finally { $borrowed->close(); }
    check($file->read() === "abc\x00def\n");
    try {
        $file->read(7);
        throw new RuntimeException('Read byte limit was not enforced.');
    } catch (SizeLimitExceededException) {}
    $empty = $dir->file('empty');
    $empty->write('');
    check($empty->exists());
    check($empty->metadata()->size === 0);
    check($empty->read() === '');
    check($empty->readRange(0, 1) === '');
    $empty->delete();
    check(!$empty->exists());

    $content = str_repeat('0123456789', 900000);
    $large->write($content);
    check(hash('sha256', $large->read()) === hash('sha256', $content));
    $borrowed = Utils::streamFor('skip'.$content);
    try {
        check($borrowed->read(4) === 'skip');
        $large->writeStream($borrowed, strlen($content));
        check($borrowed->isReadable());
        check($borrowed->eof());
    } finally { $borrowed->close(); }
    check(hash('sha256', $large->read()) === hash('sha256', $content));

    // Overflow discovered after two full parts must abort, not replace the old object.
    $partBytes = $fs->config->partBytes;
    $oversize = Utils::streamFor(str_repeat('x', 2 * $partBytes + 1));
    try {
        try {
            $large->writeStream($oversize, 2 * $partBytes);
            throw new RuntimeException('Multipart byte limit was not enforced.');
        } catch (SizeLimitExceededException) {}
        check($oversize->isReadable());
    } finally { $oversize->close(); }
    check(hash('sha256', $large->read()) === hash('sha256', $content));
    $uploads = $client->listMultipartUploads(['Bucket'=>$bucket,'Prefix'=>$prefix.'/']);
    check(($uploads['Uploads'] ?? []) === []);
    check(!$uploads['IsTruncated']);

    // The signed URL is used only against this disposable test object.
    $http = new \GuzzleHttp\Client(['allow_redirects'=>false,'connect_timeout'=>5,'timeout'=>20]);
    $signed = $http->get($file->presignedReadUrl(new DateTimeImmutable('+5 minutes')));
    try {
        check($signed->getStatusCode() === 200);
        check($signed->getBody()->getContents() === "abc\x00def\n");
    } finally { $signed->getBody()->close(); }
    // Verify names, not merely counts. On failure expose the provider's raw
    // parsed pagination, limited to this disposable test prefix.
    $actualNames = array_map(static fn($entry) => $entry->name, iterator_to_array($dir->getIterator(), false));
    sort($actualNames, SORT_STRING);
    if ($actualNames !== ['large', 'x%2F-å.bin']) {
        $listingArgs = ['Bucket'=>$bucket,'Prefix'=>$prefix.'/dir/','Delimiter'=>'/','EncodingType'=>'url','MaxKeys'=>1];
        $pages = [];
        for ($i=0; $i<8; ++$i) {
            $page = $client->listObjectsV2($listingArgs);
            $pages[] = [
                'keys'=>array_column($page['Contents'] ?? [], 'Key'),
                'prefixes'=>array_column($page['CommonPrefixes'] ?? [], 'Prefix'),
                'count'=>$page['KeyCount'],
                'truncated'=>$page['IsTruncated'],
                'tokenPresent'=>is_string($page['NextContinuationToken']) && $page['NextContinuationToken'] !== '',
            ];
            if (!$page['IsTruncated'] || !is_string($page['NextContinuationToken']) || $page['NextContinuationToken'] === '') break;
            $listingArgs['ContinuationToken'] = $page['NextContinuationToken'];
        }
        throw new RuntimeException('Unexpected directory children: '.json_encode(['actual'=>$actualNames,'pages'=>$pages], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
    check(array_map(static fn($entry) => $entry->name, iterator_to_array($fs->root->getIterator(), false)) === ['dir']);
    check(iterator_to_array($fs->root->getIterator()->withLimit(0),false) === []);
    foreach ([2,1000] as $pageSize) {
        $otherView = new S3Filesystem($client, new S3Config($bucket, $prefix, pageSize:$pageSize, listingEncoding:$listingEncoding));
        $names = array_map(static fn($entry) => $entry->name, iterator_to_array($otherView->directory('dir')->getIterator(),false));
        sort($names,SORT_STRING);
        check($names === $actualNames);
    }
    // A falsely terminal marker-only page must not permit destructive cleanup.
    try {
        $dir->delete();
        throw new RuntimeException('Nonempty directory was accepted for deletion.');
    } catch (DirectoryNotEmptyException) {}
    check($dir->exists());
    check($client->headObject(['Bucket'=>$bucket,'Key'=>$prefix.'/dir/'])['ContentLength']===0);
    check($file->read() === "abc\x00def\n");
    check(hash('sha256',$large->read())===hash('sha256',$content));
    $file->delete();
    $large->delete();
    $dir->delete();
    check(!$dir->exists());
    // External object in the dedicated test prefix creates an implicit directory.
    $client->putObject(['Bucket'=>$bucket,'Key'=>$prefix.'/implicit/child','Body'=>'x']);
    $implicit = $fs->directory('implicit');
    check($implicit->exists());
    $implicit->create();
    $implicit->file('child')->delete();
    check($implicit->exists());
    check(iterator_to_array($implicit->getIterator(),false) === []);
    $implicit->delete();
    check(!$implicit->exists());

    // A real provider must preserve byte-distinct names through the same
    // serializer, LIST encoding and pagination used by the adapter.
    $client->putObject(['Bucket'=>$bucket,'Key'=>$prefix.'/','Body'=>'']);
    $fs->directory('mix+% space/sub?')->create(true);
    $fs->directory('mix+% space/empty')->create();
    foreach ($treeFiles as $key=>$bytes) {
        $key=(string)$key;
        if ($key==='virtual/data.bin') {
            $client->putObject(['Bucket'=>$bucket,'Key'=>$prefix.'/'.$key,'Body'=>$bytes]);
        } else {
            $fs->file($key)->write($bytes);
        }
        check($fs->file($key)->read()===$bytes);
        check($fs->file($key)->metadata()->size===strlen($bytes));
    }
    $expectedDirectories=array_merge($treeDirectories,['virtual']);
    sort($expectedDirectories,SORT_STRING);
    $expectedFiles=array_map('strval',array_keys($treeFiles));
    sort($expectedFiles,SORT_STRING);
    $expectedAll=array_merge($expectedDirectories,$expectedFiles);
    sort($expectedAll,SORT_STRING);
    $expectedDirect=array_values(array_filter($expectedAll,static fn(string $key): bool=>!str_contains($key,'/')));
    $collect=static function(iterable $entries,bool $ordered=true): array {
        $paths=[];
        foreach ($entries as $entry) $paths[]=$entry->path->value;
        if ($ordered) sort($paths,SORT_STRING);
        return $paths;
    };
    foreach ([1,2,1000] as $pageSize) {
        $view=new S3Filesystem($client,new S3Config($bucket,$prefix,pageSize:$pageSize, listingEncoding:$listingEncoding));
        $iter=$view->root->getIterator();
        $actual=$collect($iter);
        if ($actual!==$expectedDirect) {
            $args=['Bucket'=>$bucket,'Prefix'=>$prefix.'/','Delimiter'=>'/','EncodingType'=>'url','MaxKeys'=>$pageSize];
            $diagnostic=[];
            for ($i=0;$i<32;++$i) {
                $page=$client->listObjectsV2($args);
                $diagnostic[]=['keys'=>array_column($page['Contents']??[],'Key'),
                    'prefixes'=>array_column($page['CommonPrefixes']??[],'Prefix'),
                    'truncated'=>$page['IsTruncated'],'count'=>$page['KeyCount']];
                if ($page['IsTruncated'] && is_string($page['NextContinuationToken']) && $page['NextContinuationToken']!=='') {
                    $args['ContinuationToken']=$page['NextContinuationToken'];
                    unset($args['StartAfter']);
                } elseif ($i===0 && $pageSize===1 && count($page['Contents']??[])===1) {
                    $args['StartAfter']=$prefix.'/';
                } else break;
            }
            $probes=[];
            foreach ([
                'delimiter-2'=>['Delimiter'=>'/','MaxKeys'=>2],
                'delimiter-1000'=>['Delimiter'=>'/','MaxKeys'=>1000],
                'delimiter-after-group'=>['Delimiter'=>'/','MaxKeys'=>1,'StartAfter'=>$prefix.'/mix+% space/'],
                'delimiter-after-group-upper-bound'=>['Delimiter'=>'/','MaxKeys'=>1,'StartAfter'=>$prefix.'/mix+% space0'],
                'flat-1000'=>['MaxKeys'=>1000],
                'flat-after-group'=>['MaxKeys'=>1000,'StartAfter'=>$prefix.'/mix+% space/'],
            ] as $label=>$opts) {
                $p=$client->listObjectsV2(['Bucket'=>$bucket,'Prefix'=>$prefix.'/','EncodingType'=>'url']+$opts);
                $probes[$label]=['keys'=>array_column($p['Contents']??[],'Key'),'prefixes'=>array_column($p['CommonPrefixes']??[],'Prefix'),'truncated'=>$p['IsTruncated'],'count'=>$p['KeyCount']];
            }
            throw new RuntimeException('Unexpected root listing: '.json_encode(['pageSize'=>$pageSize,'actual'=>$actual,'expected'=>$expectedDirect,'rawPages'=>$diagnostic,'probes'=>$probes],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        }
        $recursive=$iter->withMode(DirectoryTraversalMode::Recursive);
        check($collect($recursive)===$expectedAll);
        check($collect($recursive->files())===$expectedFiles);
        check($collect($recursive->directories())===$expectedDirectories);
        check($collect($recursive->withMaxDepth(1))===$expectedDirect);
        $bfs=$collect($recursive->withOrder(DirectoryTraversalOrder::BreadthFirst),false);
        $depths=array_map(static fn(string $key): int=>substr_count($key,'/'),$bfs);
        $sortedDepths=$depths; sort($sortedDepths,SORT_NUMERIC);
        check($depths===$sortedDepths);
        check($collect($recursive->withOrder(DirectoryTraversalOrder::BreadthFirst))===$expectedAll);
        check($collect($recursive->prune(static fn($directory): bool=>$directory->path->value==='mix+% space'))===array_values(array_filter($expectedAll,static fn(string $key): bool=>!str_starts_with($key,'mix+% space/'))));
        check($collect($recursive->withLimit(0))===[]);
    }
    // Read back a physical name independently to detect an aliased key.
    foreach ($treeFiles as $key=>$bytes) {
        $result=$client->getObject(['Bucket'=>$bucket,'Key'=>$prefix.'/'.(string)$key]);
        try { check($result['Body']->getContents()===$bytes); }
        finally { $result['Body']->close(); }
    }
    echo "Live nested listing and literal-key parity passed (3 page sizes, DFS/BFS)\n";
} catch (\Throwable $failure) {
    $testFailure = $failure;
    throw $failure;
} finally {
    // Attempt every exact-key cleanup; do not mask the primary test failure.
    $cleanupFailure = null;
    foreach (array_merge(['dir/x%2F-å.bin','dir/large','dir/empty','dir/','implicit/child','implicit/'],$treeCleanup) as $key) {
        try { $client->deleteObject(['Bucket'=>$bucket,'Key'=>$prefix.'/'.$key]); }
        catch (\Throwable $failure) { $cleanupFailure ??= $failure; }
    }
    if ($cleanupFailure !== null) {
        if ($testFailure === null) throw new RuntimeException('Integration cleanup failed.', previous: $cleanupFailure);
        fwrite(STDERR, "Integration cleanup also failed; inspect the disposable test bucket.\n");
    }
}
echo "S3 integration tests passed\n";
