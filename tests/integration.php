<?php
declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';
use Aws\S3\S3Client;
use Componenta\Filesystem\S3\{S3Config,S3Filesystem};
use Componenta\Filesystem\FileReadMode;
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
    $content = str_repeat('0123456789', 900000);
    $large->write($content);
    check(hash('sha256', $large->read()) === hash('sha256', $content));
    check(count(iterator_to_array($dir->getIterator(), false)) === 2);
    check(count(iterator_to_array($fs->root->getIterator(), false)) === 1);
    check(iterator_to_array($fs->root->getIterator()->withLimit(0),false) === []);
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
} finally {
    // Cleanup only exact object keys in the random test prefix.
    foreach (['dir/x%2F-å.bin','dir/large','dir/','implicit/child','implicit/'] as $key) $client->deleteObject(['Bucket'=>$bucket,'Key'=>$prefix.'/'.$key]);
}
echo "S3 integration tests passed\n";
