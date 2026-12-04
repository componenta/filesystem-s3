<?php
declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';
use Aws\S3\S3Client;
use Componenta\Filesystem\S3\{S3Config,S3Filesystem};
use Componenta\Filesystem\FileReadMode;
use Componenta\Filesystem\Exception\{DirectoryNotEmptyException, SizeLimitExceededException};
use GuzzleHttp\Psr7\Utils;
$bucket = getenv('S3_TEST_BUCKET');
if (!$bucket) throw new RuntimeException('Set S3_TEST_BUCKET to a disposable general-purpose bucket.');
$endpoint = getenv('S3_TEST_ENDPOINT');
$options = ['region'=>getenv('AWS_REGION') ?: 'us-east-1', 'version'=>'latest', 'http'=>['decode_content'=>false],'retries'=>0,'response_checksum_validation'=>'when_required'];
if ($endpoint) $options += ['endpoint'=>$endpoint, 'use_path_style_endpoint'=>true];
$client = new S3Client($options);
$prefix = 'componenta-tests-' . bin2hex(random_bytes(16));
$fs = new S3Filesystem($client, new S3Config($bucket, $prefix, pageSize: 1));
$dir = $fs->directory('dir');
$file = $dir->file('x%2F-å.bin');
$large = $dir->file('large');
function check(bool $ok): void { if (!$ok) throw new RuntimeException('S3 integration assertion failed.'); }
$testFailure = null;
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
        $otherView = new S3Filesystem($client, new S3Config($bucket, $prefix, pageSize:$pageSize));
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
} catch (\Throwable $failure) {
    $testFailure = $failure;
    throw $failure;
} finally {
    // Attempt every exact-key cleanup; do not mask the primary test failure.
    $cleanupFailure = null;
    foreach (['dir/x%2F-å.bin','dir/large','dir/empty','dir/','implicit/child','implicit/'] as $key) {
        try { $client->deleteObject(['Bucket'=>$bucket,'Key'=>$prefix.'/'.$key]); }
        catch (\Throwable $failure) { $cleanupFailure ??= $failure; }
    }
    if ($cleanupFailure !== null) {
        if ($testFailure === null) throw new RuntimeException('Integration cleanup failed.', previous: $cleanupFailure);
        fwrite(STDERR, "Integration cleanup also failed; inspect the disposable test bucket.\n");
    }
}
echo "S3 integration tests passed\n";
