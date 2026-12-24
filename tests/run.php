<?php
declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/buffers.php';

use Aws\MockHandler;
use Aws\Command;
use Aws\Result;
use Aws\S3\S3Client;
use Aws\Exception\AwsException;
use Componenta\Filesystem\Exception\{EntryTypeMismatchException, InvalidOperationException, InvalidPathException, ReadException, SizeLimitExceededException, WriteException};
use Componenta\Filesystem\S3\{S3Config, S3Filesystem};
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\Psr7\Response;

function mock(array $responses, ?S3Config $config = null): array {
    $handler = new MockHandler($responses);
    $client = new S3Client(['version' => '2006-03-01', 'region' => 'us-east-1', 'credentials' => ['key'=>'test', 'secret'=>'test'], 'handler' => $handler, 'retries' => 0, 'response_checksum_validation' => 'when_required']);
    return [new S3Filesystem($client, $config ?? new S3Config('test-bucket')), $handler];
}
function page(array $contents = [], array $prefixes = [], bool $truncated = false, ?string $token = null): Result {
    return new Result(['Name'=>'test-bucket', 'KeyCount'=>count($contents)+count($prefixes), 'EncodingType'=>'url', 'IsTruncated'=>$truncated, 'Contents'=>$contents, 'CommonPrefixes'=>$prefixes, 'NextContinuationToken'=>$token]);
}
function head(int $size): Result { return new Result(['ContentLength'=>$size]); }
function crc(string $body): string { return base64_encode(hash('crc32b', $body, true)); }
function written(string $body, string $etag = 'etag'): Result { return new Result(['ETag'=>$etag, 'ChecksumCRC32'=>crc($body)]); }
$part = str_repeat('x', 8 * 1024 * 1024);
[$fs, $handler] = mock([head(3), page(), new Result(['Body'=>Utils::streamFor('abc'), 'ContentLength'=>3])]);
equal($fs->file('foo')->read(), 'abc');
[$fs, $handler] = mock([head(3), page([['Key'=>'foo%2Fbar', 'Size'=>1]])]);
throws(EntryTypeMismatchException::class, fn() => $fs->file('foo')->exists());
[$fs, $handler] = mock([page(), written('abc')]);
$fs->file('foo')->write('abc');
equal($handler->getLastCommand()->getName(), 'PutObject');
equal((string) $handler->getLastCommand()['Body'], 'abc');
[$fs, $handler] = mock([page()]);
throws(SizeLimitExceededException::class, fn() => $fs->file('foo')->writeStream(Utils::streamFor('abc'), 2));
equal($handler->getLastCommand()->getName(), 'ListObjectsV2');
[$fs, $handler] = mock([page(), new Result(['UploadId'=>'u']), written($part, 'first'), written('x', 'last'), new Result(['ETag'=>'complete','ChecksumCRC32'=>crc($part.'x'),'ChecksumType'=>'FULL_OBJECT'])]);
$fs->file('big')->write(str_repeat('x', 8 * 1024 * 1024 + 1));
equal($handler->getLastCommand()->getName(), 'CompleteMultipartUpload');
equal($handler->getLastCommand()['ChecksumType'], 'FULL_OBJECT');
equal($handler->getLastCommand()['ChecksumCRC32'], crc($part.'x'));
equal($handler->getLastCommand()['MpuObjectSize'], strlen($part)+1);
equal($handler->getLastCommand()['MultipartUpload']['Parts'], [['ETag'=>'first','PartNumber'=>1,'ChecksumCRC32'=>crc($part)], ['ETag'=>'last','PartNumber'=>2,'ChecksumCRC32'=>crc('x')]]);
[$fs, $handler] = mock([page(), new Result(['UploadId'=>'u']), new Result(), new Result()]);
throws(WriteException::class, fn() => $fs->file('big')->write(str_repeat('x', 8 * 1024 * 1024 + 1)));
equal($handler->getLastCommand()->getName(), 'AbortMultipartUpload');
[$fs, $handler] = mock([head(3), page(), new Result(['ContentRange'=>'bytes 1-2/3', 'Body'=>Utils::streamFor('bc'), 'ContentLength'=>2, '@metadata'=>['statusCode'=>206]])]);
equal($fs->file('foo')->readRange(1, 100), 'bc');
[$fs, $handler] = mock([head(3), page(), new Result(['Body'=>Utils::streamFor('abc'), 'ContentLength'=>3])]);
throws(ReadException::class, fn() => $fs->file('foo')->readRange(1, 1));
// Page continuation and literal percent names (not decoded twice).
[$fs, $handler] = mock([page([['Key'=>'x%252Fy', 'Size'=>1]], truncated:true, token:'t'), page(), page([['Key'=>'z','Size'=>1]])]);
equal(array_map(fn($f) => $f->path->value, iterator_to_array($fs->root->getIterator(), false)), ['x%2Fy', 'z']);
function awsError(string $operation, int $status, string $code): AwsException {
    return new AwsException('Test service error', new Command($operation), ['response'=>new Response($status), 'code'=>$code]);
}
[$fs, $handler] = mock([awsError('HeadObject', 403, 'AccessDenied')]);
throws(ReadException::class, fn() => $fs->file('foo')->exists());
[$fs, $handler] = mock([awsError('HeadObject', 404, 'NotFound'), awsError('ListObjectsV2', 404, 'NoSuchBucket')]);
throws(ReadException::class, fn() => $fs->file('foo')->exists());
[$fs, $handler] = mock([awsError('HeadObject', 404, 'NotFound'), page(), page()]);
equal($fs->file('foo')->exists(), false);
[$fs, $handler] = mock([page([['Key'=>'a','Size'=>0]],truncated:true, token:'repeat'),page(),page([['Key'=>'b','Size'=>0]],truncated:true, token:'repeat')]);
throws(ReadException::class, fn() => iterator_to_array($fs->root->getIterator()));
[$fs, $handler] = mock([]);
equal($fs->file('a')->name, 'a');
equal($fs->file('a')->parent->path->value, '');
equal(count($handler), 0);
[$fs, $handler] = mock([page(), new Result(['UploadId'=>'u']), new Result(), awsError('AbortMultipartUpload', 403, 'AccessDenied')]);
throws(\Componenta\Filesystem\S3\Exception\MultipartCleanupException::class, fn() => $fs->file('big')->write(str_repeat('x', 8 * 1024 * 1024 + 1)));
[$fs] = mock([page(truncated:true,token:'empty')]);
throws(ReadException::class, fn()=>iterator_to_array($fs->root->getIterator()));
[$fs] = mock([page([['Key'=>'z','Size'=>0]],truncated:true,token:'t'),page(),page([['Key'=>'a','Size'=>0]])]);
throws(ReadException::class, fn()=>iterator_to_array($fs->root->getIterator()));
// Malformed listings must never turn into false absence or a writable address.
foreach ([
    ['Name'=>null], ['KeyCount'=>null], ['NextContinuationToken'=>'unexpected'], ['EncodingType'=>null], ['EncodingType'=>'wrong'], ['Contents'=>null], ['Contents'=>'bad'], ['Contents'=>[false]],
    ['Contents'=>[['Key'=>'other', 'Size'=>0]]], ['Contents'=>[['Key'=>'foo%2Fx']]],
    ['Contents'=>[['Key'=>'foo%2Fx', 'Size'=>-1]]], ['CommonPrefixes'=>[['Prefix'=>'foo%2Fx%2F']]],
    ['KeyCount'=>1], ['Contents'=>[['Key'=>'foo%2F%GG','Size'=>0]]],
    ['Contents'=>[['Key'=>'foo%2Fa','Size'=>0],['Key'=>'foo%2Fb','Size'=>0]]],
    ['Delimiter'=>'%2F'], ['MaxKeys'=>2], ['StartAfter'=>'foo'],
    ['Prefix'=>null], ['Delimiter'=>null], ['MaxKeys'=>null], ['StartAfter'=>null], ['ContinuationToken'=>null],
] as $override) {
    [$fs, $handler] = mock([new Result($override + ['Name'=>'test-bucket','KeyCount'=>is_array($override['Contents']??null)?count($override['Contents']):0,'EncodingType'=>'url', 'IsTruncated'=>false, 'Contents'=>[]])]);
    throws(ReadException::class, fn() => $fs->file('foo')->write('abc'));
    equal($handler->getLastCommand()->getName(), 'ListObjectsV2');
}
[$fs] = mock([new Result()]);
throws(ReadException::class, fn() => $fs->file('foo')->exists());
[$fs] = mock([head(1), page([['Key'=>'foo%2F%2Fbad','Size'=>0]])]);
throws(InvalidPathException::class, fn() => $fs->file('foo')->exists());
[$fs] = mock([awsError('HeadObject',404,'NotFound'), page([['Key'=>'dir%2F','Size'=>1]]), head(1)]);
throws(InvalidOperationException::class, fn() => $fs->file('dir/file')->exists());
[$fs, $handler] = mock([new Result(['ContentLength'=>3,'LastModified'=>new DateTimeImmutable('2026-01-01T10:00:00+02:00')]),page()]);
$metadata = $fs->file('foo')->metadata();
equal($metadata->size, 3);
equal(count($handler), 0);
// An inconsistent body must fail, with ownership cleaned up.
foreach ([['abcd',3], ['ab',3]] as [$bytes,$declared]) {
    $body = Utils::streamFor($bytes);
    [$fs] = mock([head($declared),page(),new Result(['Body'=>$body,'ContentLength'=>$declared])]);
    throws(ReadException::class, fn() => $fs->file('foo')->readStream());
    equal($body->isReadable(), false);
}
$body = Utils::streamFor('abc'); $body->read(1);
[$fs] = mock([head(3),page(),new Result(['Body'=>$body,'ContentLength'=>3])]);
throws(ReadException::class, fn() => $fs->file('foo')->read());
equal($body->isReadable(), false);
[$fs, $handler] = mock([head(3),page()]);
equal($fs->file('foo')->readRange(3,10), '');
equal(count($handler),0);
// Concurrent truncation after the initial HEAD: confirm actual EOF on a new HEAD.
[$fs] = mock([head(4),page(),awsError('GetObject',416,'InvalidRange'),head(3),page()]);
equal($fs->file('foo')->readRange(3,10), '');
[$fs] = mock([head(3),page(),awsError('GetObject',416,'InvalidRange'),head(3),page()]);
throws(ReadException::class, fn() => $fs->file('foo')->readRange(1,10));
[$fs] = mock([head(3),page(),new Result(['Body'=>Utils::streamFor('bc'),'ContentLength'=>2,'ContentRange'=>'bytes 1-2/3','@metadata'=>['statusCode'=>200]])]);
throws(ReadException::class, fn() => $fs->file('foo')->readRange(1,2));
[$fs, $handler] = mock([page(), written('different')]);
throws(WriteException::class, fn() => $fs->file('foo')->write('abc'));
equal($handler->getLastCommand()['ChecksumCRC32'],crc('abc'));
[$fs, $handler] = mock([page(),new Result(['UploadId'=>'u']),written('different'),new Result()]);
throws(WriteException::class, fn() => $fs->file('big')->write($part.'x'));
equal($handler->getLastCommand()->getName(),'AbortMultipartUpload');
[$fs, $handler] = mock([page(),new Result(['UploadId'=>'u']),written($part,'1'),written($part,'2'),written('last','3'),new Result(['ETag'=>'complete','ChecksumCRC32'=>crc($part.$part.'last'),'ChecksumType'=>'FULL_OBJECT'])]);
$fs->file('big')->write($part.$part.'last');
equal($handler->getLastCommand()['MultipartUpload']['Parts'], [
    ['ETag'=>'1','PartNumber'=>1,'ChecksumCRC32'=>crc($part)],
    ['ETag'=>'2','PartNumber'=>2,'ChecksumCRC32'=>crc($part)],
    ['ETag'=>'3','PartNumber'=>3,'ChecksumCRC32'=>crc('last')],
]);
[$fs, $handler] = mock([page(),new Result(['UploadId'=>'u']),written($part,'1'),written($part,'2'),new Result()]);
$borrowed = Utils::streamFor($part.$part.'x');
throws(SizeLimitExceededException::class, fn() => $fs->file('big')->writeStream($borrowed,2*strlen($part)));
equal($handler->getLastCommand()->getName(),'AbortMultipartUpload');
equal($borrowed->isReadable(),true); $borrowed->close();
[$fs, $handler] = mock([]);
throws(InvalidArgumentException::class, fn()=> $fs->file('foo')->presignedReadUrl(new DateTimeImmutable('-1 minute')));
throws(InvalidArgumentException::class, fn()=> $fs->file('foo')->presignedReadUrl(new DateTimeImmutable('+8 days')));
equal(count($handler),0);
// A complete response with a valid ETag alone does not prove complete object integrity.
foreach ([
    ['ETag'=>'complete'],
    ['ETag'=>'complete','ChecksumCRC32'=>crc('different')],
    ['ETag'=>'complete','ChecksumCRC32'=>crc($part.'x'),'ChecksumType'=>'COMPOSITE'],
    ['ETag'=>'complete','ChecksumCRC32'=>crc($part.'x'),'Bucket'=>'wrong-bucket'],
    ['ETag'=>'complete','ChecksumCRC32'=>crc($part.'x'),'Key'=>'wrong-key'],
] as $completion) {
    [$fs, $handler] = mock([page(),new Result(['UploadId'=>'u']),written($part,'1'),written('x','2'),new Result($completion),new Result()]);
    throws(WriteException::class, fn()=> $fs->file('big')->write($part.'x'));
    equal($handler->getLastCommand()->getName(),'AbortMultipartUpload');
    equal(count($handler),0);
}
// Check the full-object CRC incrementally and preserve failure on subsequent reads.
foreach ([crc('abc'), crc('wrong'), 'bad-checksum', crc('abc').'-2'] as $checksum) {
    $body = Utils::streamFor('abc');
    [$fs] = mock([head(3),page(),new Result(['Body'=>$body,'ContentLength'=>3,'ChecksumCRC32'=>$checksum])]);
    if ($checksum === crc('abc') || str_ends_with($checksum,'-2')) equal($fs->file('foo')->read(),'abc');
    else throws(ReadException::class,fn()=> $fs->file('foo')->read());
    equal($body->isReadable(),false);
}
// Validate the full response before emitting anything from malformed pages.
foreach ([
    ['Name'=>'wrong-bucket'], ['Prefix'=>'other'], ['ContinuationToken'=>'unexpected'],
    ['Contents'=>[['Key'=>'z','Size'=>0],['Key'=>'a','Size'=>0]]],
    ['CommonPrefixes'=>[['Prefix'=>'z%2F'],['Prefix'=>'a%2F']]],
] as $override) {
    [$fs] = mock([new Result($override + ['Name'=>'test-bucket','KeyCount'=>count($override['Contents']??[])+count($override['CommonPrefixes']??[]),'EncodingType'=>'url','IsTruncated'=>false])]);
    throws(ReadException::class,fn()=>iterator_to_array($fs->root->getIterator()));
}
// Explicitly creating an existing implicit directory must create its durable marker.
[$fs, $handler] = mock([
    awsError('HeadObject',404,'NotFound'),page([['Key'=>'dir%2Fchild','Size'=>1]]),
    page([['Key'=>'dir%2Fchild','Size'=>1]]),
    awsError('HeadObject',404,'NotFound'),page([['Key'=>'dir%2Fchild','Size'=>1]]),written(''),
]);
$fs->directory('dir')->create();
equal($handler->getLastCommand()->getName(),'PutObject');
equal($handler->getLastCommand()['Key'],'dir/');
equal(count($handler),0);
[$fs, $handler] = mock([
    awsError('HeadObject',404,'NotFound'),page([['Key'=>'dir%2F','Size'=>0]]),
    page([['Key'=>'dir%2F','Size'=>0]]),head(0),
]);
$fs->directory('dir')->create();
equal($handler->getLastCommand()->getName(),'HeadObject');
equal(count($handler),0);
throws(InvalidArgumentException::class, fn()=>S3Filesystem::fromOptions(new S3Config('test-bucket'),['response_checksum_validation'=>'when_supported']));
// Explicit parent marker establishes parent existence without another LIST.
[$fs,$handler] = mock([awsError('HeadObject',404,'NotFound'),page([['Key'=>'dir%2F','Size'=>0]]),head(0),page(),written('abc')]);
$fs->file('dir/file')->write('abc');
equal(count($handler),0);
equal($handler->getLastCommand()['Key'],'dir/file');
// Implicit parents still need a prefix probe; missing parents must not mutate.
[$fs,$handler] = mock([awsError('HeadObject',404,'NotFound'),page(),awsError('HeadObject',404,'NotFound'),page(),page()]);
throws(\Componenta\Filesystem\Exception\EntryNotFoundException::class,fn()=> $fs->file('dir/file')->write('abc'));
equal(count($handler),0);
// Recursive creation is one parent-first pass (4 calls per new directory with generic 404).
$responses = [];
foreach (['a','a/b','a/b/c'] as $name) array_push($responses,awsError('HeadObject',404,'NotFound'),page(),page(),written(''));
[$fs,$handler] = mock($responses);
$fs->directory('a/b/c')->create(true);
equal(count($handler),0);
equal($handler->getLastCommand()['Key'],'a/b/c/');
// Never create a descendant under a file or damaged marker.
[$fs,$handler] = mock([head(1),page()]);
throws(EntryTypeMismatchException::class,fn()=> $fs->directory('a/b')->create(true));
equal(count($handler),0);
[$fs,$handler] = mock([awsError('HeadObject',404,'NotFound'),page([['Key'=>'a%2F','Size'=>1]]),page([['Key'=>'a%2F','Size'=>1]])]);
throws(InvalidOperationException::class,fn()=> $fs->directory('a/b')->create(true));
equal(count($handler),0);
// SDK profile is enforced for injected clients as well as the factory.
throws(InvalidArgumentException::class, fn()=>new S3Filesystem(new S3Client(['version'=>'2006-03-01','region'=>'us-east-1','credentials'=>['key'=>'test','secret'=>'test'],'response_checksum_validation'=>'when_supported']),new S3Config('test-bucket')));
// Cleanup reports the remote identity needed for deliberate operator recovery.
[$fs,$handler] = mock([page(),new Result(['UploadId'=>'recoverable']),new Result(),awsError('AbortMultipartUpload',403,'AccessDenied')]);
try { $fs->file('big')->write($part.'x'); throw new RuntimeException('Expected cleanup failure'); }
catch (\Componenta\Filesystem\S3\Exception\MultipartCleanupException $e) {
    equal([$e->bucket,$e->objectKey,$e->uploadId],['test-bucket','big','recoverable']);
    equal($e->uploadFailure instanceof WriteException,true);
    equal($e->getPrevious() instanceof WriteException,true);
}
equal(count($handler),0);
// NoSuchUpload means no live upload to abort, not proof of no object publication.
[$fs,$handler] = mock([page(),new Result(['UploadId'=>'u']),written($part,'1'),written('x','2'),awsError('CompleteMultipartUpload',500,'InternalError'),awsError('AbortMultipartUpload',404,'NoSuchUpload')]);
throws(WriteException::class,fn()=> $fs->file('big')->write($part.'x'));
equal(count($handler),0);
// Mismatched creation identity must not upload parts or complete.
[$fs,$handler] = mock([page(),new Result(['UploadId'=>'u','Key'=>'wrong']),new Result()]);
throws(WriteException::class,fn()=> $fs->file('big')->write($part.'x'));
equal($handler->getLastCommand()->getName(),'AbortMultipartUpload');
equal(count($handler),0);
// Empty-directory delete reuses the already validated path, and never deletes children.
[$fs,$handler] = mock([awsError('HeadObject',404,'NotFound'),page([['Key'=>'dir%2F','Size'=>0]]),page([['Key'=>'dir%2F','Size'=>0]]),page([['Key'=>'dir%2F','Size'=>0]]),new Result()]);
$fs->directory('dir')->delete();
equal(count($handler),0);
equal($handler->getLastCommand()->getName(),'DeleteObject');
equal($handler->getLastCommand()['Key'],'dir/');
[$fs,$handler] = mock([awsError('HeadObject',404,'NotFound'),page([['Key'=>'dir%2Fchild','Size'=>1]]),page([['Key'=>'dir%2Fchild','Size'=>1]]),page([['Key'=>'dir%2Fchild','Size'=>1]])]);
throws(\Componenta\Filesystem\Exception\DirectoryNotEmptyException::class,fn()=> $fs->directory('dir')->delete());
equal(count($handler),0);
equal($handler->getLastCommand()->getName(),'ListObjectsV2');
[$fs,$handler] = mock([awsError('HeadObject',404,'NotFound'),page(),page()]);
$fs->directory('dir')->delete();
equal(count($handler),0);
[$fs,$handler] = mock([]);
throws(InvalidOperationException::class,fn()=> $fs->root->delete());
equal(count($handler),0);
// Page-local collision validation eliminates per-file network probes on flat pages.
$flat = [];
for ($i=0; $i<1000; ++$i) $flat[] = ['Key'=>sprintf('file-%04d', $i), 'Size'=>1];
[$fs,$handler] = mock([page($flat)]);
equal(count(iterator_to_array($fs->root->getIterator(),false)),1000);
equal(count($handler),0);
equal($handler->getLastCommand()->getName(),'ListObjectsV2');
// Same-page collisions fail even without independent HEAD/LIST responses.
[$fs,$handler] = mock([page([['Key'=>'a','Size'=>1],['Key'=>'a-','Size'=>1]],[['Prefix'=>'a%2F']])]);
throws(EntryTypeMismatchException::class,fn()=>iterator_to_array($fs->root->getIterator()));
equal(count($handler),0);
// An opposite kind beyond the current page needs a targeted probe.
[$fs,$handler] = mock([page([['Key'=>'a','Size'=>1]],truncated:true,token:'next'),page([['Key'=>'a%2Fchild','Size'=>1]])]);
throws(EntryTypeMismatchException::class,fn()=>iterator_to_array($fs->root->getIterator()));
equal(count($handler),0);
equal($handler->getLastCommand()['Prefix'],'a/');
// When a directory's opposite key precedes the covered interval, retain HEAD.
[$fs,$handler] = mock([page([['Key'=>'a-','Size'=>1]],truncated:true,token:'next'),page(),page([], [['Prefix'=>'a%2F']]),head(1)]);
throws(EntryTypeMismatchException::class,fn()=>iterator_to_array($fs->root->getIterator()));
equal(count($handler),0);
equal($handler->getLastCommand()['Key'],'a');
// A complete mixed page needs one marker/descendant probe per directory, not per file.
[$fs,$handler] = mock([page([['Key'=>'10','Size'=>1],['Key'=>'a-','Size'=>1]],[['Prefix'=>'a%2F'],['Prefix'=>'b%2F']]),page([['Key'=>'a%2F','Size'=>0]]),page([['Key'=>'b%2Fchild','Size'=>1]])]);
equal(array_map(fn($e)=>$e->path->value,iterator_to_array($fs->root->getIterator(),false)),['10','a-','a','b']);
equal(count($handler),0);
// A prefix is not evidence that the slash object is empty or that the directory still exists.
foreach ([page([['Key'=>'d%2F','Size'=>1]]),page([['Key'=>'d%2F%2Fbad','Size'=>1]]),page()] as $i=>$probe) {
    [$fs,$handler] = mock([page([], [['Prefix'=>'d%2F']]),$probe]);
    throws([InvalidOperationException::class,InvalidPathException::class,ReadException::class][$i],fn()=>iterator_to_array($fs->root->getIterator()));
    equal(count($handler),0);
}
// Keys whose counterpart lies inside a truncated page also need no probe.
[$fs,$handler] = mock([page([['Key'=>'a','Size'=>1],['Key'=>'z','Size'=>1]],truncated:true,token:'next'),page(),page([['Key'=>'zz','Size'=>1]])]);
equal(array_map(fn($e)=>$e->name,iterator_to_array($fs->root->getIterator(),false)),['a','z','zz']);
equal(count($handler),0);
// A key whose 1024-byte limit rules out a directory needs no opposite-kind probe.
$long = str_repeat('x',1024);
[$fs,$handler] = mock([page([['Key'=>$long,'Size'=>1]],truncated:true,token:'next'),page([['Key'=>'z','Size'=>1]])]);
equal(array_map(fn($e)=>$e->name,iterator_to_array($fs->root->getIterator(),false)),[$long,'z']);
equal(count($handler),0);
// Independent in-memory S3 model: group actual keys, sort by byte order, then
// paginate. The model knows nothing about the adapter's interval optimization.
// This also exercises real MockHandler callbacks once Composer is available.
mt_srand(71942);
$alphabet = ['0','10','a','a!','a-','a.','a0','aa','b','f%2F','z','å','ж','中'];
for ($trial=0; $trial<200; ++$trial) {
    $raw = []; $expected = []; $collision = false;
    foreach ($alphabet as $name) {
        $shape = mt_rand(0,$trial % 2 === 0 ? 4 : 5);
        if ($shape === 0) continue;
        if ($shape === 1 || $shape === 5) { $raw[$name]=1; $expected[$name]='file'; }
        if ($shape >= 2) {
            if ($shape === 2 || $shape === 4) $raw[$name.'/']=0;
            if ($shape >= 3) $raw[$name.'/child']=1;
            if ($shape === 5) $collision = true;
            $expected[$name]='directory';
        }
    }
    $pageSize = mt_rand(1,8);
    $calls = 0;
    $service = static function($command) use ($raw, &$calls): Result|AwsException {
        ++$calls;
        if ($command->getName() === 'HeadObject') {
            $key = $command['Key'];
            return array_key_exists($key,$raw) ? head($raw[$key]) : awsError('HeadObject',404,'NotFound');
        }
        if ($command->getName() !== 'ListObjectsV2') throw new LogicException('Unexpected model operation.');
        $prefix = $command['Prefix']; $delimiter = $command['Delimiter'] ?? null;
        $grouped = [];
        foreach ($raw as $key=>$size) {
            $key = (string) $key;
            if (!str_starts_with($key,$prefix)) continue;
            $suffix = substr($key,strlen($prefix));
            $position = $delimiter === '/' ? strpos($suffix,'/') : false;
            if ($position !== false) $grouped[$prefix.substr($suffix,0,$position+1)] = null;
            else $grouped[$key]=$size;
        }
        uksort($grouped,static fn($a,$b)=>strcmp((string)$a,(string)$b));
        $offset = isset($command['ContinuationToken']) ? (int) substr($command['ContinuationToken'],2) : 0;
        $slice = array_slice($grouped,$offset,$command['MaxKeys'],true);
        $objects=[];$prefixes=[];
        foreach ($slice as $key=>$size) {
            if ($size === null) $prefixes[]=['Prefix'=>rawurlencode((string)$key)];
            else $objects[]=['Key'=>rawurlencode((string)$key),'Size'=>$size];
        }
        $next = $offset+count($slice);
        $more = $next<count($grouped);
        return page($objects,$prefixes,$more,$more?'t:'.$next:null);
    };
    $modelHandler = new MockHandler(array_fill(0,200,$service));
    $modelClient = new S3Client(['version'=>'2006-03-01','region'=>'us-east-1','credentials'=>['key'=>'test','secret'=>'test'],'handler'=>$modelHandler,'retries'=>0,'response_checksum_validation'=>'when_required']);
    $modelFs = new S3Filesystem($modelClient,new S3Config('test-bucket',pageSize:$pageSize));
    if ($collision) {
        throws(EntryTypeMismatchException::class,fn()=>iterator_to_array($modelFs->root->getIterator(),false));
    } else {
        $actual=[];
        foreach ($modelFs->root->getIterator() as $entry) {
            equal(array_key_exists($entry->name,$actual),false);
            $actual[$entry->name]=$entry instanceof \Componenta\Filesystem\DirectoryInterface?'directory':'file';
        }
        ksort($actual,SORT_STRING);ksort($expected,SORT_STRING);
        equal($actual,$expected);
    }
    if ($calls > 100) throw new RuntimeException('Unexpected model request amplification.');
}
echo "SDK mock tests passed (including 200 randomized listing models)\n";

// The actual SDK provides integer HTTP status metadata even on MockHandler
// results. A parsed payload alone is not proof of the required success status.
foreach ([201,202,204,206,301,404,500,'200'] as $status) {
    [$fs,$handler] = mock([new Result(['ContentLength'=>3,'@metadata'=>['statusCode'=>$status]])]);
    throws(ReadException::class,fn()=> $fs->file('foo')->exists());
    equal(count($handler),0);
    [$fs,$handler] = mock([new Result(['Name'=>'test-bucket','KeyCount'=>0,'EncodingType'=>'url','IsTruncated'=>false,'@metadata'=>['statusCode'=>$status]])]);
    throws(ReadException::class,fn()=> $fs->file('foo')->write('abc'));
    equal(count($handler),0);
    equal($handler->getLastCommand()->getName(),'ListObjectsV2');
    $body = Utils::streamFor('abc');
    [$fs,$handler] = mock([head(3),page(),new Result(['Body'=>$body,'ContentLength'=>3,'@metadata'=>['statusCode'=>$status]])]);
    throws(ReadException::class,fn()=> $fs->file('foo')->read());
    equal($body->isReadable(),false);
    equal(count($handler),0);
    [$fs,$handler] = mock([page(),new Result(['ETag'=>'confirmed','ChecksumCRC32'=>crc('abc'),'@metadata'=>['statusCode'=>$status]])]);
    throws(WriteException::class,fn()=> $fs->file('foo')->write('abc'));
    equal(count($handler),0);
}
// PermanentRedirectMiddleware rejects a parsed result before execute() returns.
// If closing the body attached to its exception also fails, preserve both errors.
$body = new FaultStream(Utils::streamFor('abc'), failClose: true);
[$fs,$handler] = mock([head(3),page(),new Result(['Body'=>$body,'ContentLength'=>3,'@metadata'=>['statusCode'=>301]])]);
try {
    $fs->file('foo')->read();
    throw new RuntimeException('Redirect with failed stream cleanup was accepted.');
} catch (\Componenta\Filesystem\Exception\ReadCleanupException $e) {
    equal($e->readFailure instanceof ReadException,true);
    equal($e->readFailure->getPrevious() instanceof \Aws\S3\Exception\PermanentRedirectException,true);
    equal($body->closeCalls,1);
}
equal(count($handler),0);

// Do not lose a known multipart upload ID when initiation metadata is invalid.
[$fs,$handler] = mock([page(),new Result(['UploadId'=>'recoverable','@metadata'=>['statusCode'=>202]]),new Result(['@metadata'=>['statusCode'=>204]])]);
throws(WriteException::class,fn()=> $fs->file('big')->write($part.'x'));
equal($handler->getLastCommand()->getName(),'AbortMultipartUpload');
equal($handler->getLastCommand()['UploadId'],'recoverable');
equal(count($handler),0);
// An asynchronous deletion response does not confirm deletion.
[$fs,$handler] = mock([head(3),page(),new Result(['@metadata'=>['statusCode'=>202]])]);
throws(WriteException::class,fn()=> $fs->file('foo')->delete());
equal(count($handler),0);
[$fs,$handler] = mock([head(3),page(),new Result(['@metadata'=>['statusCode'=>204]])]);
$fs->file('foo')->delete(); equal(count($handler),0);
// Status failure from a part or completion still goes through abort.
foreach ([false,true] as $atCompletion) {
    $badStatus = new Result(['ETag'=>'test','ChecksumCRC32'=>crc($atCompletion?$part.'x':$part),'@metadata'=>['statusCode'=>202]]);
    $responses = [page(),new Result(['UploadId'=>'u'])];
    if ($atCompletion) array_push($responses,written($part,'1'),written('x','2'));
    array_push($responses,$badStatus,new Result(['@metadata'=>['statusCode'=>204]]));
    [$fs,$handler] = mock($responses);
    throws(WriteException::class,fn()=> $fs->file('big')->write($part.'x'));
    equal($handler->getLastCommand()->getName(),'AbortMultipartUpload');
    equal(count($handler),0);
}
echo "HTTP status and multipart cleanup regression tests passed\n";

// Exercise the real Componenta iterators (not only the adapter entry source).
// This model independently groups actual object keys and applies S3 pagination.
function nestedModel(int $pageSize): array {
    $objects = [
        'tenant/a/' => '', 'tenant/a/sub/' => '', 'tenant/a/sub/deep.txt'=>'abcd',
        'tenant/a/one.txt'=>"first\nsecond\n", 'tenant/b/two.bin'=>"a\0b",
        'tenant/c/'=>'', 'tenant/root.txt'=>'root',
        'tenant-other/secret.txt'=>'not visible',
    ];
    $calls = new stdClass(); $calls->count = 0; $calls->keys = [];
    $service = static function($command) use ($objects,$calls): Result|AwsException {
        ++$calls->count;
        $operation=$command->getName();
        if ($operation==='HeadObject' || $operation==='GetObject') {
            $key=$command['Key']; $calls->keys[]=$key;
            if (!array_key_exists($key,$objects)) return awsError($operation,404,$operation==='HeadObject'?'NotFound':'NoSuchKey');
            $data=$objects[$key];
            return $operation==='HeadObject'?head(strlen($data)):new Result(['Body'=>Utils::streamFor($data),'ContentLength'=>strlen($data)]);
        }
        if ($operation!=='ListObjectsV2') throw new LogicException('Unexpected model operation.');
        $prefix=$command['Prefix']; $calls->keys[]=$prefix;
        $delimiter=$command['Delimiter']??null;
        $group=[];
        foreach ($objects as $key=>$data) {
            if (!str_starts_with($key,$prefix)) continue;
            $suffix=substr($key,strlen($prefix));
            $slash=$delimiter==='/'?strpos($suffix,'/'):false;
            if ($slash!==false) $group[$prefix.substr($suffix,0,$slash+1)]=null;
            else $group[$key]=strlen($data);
        }
        uksort($group,static fn($a,$b)=>strcmp((string)$a,(string)$b));
        $offset=isset($command['ContinuationToken'])?(int)substr($command['ContinuationToken'],2):0;
        if (isset($command['StartAfter']) && !isset($command['ContinuationToken'])) {
            foreach (array_keys($group) as $key) {
                if (strcmp((string)$key,$command['StartAfter'])>0) break;
                ++$offset;
            }
        }
        $slice=array_slice($group,$offset,$command['MaxKeys'],true);
        $contents=[];$prefixes=[];
        foreach ($slice as $key=>$size) {
            if ($size===null) $prefixes[]=['Prefix'=>rawurlencode((string)$key)];
            else $contents[]=['Key'=>rawurlencode((string)$key),'Size'=>$size];
        }
        $next=$offset+count($slice); $more=$next<count($group);
        $result=page($contents,$prefixes,$more,$more?'t:'.$next:null);
        $result['Prefix']=rawurlencode($prefix); $result['MaxKeys']=$command['MaxKeys'];
        if ($delimiter!==null) $result['Delimiter']=rawurlencode($delimiter);
        if (isset($command['ContinuationToken'])) $result['ContinuationToken']=$command['ContinuationToken'];
        if (isset($command['StartAfter'])) $result['StartAfter']=rawurlencode($command['StartAfter']);
        return $result;
    };
    $handler=new MockHandler(array_fill(0,1000,$service));
    $client=new S3Client(['version'=>'2006-03-01','region'=>'us-east-1','credentials'=>['key'=>'test','secret'=>'test'],'handler'=>$handler,'retries'=>0,'response_checksum_validation'=>'when_required']);
    return [new S3Filesystem($client,new S3Config('test-bucket','tenant',pageSize:$pageSize)),$calls];
}
function paths(iterable $entries,bool $sort=false): array {
    $values=[];
    foreach ($entries as $entry) $values[]=$entry->path->value;
    if ($sort) sort($values,SORT_STRING);
    return $values;
}
use Componenta\Filesystem\{DirectoryTraversalMode, DirectoryTraversalOrder, FileReadMode};
use Componenta\Filesystem\Exception\TraversalLimitExceededException;
foreach ([1,2,1000] as $pageSize) {
    [$fs,$calls] = nestedModel($pageSize);
    $base=$fs->root->getIterator();
    $recursive=$base->withMode(DirectoryTraversalMode::Recursive);
    equal($calls->count,0);
    equal($base->mode,DirectoryTraversalMode::NonRecursive);
    equal(paths($recursive->withLimit(0)),[]);
    equal(paths($recursive->withMaxDepth(0)),[]);
    equal(paths($recursive->files()->directories()),[]);
    equal($calls->count,0);
    equal(paths($base,true),['a','b','c','root.txt']);
    equal(paths($recursive,true),['a','a/one.txt','a/sub','a/sub/deep.txt','b','b/two.bin','c','root.txt']);
    equal(paths($recursive->withMaxDepth(1),true),['a','b','c','root.txt']);
    equal(paths($recursive->withMaxDepth(2),true),['a','a/one.txt','a/sub','b','b/two.bin','c','root.txt']);
    equal(paths($recursive->files()->matching('*.txt'),true),['a/one.txt','a/sub/deep.txt','root.txt']);
    equal(paths($recursive->directories(),true),['a','a/sub','b','c']);
    equal(paths($recursive->prune(static fn($dir)=>$dir->name==='a'),true),['a','b','b/two.bin','c','root.txt']);
    $breadth=$recursive->withOrder(DirectoryTraversalOrder::BreadthFirst);
    $depths=array_map(static fn($p)=>substr_count($p,'/')+1,paths($breadth));
    $sorted=$depths; sort($sorted); equal($depths,$sorted);
    $depth=paths($recursive); equal(array_search('a/sub', $depth,true)<array_search('a/sub/deep.txt',$depth,true),true);
    equal(paths($recursive->withLimit(1)),array_slice($depth,0,1));
    throws(TraversalLimitExceededException::class,fn()=> paths($recursive->withScanLimit(2)->filter(static fn($e)=>false)));
    equal(paths($recursive,true),['a','a/one.txt','a/sub','a/sub/deep.txt','b','b/two.bin','c','root.txt']);
    foreach ($calls->keys as $key) equal(str_starts_with($key,'tenant/'),true);
    $iter=$fs->file('a/one.txt')->getIterator();
    $chunked=$iter->withMode(FileReadMode::Chunks)->withChunkSize(4);
    equal(iterator_to_array($iter,false),["first\n","second\n"]);
    equal(iterator_to_array($chunked,false),str_split("first\nsecond\n",4));
    equal(iterator_to_array($chunked,false),str_split("first\nsecond\n",4));
    throws(SizeLimitExceededException::class,fn()=>iterator_to_array($iter->withMaxLineBytes(5),false));
    throws(SizeLimitExceededException::class,fn()=>iterator_to_array($chunked->withMaxBytes(2),false));
}
echo "Nested traversal, limits, filtering, replay and prefix isolation passed (3 page sizes)\n";

// Verify the adapter-level string path preserves every source byte at the
// exact multipart boundary, not just the checksum of a potentially short copy.
$binaryPart = str_repeat("\x00\xffAB", 2 * 1024 * 1024);
foreach (['', $binaryPart, $binaryPart.'tail', $binaryPart.$binaryPart] as $input) {
    $expectedParts=str_split($input,strlen($binaryPart));
    $received=[];
    if (count($expectedParts)<=1) {
        $callback=static function($command) use ($input,&$received): Result {
            equal($command->getName(),'PutObject');
            $received[]=(string)$command['Body'];
            equal($command['ContentLength'],strlen($input));
            equal($command['ChecksumCRC32'],crc($input));
            return written($input);
        };
        $responses=[page(),$callback];
    } else {
        $responses=[page(),new Result(['UploadId'=>'u'])];
        foreach ($expectedParts as $number=>$expectedPart) {
            $responses[]=static function($command) use ($number,$expectedPart,&$received): Result {
                equal($command->getName(),'UploadPart');
                equal($command['PartNumber'],$number+1);
                $received[]=(string)$command['Body'];
                equal($command['ContentLength'],strlen($expectedPart));
                equal($command['ChecksumCRC32'],crc($expectedPart));
                return written($expectedPart,'part'.($number+1));
            };
        }
        $responses[]=static function($command) use ($input): Result {
            equal($command->getName(),'CompleteMultipartUpload');
            equal($command['MpuObjectSize'],strlen($input));
            equal($command['ChecksumCRC32'],crc($input));
            return new Result(['ETag'=>'complete','ChecksumCRC32'=>crc($input),'ChecksumType'=>'FULL_OBJECT']);
        };
    }
    [$fs,$handler]=mock($responses);
    $fs->file('binary')->write($input);
    equal(implode('',$received),$input);
    equal(count($handler),0);
}
$input=Utils::streamFor('ignored'."\0abc"); $input->seek(7);
[$fs,$handler]=mock([page(),written("\0abc")]);
$fs->file('foo')->writeStream($input,4);
equal((string)$handler->getLastCommand()['Body'],"\0abc");
equal($input->isReadable(),true); equal($input->tell(),11); $input->close();
[$fs,$handler]=mock([page(),written('')]);
$input=Utils::streamFor(''); $fs->file('foo')->writeStream($input,0);
equal($input->isReadable(),true); $input->close(); equal(count($handler),0);
// Short, forward-only reads must still produce full parts except for the tail.
$input = Utils::streamFor('skip'.$part."\0end");
$input->seek(4);
$borrowed = new FaultStream(new \GuzzleHttp\Psr7\NoSeekStream($input), maxRead: 8191);
[$fs,$handler] = mock([page(),new Result(['UploadId'=>'u']),written($part,'one'),written("\0end",'two'),
    new Result(['ETag'=>'complete','ChecksumCRC32'=>crc($part."\0end"),'ChecksumType'=>'FULL_OBJECT'])]);
$fs->file('binary')->writeStream($borrowed, strlen($part)+4);
equal($handler->getLastCommand()->getName(), 'CompleteMultipartUpload');
equal($handler->getLastCommand()['MpuObjectSize'], strlen($part)+4);
equal($borrowed->closeCalls, 0);
equal($borrowed->eof(), true);
$borrowed->close();

// A limit violation consumes just the first excess byte and cannot publish a prefix.
$input = Utils::streamFor('abcdef');
[$fs,$handler] = mock([page()]);
throws(SizeLimitExceededException::class, fn() => $fs->file('binary')->writeStream($input, 3));
equal($input->getContents(), 'ef');
equal($handler->getLastCommand()->getName(), 'ListObjectsV2');
$input->close();
echo "Adapter string/stream upload boundary tests passed\n";

 
// Long XML sizes are strings in the real SDK, not necessarily native integers.
foreach (['0','0003','3','9223372036854775807'] as $size) {
    [$fs,$handler] = mock([page([['Key'=>'foo','Size'=>$size]])]);
    equal(array_map(static fn($entry)=>$entry->name,iterator_to_array($fs->root->getIterator(),false)),['foo']);
    equal(count($handler),0);
}
foreach (['','-1','1e3','1.5','+2',' 1','9223372036854775808',true,1.0,null] as $size) {
    [$fs,$handler] = mock([page([['Key'=>'foo','Size'=>$size]])]);
    throws(ReadException::class,fn()=>iterator_to_array($fs->root->getIterator(),false));
    equal(count($handler),0);
}
foreach (['bad','1e3','9223372036854775808','2','3, 3'] as $raw) {
    [$fs,$handler] = mock([new Result(['ContentLength'=>3,'@metadata'=>['statusCode'=>200,'headers'=>['content-length'=>$raw]]])]);
    throws(ReadException::class,fn()=> $fs->file('foo')->exists());
    equal(count($handler),0);
    $body=Utils::streamFor('abc');
    [$fs,$handler] = mock([head(3),page(),new Result(['Body'=>$body,'ContentLength'=>3,'@metadata'=>['statusCode'=>200,'headers'=>['content-length'=>$raw]]])]);
    throws(ReadException::class,fn()=> $fs->file('foo')->read());
    equal($body->isReadable(),false);
    equal(count($handler),0);
}
echo "SDK decimal size and raw framing regression tests passed\n";

 
// AWS HTTP exceptions can retain a raw response body, a parsed result body,
// or both. Release owned resources even when no successful Result is returned.
foreach (['raw','shared','distinct','both-fail'] as $scenario) {
    $raw = new FaultStream(Utils::streamFor('error'), failClose: $scenario === 'both-fail');
    $parsed = match ($scenario) {
        'raw' => null,
        'shared' => $raw,
        default => new FaultStream(Utils::streamFor('parsed'), failClose: $scenario === 'both-fail'),
    };
    $error = new AwsException('Forbidden', new Command('GetObject'), [
        'code' => 'AccessDenied',
        'response' => new Response(403, [], $raw),
        'result' => $parsed === null ? null : new Result(['Body'=>$parsed]),
    ]);
    [$fs,$handler] = mock([head(3),page(),$error]);
    try {
        $fs->file('foo')->read();
        throw new RuntimeException('Rejected GET was accepted.');
    } catch (\Componenta\Filesystem\Exception\ReadCleanupException $e) {
        equal($scenario,'both-fail');
        equal($e->getPrevious()->getMessage(),'injected close');
        equal($e->readFailure instanceof \Componenta\Filesystem\Exception\ReadCleanupException,true);
        equal($e->readFailure->getPrevious()->getMessage(),'injected close');
        equal($e->readFailure->readFailure instanceof ReadException,true);
        equal($e->readFailure->readFailure->getPrevious(),$error);
    } catch (ReadException $e) {
        equal($scenario !== 'both-fail',true);
        equal($e->getPrevious(),$error);
    }
    equal($raw->closeCalls,1);
    equal($raw->isReadable(),false);
    if ($parsed !== null) { equal($parsed->closeCalls,1); equal($parsed->isReadable(),false); }
    equal(count($handler),0);
}
foreach ([false,true] as $failClose) {
    $raw = new FaultStream(Utils::streamFor('range error'), failClose: $failClose);
    $error = new AwsException('Invalid range',new Command('GetObject'),[
        'code'=>'InvalidRange','response'=>new Response(416,[],$raw),
    ]);
    $responses = [head(4),page(),$error];
    if (!$failClose) array_push($responses,head(3),page());
    [$fs,$handler] = mock($responses);
    if ($failClose) {
        throws(\Componenta\Filesystem\Exception\ReadCleanupException::class,fn()=> $fs->file('foo')->readRange(3,1));
    } else {
        equal($fs->file('foo')->readRange(3,1),'');
    }
    equal($raw->closeCalls,1);
    equal(count($handler),0);
}
echo "Rejected GET raw response and cleanup regression tests passed\n";

 
// MinIO's exact-prefix fast path can report a terminal marker-only page
// at MaxKeys=1 even when children exist. Resume after the marker, never
// treating it as proof of emptiness or accepting a repeated marker.
$config = new S3Config('test-bucket','tenant',pageSize:1);
$marker = page([['Key'=>'tenant%2F','Size'=>0]]);
$first = page([['Key'=>'tenant%2Fa','Size'=>1]],truncated:true,token:'next');
$first['StartAfter']='tenant%2F';
$last = page([['Key'=>'tenant%2Fb','Size'=>1]]);
$last['ContinuationToken']='next';
[$fs,$handler] = mock([
    $marker,
    static function($command) use ($first): Result {
        equal($command['StartAfter'],'tenant/');
        equal($command['MaxKeys'],1);
        equal(isset($command['ContinuationToken']),false);
        return $first;
    },
    page(), // Opposite-kind probe outside the first child's covered interval.
    static function($command) use ($last): Result {
        equal(isset($command['StartAfter']),false);
        equal($command['ContinuationToken'],'next');
        return $last;
    },
],$config);
equal(paths($fs->root->getIterator(),true),['a','b']);
equal(count($handler),0);

// Empty directory still returns no children after an actual follow-up.
// A bad echo, nonadvancing key or nonempty marker fails closed.
$emptyAfter=page(); $emptyAfter['StartAfter']='tenant%2F';
[$fs,$handler]=mock([$marker,$emptyAfter],$config);
equal(paths($fs->root->getIterator()),[]);
equal(count($handler),0);
$badEcho=page(); $badEcho['StartAfter']='other%2F';
foreach ([$marker,$badEcho] as $bad) {
    [$fs,$handler]=mock([$marker,$bad],$config);
    throws(ReadException::class,fn()=>paths($fs->root->getIterator()));
    equal(count($handler),0);
}
[$fs,$handler]=mock([page([['Key'=>'tenant%2F','Size'=>1]])],$config);
throws(InvalidOperationException::class,fn()=>paths($fs->root->getIterator()));
equal(count($handler),0);

// An explicit marker with hidden children must never permit directory deletion.
$config = new S3Config('test-bucket',pageSize:1);
$dirMarker = page([['Key'=>'dir%2F','Size'=>0]]);
[$fs,$handler]=mock([
    awsError('HeadObject',404,'NotFound'),$dirMarker,$dirMarker,$dirMarker,
    page([['Key'=>'dir%2Fchild','Size'=>1]]),
],$config);
throws(\Componenta\Filesystem\Exception\DirectoryNotEmptyException::class,fn()=> $fs->directory('dir')->delete());
equal(count($handler),0);
equal($handler->getLastCommand()->getName(),'ListObjectsV2');
equal($handler->getLastCommand()['StartAfter'],'dir/');
echo "Exact-prefix marker pagination regression tests passed\n";

 
// The SDK retains error response bodies for all operations, not only GET.
// Test at the adapter boundary, including the 404 absence recheck.
foreach ([403,404] as $status) {
    foreach ([false,true] as $failClose) {
        $body=new FaultStream(Utils::streamFor('head error'),failClose:$failClose);
        $error=new AwsException('HEAD error',new Command('HeadObject'),[
            'code'=>$status===404?'NotFound':'AccessDenied',
            'response'=>new Response($status,[],$body),
        ]);
        $responses=[$error];
        if ($status===404 && !$failClose) array_push($responses,page(),page());
        [$fs,$handler]=mock($responses);
        if ($failClose) {
            try {
                $fs->file('foo')->exists();
                throw new RuntimeException('HEAD cleanup failure was accepted.');
            } catch (\Componenta\Filesystem\Exception\ReadCleanupException $e) {
                equal($e->readFailure instanceof ReadException,true);
                equal($e->readFailure->getPrevious(),$error);
                equal($e->getPrevious()->getMessage(),'injected close');
            }
        } elseif ($status===404) {
            equal($fs->file('foo')->exists(),false);
        } else {
            throws(ReadException::class,fn()=> $fs->file('foo')->exists());
        }
        equal($body->closeCalls,1);
        equal($body->isReadable(),false);
        equal(count($handler),0);
    }
}
foreach ([false,true] as $failClose) {
    $body=new FaultStream(Utils::streamFor('list error'),failClose:$failClose);
    $error=new AwsException('LIST error',new Command('ListObjectsV2'),[
        'code'=>'AccessDenied','response'=>new Response(403,[],$body),
    ]);
    [$fs,$handler]=mock([$error]);
    throws($failClose?\Componenta\Filesystem\Exception\ReadCleanupException::class:ReadException::class,
        fn()=> paths($fs->root->getIterator()));
    equal($body->closeCalls,1);
    equal(count($handler),0);
}
foreach (['PutObject','DeleteObject','UploadPart','CompleteMultipartUpload','AbortMultipartUpload'] as $operation) {
    foreach ([false,true] as $failClose) {
        $body=new FaultStream(Utils::streamFor('write error'),failClose:$failClose);
        $error=new AwsException('Write error',new Command($operation),[
            'code'=>'AccessDenied','response'=>new Response(403,[],$body),
            'result'=>new Result(['Body'=>$body]),
        ]);
        [$fs,$handler]=mock([$error]);
        // Use the SDK boundary directly, with valid operation-specific inputs.
        $args=match($operation) {
            'PutObject'=>['Key'=>'foo','Body'=>'x'],
            'DeleteObject'=>['Key'=>'foo'],
            'UploadPart'=>['Key'=>'foo','UploadId'=>'u','PartNumber'=>1,'Body'=>'x'],
            'CompleteMultipartUpload'=>['Key'=>'foo','UploadId'=>'u','MultipartUpload'=>['Parts'=>[['ETag'=>'etag','PartNumber'=>1]]]],
            'AbortMultipartUpload'=>['Key'=>'foo','UploadId'=>'u'],
        };
        try {
            $fs->backend()->write($operation,$args);
            throw new RuntimeException('Rejected write was accepted.');
        } catch (\Componenta\Filesystem\S3\Exception\WriteResponseCleanupException $e) {
            equal($failClose,true);
            equal($e->operation,$operation);
            equal($e->operationFailure instanceof WriteException,true);
            equal($e->operationFailure->getPrevious(),$error);
            equal($e->getPrevious()->getMessage(),'injected close');
        } catch (WriteException $e) {
            equal($failClose,false);
            equal($e->getPrevious(),$error);
        }
        equal($body->closeCalls,1);
        equal($body->isReadable(),false);
        equal(count($handler),0);
    }
}
// Multipart initiation uses its own request path; it must also clean the
// error body without attempting to abort an unknown upload ID.
$raw=new FaultStream(Utils::streamFor('creation error'),failClose:true);
$error=new AwsException('Create error',new Command('CreateMultipartUpload'),[
    'code'=>'AccessDenied','response'=>new Response(403,[],$raw),
]);
[$fs,$handler]=mock([page(),$error]);
throws(\Componenta\Filesystem\S3\Exception\WriteResponseCleanupException::class,fn()=> $fs->file('big')->write($part.'x'));
equal($raw->closeCalls,1);
equal(count($handler),0);
// A NoSuchUpload HTTP response plus failed local cleanup is not silently
// swallowed by the multipart recovery path.
$raw=new FaultStream(Utils::streamFor('no upload'),failClose:true);
$error=new AwsException('Missing upload',new Command('AbortMultipartUpload'),[
    'code'=>'NoSuchUpload','response'=>new Response(404,[],$raw),
]);
[$fs,$handler]=mock([page(),new Result(['UploadId'=>'u']),new Result(),$error]);
try {
    $fs->file('big')->write($part.'x');
    throw new RuntimeException('Failed abort response cleanup was accepted.');
} catch (\Componenta\Filesystem\S3\Exception\MultipartCleanupException $e) {
    equal($e->uploadFailure instanceof WriteException,true);
    equal($e->getPrevious() instanceof \Componenta\Filesystem\S3\Exception\WriteResponseCleanupException,true);
    equal($e->getPrevious()->operationFailure->getPrevious(),$error);
}
equal($raw->closeCalls,1);
equal(count($handler),0);
echo "Rejected non-GET response ownership regression tests passed\n";

 
// Distinguish literal plus, space and percent escapes. Do not select
// a decoding profile heuristically from the current prefix or server header.
foreach ([\Componenta\Filesystem\S3\S3ListingEncoding::PercentEncoded,\Componenta\Filesystem\S3\S3ListingEncoding::FormEncoded] as $encoding) {
    $encode = $encoding===\Componenta\Filesystem\S3\S3ListingEncoding::FormEncoded ? urlencode(...) : rawurlencode(...);
    $names=['a b','a%20b','a+b','å','ж'];
    sort($names,SORT_STRING);
    $items=array_map(static fn(string $name): array=>['Key'=>$encode($name),'Size'=>0],$names);
    $config=new S3Config('test-bucket',listingEncoding:$encoding);
    [$fs,$handler]=mock([page($items)],$config);
    equal(paths($fs->root->getIterator(),true),$names);
    equal(count($handler),0);
    $dir='a +%';
    $prefix=$dir.'/';
    $rootPage=page([], [['Prefix'=>$encode($prefix)]]);
    $rootPage['Prefix']='';
    $probe=page([['Key'=>$encode($prefix),'Size'=>0]]);
    $probe['Prefix']=$encode($prefix);
    [$fs,$handler]=mock([$rootPage,$probe],$config);
    equal(paths($fs->root->getIterator()),[$dir]);
    equal(count($handler),0);

    // All encoded listing fields use the same explicit profile, including
    // the marker-only workaround's echoed StartAfter on a later page.
    $config=new S3Config('test-bucket',$dir,pageSize:1,listingEncoding:$encoding);
    $marker=page([['Key'=>$encode($prefix),'Size'=>0]]);
    $marker['Prefix']=$encode($prefix);
    $child=page([['Key'=>$encode($prefix.'child +%'),'Size'=>0]]);
    $child['StartAfter']=$encode($prefix);
    [$fs,$handler]=mock([$marker,$child],$config);
    equal(paths($fs->root->getIterator()),['child +%']);
    equal($handler->getLastCommand()['StartAfter'],$prefix);
    equal(count($handler),0);
}
foreach (['a+b','a%2','a%GG','a%FF'] as $bad) {
    [$fs,$handler]=mock([page([['Key'=>$bad,'Size'=>0]])]);
    throws(ReadException::class,fn()=>paths($fs->root->getIterator()));
    equal(count($handler),0);
}
foreach (['a%2','a%GG','a%FF'] as $bad) {
    [$fs,$handler]=mock([page([['Key'=>$bad,'Size'=>0]])],new S3Config('test-bucket',listingEncoding:\Componenta\Filesystem\S3\S3ListingEncoding::FormEncoded));
    throws(ReadException::class,fn()=>paths($fs->root->getIterator()));
    equal(count($handler),0);
}
// Even form mode may not alias two different encoded keys to one path.
[$fs,$handler]=mock([page([['Key'=>'a+b','Size'=>0],['Key'=>'a%20b','Size'=>0]])],new S3Config('test-bucket',listingEncoding:\Componenta\Filesystem\S3\S3ListingEncoding::FormEncoded));
throws(ReadException::class,fn()=>paths($fs->root->getIterator()));
equal(count($handler),0);
echo "Explicit listing encoding and literal-key collision tests passed\n";

 
// Do not accept an empty final continuation page as a complete interval
// until a fresh lexical-boundary request confirms it.
[$fs,$handler]=mock([
    page([['Key'=>'a','Size'=>1]],truncated:true,token:'next'),page(),
    page(), // Broken continuation response.
    static function($command): Result {
        equal(isset($command['ContinuationToken']),false);
        equal($command['StartAfter'],'a');
        $result=page([['Key'=>'z','Size'=>1]]);
        $result['StartAfter']='a';
        return $result;
    },
]);
equal(paths($fs->root->getIterator(),true),['a','z']);
equal(count($handler),0);
// Recheck must also work after a grouped prefix without repeating it.
[$fs,$handler]=mock([
    page([], [['Prefix'=>'a%2F']],truncated:true,token:'next'),
    page([['Key'=>'a%2Fchild','Size'=>1]]),
    page(),
    static function($command): Result {
        equal(isset($command['ContinuationToken']),false);
        equal($command['StartAfter'],'a/');
        return page([['Key'=>'z','Size'=>1]]);
    },
]);
equal(paths($fs->root->getIterator(),true),['a','z']);
equal(count($handler),0);
// A genuinely empty continuation and an empty lexical recheck terminate.
[$fs,$handler]=mock([page([['Key'=>'a','Size'=>1]],truncated:true,token:'next'),page(),page(),page()]);
equal(paths($fs->root->getIterator()),['a']);
equal(count($handler),0);
// A provider repeating the last prefix must fail, not silently duplicate it.
[$fs,$handler]=mock([
    page([], [['Prefix'=>'a%2F']],truncated:true,token:'next'),
    page([['Key'=>'a%2Fchild','Size'=>1]]),
    page(),page([], [['Prefix'=>'a%2F']]),
]);
throws(ReadException::class,fn()=>paths($fs->root->getIterator()));
equal(count($handler),0);
echo "Empty continuation page lexical recheck regression tests passed\n";

 
// MinIO may also return empty when StartAfter is the grouped slash prefix.
// Advance to its lexical upper bound, but do not drop a real file there.
foreach ([false,true] as $boundaryExists) {
    $responses=[
        page([], [['Prefix'=>'a%2F']],truncated:true,token:'next'),
        page([['Key'=>'a%2Fchild','Size'=>1]]),
        page(), // Terminal continuation response.
        page(), // Broken StartAfter=a/ response.
    ];
    if ($boundaryExists) {
        $responses[]=head(1);
        $responses[]=page(); // Opposite-kind probe for emitted boundary file.
    } else {
        $responses[]=awsError('HeadObject',404,'NotFound');
        $responses[]=page(); // HEAD absence confirmation.
    }
    $responses[]=static function($command): Result {
        equal($command['StartAfter'],'a0');
        equal(isset($command['ContinuationToken']),false);
        return page([['Key'=>'z','Size'=>1]]);
    };
    [$fs,$handler]=mock($responses);
    equal(paths($fs->root->getIterator(),true),$boundaryExists?['a','a0','z']:['a','z']);
    equal(count($handler),0);
}
// A directory at the exact upper-bound name still participates in
// ordinary opposite-kind collision checks.
[$fs,$handler]=mock([
    page([], [['Prefix'=>'a%2F']],truncated:true,token:'next'),
    page([['Key'=>'a%2Fchild','Size'=>1]]),page(),page(),head(1),
    page([['Key'=>'a0%2Fchild','Size'=>1]]),
]);
throws(EntryTypeMismatchException::class,fn()=>paths($fs->root->getIterator()));
equal(count($handler),0);
// Even on recovery, never accept a page returning keys at or before the cursor.
[$fs,$handler]=mock([
    page([], [['Prefix'=>'a%2F']],truncated:true,token:'next'),
    page([['Key'=>'a%2Fchild','Size'=>1]]),page(),page(),
    awsError('HeadObject',404,'NotFound'),page(),page([['Key'=>'a0','Size'=>1]]),
]);
throws(ReadException::class,fn()=>paths($fs->root->getIterator()));
equal(count($handler),0);
echo "Grouped-prefix lexical upper-bound recovery tests passed\n";
